<?php

namespace App\Console\Commands;

use App\Jobs\SendMissionAssignmentSms;
use App\Models\MissionAssignment;
use App\Services\Sms\SmsGatewayInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendMissionAcknowledgementReminders extends Command
{
    protected $signature = 'missions:send-acknowledgement-reminders';

    protected $description = 'Send severity-based SMS reminders for unacknowledged mission assignments.';

    private const REMINDER_INTERVALS = [
        'critical' => 10,
        'high' => 20,
        'medium' => 30,
        'low' => 40,
    ];

    private const MAX_REMINDER_HOURS = 4;

    public static function intervalMinutesForSeverity(?string $severity): int
    {
        return self::REMINDER_INTERVALS[strtolower((string) $severity)] ?? self::REMINDER_INTERVALS['medium'];
    }

    public function handle(SmsGatewayInterface $smsGateway): int
    {
        $now = now();
        $reminderCount = 0;

        $assignments = MissionAssignment::query()
            ->with(['mission.barangay.settings', 'mission.concern', 'personnel.personnelProfile'])
            ->whereNull('unassigned_at')
            ->whereNull('acknowledged_at')
            ->whereNotNull('sms_sent_at')
            ->whereHas('mission', fn ($query) => $query
                ->where('status', 'assigned')
                ->whereNull('acknowledged_at')
                ->whereNull('review_hold_at'))
            ->whereHas('personnel', fn ($query) => $query
                ->where('is_active', true)
                ->whereHas('personnelProfile', fn ($profile) => $profile
                    ->where('is_active', true)
                    ->where('sms_enabled', true)))
            ->get();

        foreach ($assignments as $assignment) {
            $mission = $assignment->mission;
            $personnel = $assignment->personnel?->personnelProfile;
            $concern = $mission?->concern;

            if (! $mission || ! $personnel || ! $personnel->sms_enabled || ! $personnel->is_active) {
                continue;
            }

            $ackTimeoutHours = (int) ($mission->barangay?->settings?->ack_timeout_hours ?? self::MAX_REMINDER_HOURS);
            $reminderWindowHours = min(self::MAX_REMINDER_HOURS, $ackTimeoutHours);
            if ($reminderWindowHours === 0 || $assignment->assigned_at->copy()->addHours($reminderWindowHours)->lessThanOrEqualTo($now)) {
                continue;
            }

            $intervalMinutes = self::intervalMinutesForSeverity($concern?->severity);
            $lastAttempt = $assignment->sms_reminder_attempted_at ?? $assignment->sms_sent_at;
            if ($lastAttempt->copy()->addMinutes($intervalMinutes)->greaterThan($now)) {
                continue;
            }

            $claim = MissionAssignment::query()
                ->whereKey($assignment->id)
                ->whereNull('unassigned_at')
                ->whereNull('acknowledged_at');

            if ($assignment->sms_reminder_attempted_at) {
                $claim->where('sms_reminder_attempted_at', $assignment->sms_reminder_attempted_at);
            } else {
                $claim->whereNull('sms_reminder_attempted_at');
            }

            if (! $claim->update(['sms_reminder_attempted_at' => $now])) {
                continue;
            }

            $sent = (new SendMissionAssignmentSms($mission->id, $personnel->id, true))->handle($smsGateway);
            if ($sent) {
                $reminderCount++;
            } else {
                Log::warning("Mission SMS reminder attempt failed for assignment {$assignment->id}.");
            }
        }

        $this->info("Sent {$reminderCount} mission acknowledgment reminder(s).");

        return self::SUCCESS;
    }
}
