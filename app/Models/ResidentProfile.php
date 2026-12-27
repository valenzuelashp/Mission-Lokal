<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResidentProfile extends Model
{
    use HasFactory;

    protected $table = 'resident_profiles';

    protected $fillable = [
        'user_id',
        'civic_xp',
        'verification_status',
        'rejection_reason',
        'birthday',
        'house_street',
        'barangay_name',
        'city',
        'province',
        'address',
        'government_id_storage_key',
        'digital_id_code',
        'digital_id_verification_token',
        'guardian_consent_attested_at',
        'guardian_consent_verified_at',
        'guardian_consent_verification_method',
    ];

    protected function casts(): array
    {
        return [
            'guardian_consent_attested_at' => 'datetime',
            'guardian_consent_verified_at' => 'datetime',
        ];
    }

    protected $casts = [
        'civic_xp' => 'integer',
        'verification_status' => VerificationStatus::class,
        'birthday' => 'date',
    ];

    protected $attributes = [
        'civic_xp' => 50,
    ];

    protected static function booted(): void
    {
        static::creating(function (ResidentProfile $profile): void {
            $profile->digital_id_verification_token ??= Str::random(64);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function badges(): HasMany
    {
        return $this->hasMany(ResidentBadge::class, 'user_id', 'user_id')->orderBy('threshold');
    }

    /**
     * Safely award Civic XP to the resident.
     * Prevents double-awarding for the same action on the same reference item.
     */
    public function awardXp(string $action, int $points, string $referenceType, string $referenceId, string $barangayId): void
    {
        if ($points <= 0) {
            return;
        }

        DB::transaction(function () use ($action, $points, $referenceType, $referenceId, $barangayId) {
            $profile = self::query()->lockForUpdate()->find($this->getKey());
            if (! $profile) {
                return;
            }

            $events = DB::table('civic_xp_events')->where('user_id', $profile->user_id);
            $alreadyAwarded = (clone $events)
                ->where('action', $action)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->exists();

            if ($alreadyAwarded) {
                return;
            }

            $awardedPoints = min($points, max(0, 100 - (int) $profile->civic_xp));
            if ($awardedPoints === 0) {
                return;
            }

            DB::table('civic_xp_events')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $profile->user_id,
                'barangay_id' => $barangayId,
                'action' => $action,
                'points' => $awardedPoints,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_at' => now(),
            ]);

            $profile->increment('civic_xp', $awardedPoints);
            $profile->refresh();
            $this->civic_xp = $profile->civic_xp;
            app(\App\Services\CivicRecognition::class)->awardBadges($profile->user_id, (int) $profile->civic_xp);
        });
    }

    /**
     * Deduct Civic XP once for a confirmed false/spam report.
     */
    public function penalize(string $action, int $penaltyPoints, string $referenceType, string $referenceId, string $barangayId): int
    {
        return DB::transaction(function () use ($action, $penaltyPoints, $referenceType, $referenceId, $barangayId): int {
            $profile = self::query()->lockForUpdate()->find($this->getKey());
            if (! $profile) {
                return 0;
            }

            $penaltyActions = in_array($action, ['report_false_spam', 'legacy_report_spam'], true)
                ? ['report_false_spam', 'legacy_report_spam']
                : [$action];

            $alreadyPenalized = DB::table('civic_xp_events')
                ->where('user_id', $profile->user_id)
                ->whereIn('action', $penaltyActions)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->exists();

            if ($alreadyPenalized) {
                return 0;
            }

            $deduction = min((int) $profile->civic_xp, abs($penaltyPoints));
            DB::table('civic_xp_events')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $profile->user_id,
                'barangay_id' => $barangayId,
                'action' => $action,
                'points' => -$deduction,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_at' => now(),
            ]);

            $profile->update(['civic_xp' => (int) $profile->civic_xp - $deduction]);
            $this->civic_xp = $profile->civic_xp;

            return $deduction;
        });
    }

    public function reverseValidReportAwardForConcern(string $concernId, string $barangayId): int
    {
        return DB::transaction(function () use ($concernId, $barangayId): int {
            $profile = self::query()->lockForUpdate()->find($this->getKey());
            if (! $profile) {
                return 0;
            }

            $award = DB::table('civic_xp_events')
                ->where('user_id', $profile->user_id)
                ->where('action', 'valid_report')
                ->where('reference_type', 'concern')
                ->where('reference_id', $concernId)
                ->first();

            if (! $award || Carbon::parse($award->created_at)->lt(now()->startOfMonth())) {
                return 0;
            }

            $alreadyReversed = DB::table('civic_xp_events')
                ->where('user_id', $profile->user_id)
                ->where('action', 'valid_report_reversal')
                ->where('reference_type', 'concern')
                ->where('reference_id', $concernId)
                ->exists();

            if ($alreadyReversed) {
                return 0;
            }

            $reversedPoints = min((int) $profile->civic_xp, (int) $award->points);
            if ($reversedPoints <= 0) {
                return 0;
            }

            DB::table('civic_xp_events')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $profile->user_id,
                'barangay_id' => $barangayId,
                'action' => 'valid_report_reversal',
                'points' => -$reversedPoints,
                'reference_type' => 'concern',
                'reference_id' => $concernId,
                'created_at' => now(),
            ]);

            $profile->decrement('civic_xp', $reversedPoints);
            $profile->refresh();
            $this->civic_xp = (int) $profile->civic_xp;

            return $reversedPoints;
        });
    }

    public function restoreFalseSpamAdjustmentsForConcern(string $concernId, string $barangayId): int
    {
        return DB::transaction(function () use ($concernId, $barangayId): int {
            $profile = self::query()->lockForUpdate()->find($this->getKey());
            if (! $profile) {
                return 0;
            }

            $restored = 0;
            $adjustments = [
                'report_false_spam' => 'false_spam_appeal_restore',
                'valid_report_reversal' => 'valid_report_appeal_restore',
            ];

            foreach ($adjustments as $sourceAction => $restoreAction) {
                $sourceEvents = DB::table('civic_xp_events')
                    ->where('user_id', $profile->user_id)
                    ->where('action', $sourceAction)
                    ->where('reference_type', 'concern')
                    ->where('reference_id', $concernId)
                    ->where('points', '<', 0)
                    ->where('created_at', '>=', now()->startOfMonth())
                    ->get();

                foreach ($sourceEvents as $sourceEvent) {
                    $alreadyRestored = DB::table('civic_xp_events')
                        ->where('user_id', $profile->user_id)
                        ->where('action', $restoreAction)
                        ->where('reference_type', 'concern')
                        ->where('reference_id', $concernId)
                        ->exists();

                    if ($alreadyRestored) {
                        break;
                    }

                    $points = min(100 - (int) $profile->civic_xp, abs((int) $sourceEvent->points));
                    if ($points <= 0) {
                        continue;
                    }

                    DB::table('civic_xp_events')->insert([
                        'id' => (string) Str::uuid(),
                        'user_id' => $profile->user_id,
                        'barangay_id' => $barangayId,
                        'action' => $restoreAction,
                        'points' => $points,
                        'reference_type' => 'concern',
                        'reference_id' => $concernId,
                        'created_at' => now(),
                    ]);

                    $profile->increment('civic_xp', $points);
                    $profile->refresh();
                    $restored += $points;
                    $this->civic_xp = (int) $profile->civic_xp;
                }
            }

            return $restored;
        });
    }
}