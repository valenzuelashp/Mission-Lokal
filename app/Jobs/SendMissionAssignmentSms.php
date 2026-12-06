<?php

namespace App\Jobs;

use App\Models\Mission;
use App\Models\MissionAssignment;
use App\Services\Sms\SmsGatewayInterface;
use App\Support\MissionRef;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendMissionAssignmentSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $missionId,
        public string $personnelId,
        public bool $isReminder = false,
    ) {}

    public function handle(SmsGatewayInterface $smsGateway): bool
    {
        try {
            $mission = Mission::with(['concern', 'barangay', 'personnel.user'])->find($this->missionId);
            $personnel = $mission?->personnel->firstWhere('id', $this->personnelId);

            if (! $mission || ! $personnel) {
                Log::warning("Could not send SMS for Mission {$this->missionId}: Personnel {$this->personnelId} is no longer assigned.");

                return false;
            }

            if ($this->isReminder) {
                $assignment = MissionAssignment::query()
                    ->where('mission_id', $mission->id)
                    ->where('personnel_id', $personnel->user_id)
                    ->whereNull('unassigned_at')
                    ->whereNull('acknowledged_at')
                    ->latest('assigned_at')
                    ->first();

                if (! $assignment || $mission->status?->value !== 'assigned' || $mission->acknowledged_at || $mission->review_hold_at) {
                    return false;
                }
            }

            if (! $personnel->sms_enabled) {
                Log::info("Skipping mission SMS for Personnel {$this->personnelId}: SMS is disabled.");

                return false;
            }

            if ($this->isReminder && (! $personnel->is_active || ! $personnel->user?->is_active)) {
                return false;
            }

            $mobile = $personnel->user?->mobile;
            if (! $mobile) {
                Log::warning("Could not send SMS for Mission {$this->missionId}: Personnel {$this->personnelId} has no mobile number.");

                return false;
            }

            $isConfidential = $mission->concern
                && ($mission->concern->visibility === 'private' || $mission->concern->isSensitiveConcern());

            $locale = in_array($personnel->user?->preferred_locale, ['en', 'fil'], true)
                ? $personnel->user->preferred_locale
                : 'en';
            $firstName = trim((string) $personnel->user?->first_name);
            $greeting = $firstName !== '' ? __('sms.greeting', ['name' => $firstName], $locale)."\n" : '';
            $missionReference = MissionRef::label($mission->id);
            $severityValue = strtolower((string) ($mission->concern?->severity ?: 'medium'));
            $severity = in_array($severityValue, ['low', 'medium', 'high', 'critical'], true)
                ? __("sms.severity.{$severityValue}", [], $locale)
                : ucfirst($severityValue);
            $dueDate = $mission->due_date?->format('M d, Y') ?? __('sms.not_set', [], $locale);
            $missionUrl = route('personnel.missions.show', ['mission' => $mission->id]);
            $messageType = $this->isReminder
                ? __('sms.reminder', [], $locale)
                : __('sms.new_assignment', [], $locale);

            if ($isConfidential) {
                $message = "{$greeting}Mission-Lokal: {$messageType}\n".__('sms.priority', [], $locale)." {$severity}\n".__('sms.mission', [], $locale)." {$missionReference}\n".__('sms.private_notice', ['url' => $missionUrl], $locale);
            } else {
                $location = $mission->concern?->locationLabel() ?? $mission->barangay?->name ?? __('sms.default_location', [], $locale);
                $title = Str::limit(Str::squish((string) ($mission->concern?->title ?? 'Reported issue')), 120, '...');
                $description = Str::limit(Str::squish((string) ($mission->concern?->description ?? '')), 280, '...');
                $location = Str::limit(Str::squish($location), 160, '...');
                $details = $description !== '' ? "\n".__('sms.details', [], $locale)." {$description}" : '';
                $message = "{$greeting}Mission-Lokal: {$messageType}\n".__('sms.mission', [], $locale)." {$missionReference}\n".__('sms.priority', [], $locale)." {$severity}\n".__('sms.issue', [], $locale)." {$title}{$details}\n".__('sms.location', [], $locale)." {$location}\n".__('sms.due', [], $locale)." {$dueDate}\n".__('sms.acknowledge', [], $locale)." {$missionUrl}";
            }

            if (! $smsGateway->send($mobile, $message)) {
                return false;
            }

            MissionAssignment::where('mission_id', $mission->id)
                ->where('personnel_id', $personnel->user_id)
                ->whereNull('unassigned_at')
                ->latest('assigned_at')
                ->first()
                ?->update(['sms_sent_at' => now()]);

            return true;
        } catch (\Throwable $e) {
            // Log the SMS error without crashing the dispatch request or admin workflow
            Log::error("SMS notification failed for Mission {$this->missionId} / Personnel {$this->personnelId}: ".$e->getMessage());

            return false;
        }
    }
}
