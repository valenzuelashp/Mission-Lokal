<?php

namespace App\Services;

use App\Models\Concern;
use App\Models\ConcernAiAnalysis;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResidentReportWarningService
{
    public function notifyConfirmedFalseSpam(
        Concern $concern,
        ?ConcernAiAnalysis $analysis,
        int $reversedXp,
        int $penalizedXp,
        string $decisionNote,
    ): void
    {
        if (! $concern->reporter_id) {
            return;
        }

        $user = User::query()
            ->whereKey($concern->reporter_id)
            ->where('role', 'resident')
            ->first();
        if (! $user) {
            return;
        }

        DB::transaction(function () use ($user, $concern, $analysis, $reversedXp, $penalizedXp, $decisionNote): void {
            $warningRecorded = false;
            if ($analysis?->reportQuality() === 'possible_spam') {
                $warningRecorded = DB::table('resident_report_warnings')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'concern_id' => $concern->id,
                    'analysis_id' => $analysis->id,
                    'warning_month' => now()->format('Y-m'),
                    'created_at' => now(),
                ]) > 0;
            }

            $adjustments = [];
            if ($reversedXp > 0) {
                $adjustments[] = "{$reversedXp} Civic XP awarded for this report were reversed";
            }
            if ($penalizedXp > 0) {
                $adjustments[] = "{$penalizedXp} Civic XP were deducted";
            }
            $adjustmentText = $adjustments === [] ? 'No Civic XP was deducted because the available balance was zero.' : implode('; ', $adjustments).'.';
            $warningText = $warningRecorded
                ? ' This is confirmed false/spam warning '.$this->countForCurrentMonth($user->id).' this month.'
                : '';
            $appealUrl = url('/report-appeal?concern_id='.$concern->id);

            Notification::create([
                'user_id' => $user->id,
                'channel' => 'in_app',
                'event_type' => $warningRecorded ? 'report_possible_spam_warning' : 'report_false_spam_decision',
                'title' => $warningRecorded ? 'Confirmed False/Spam Report Warning' : 'Report Classified as False/Spam',
                'body' => 'An administrator reviewed the evidence and classified this report as intentionally false or spam. Finding: '.trim($decisionNote).'.'.$warningText.' '.$adjustmentText.' If you disagree, you may appeal at '.$appealUrl,
                'payload' => ['concern_id' => $concern->id, 'appeal_url' => $appealUrl],
                'is_read' => false,
                'sent_at' => now(),
            ]);
        });
    }

    public function countForCurrentMonth(string $userId): int
    {
        return $this->countForMonth($userId, now()->format('Y-m'));
    }

    private function countForMonth(string $userId, string $month): int
    {
        return DB::table('resident_report_warnings')
            ->where('user_id', $userId)
            ->where('warning_month', $month)
            ->count();
    }
}
