<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\BarangaySetting;
use App\Services\Missions\MissionLifecycleService;
use Illuminate\Support\Facades\DB;

class CheckUnacknowledgedMissions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'missions:check-unacknowledged';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check for assigned missions that have exceeded the barangay acknowledgment timeout.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $escalatedCount = 0;

        Mission::with('assignments')
            ->whereIn('status', ['assigned', 'acknowledged', 'in_progress'])
            ->where('is_escalated', false)
            ->chunkById(500, function ($missions) use (&$escalatedCount) {
                $settings = BarangaySetting::query()
                    ->whereIn('barangay_id', $missions->pluck('barangay_id')->unique())
                    ->get()
                    ->keyBy('barangay_id');

                foreach ($missions as $mission) {
                    $timeoutHours = $settings->get($mission->barangay_id)?->ack_timeout_hours ?? 4;

                    $expiredAssignment = $mission->assignments
                        ->whereNull('unassigned_at')
                        ->first(function ($assignment) use ($timeoutHours) {
                            return ! $assignment->acknowledged_at
                                && $assignment->assigned_at->copy()->addHours($timeoutHours)->isPast();
                        });

                    $hasAssignmentHistory = $mission->assignments->isNotEmpty();
                    $legacyTimeoutExpired = ! $hasAssignmentHistory
                        && ! $mission->acknowledged_at
                        && $mission->created_at->copy()->addHours($timeoutHours)->isPast();

                    if (! $expiredAssignment && ! $legacyTimeoutExpired) {
                        continue;
                    }

                    $status = $mission->status->value ?? $mission->status;
                    $escalated = DB::transaction(function () use ($mission, $status, $timeoutHours) {
                        $updated = Mission::whereKey($mission->id)
                            ->where('is_escalated', false)
                            ->update(['is_escalated' => true]);

                        if (! $updated) {
                            return false;
                        }

                        app(MissionLifecycleService::class)->recordStatusChange(
                            $mission,
                            $status,
                            $status,
                            null,
                            'Escalated after an active personnel assignment exceeded its acknowledgment timeout.',
                        );

                        Notification::notifyBarangayAdmins(
                            $mission->barangay_id,
                            'mission_escalated',
                            'Mission Unacknowledged',
                            'Mission '.substr($mission->id, 0, 8).' exceeded its '.$timeoutHours.'-hour acknowledgment window.',
                            ['mission_id' => $mission->id],
                        );

                        return true;
                    });

                    if ($escalated) {
                        $escalatedCount++;
                    }
                }
            });

        $this->info("Checked missions. Escalated: {$escalatedCount}");
    }
}