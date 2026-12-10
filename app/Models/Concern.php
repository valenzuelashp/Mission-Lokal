<?php

namespace App\Models;

use App\Enums\ConcernCategoryCode;
use App\Enums\ConcernStatus;
use App\Services\Concerns\ConcernClassification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class Concern extends Model
{
    use HasFactory, HasUuids;

    private const SENSITIVE_PUBLICATION_PATTERNS = [
        '%@%', '%09_________%', '%+639_________%',
        '%violence%', '%violent%', '%abus%', '%assault%', '%molest%', '%rape%',
        '%harass%', '%stalk%', '%threat%', '%blackmail%', '%coerc%',
        '%self-harm%', '%self harm%', '%suicid%',
        '%government id%', '%national id%', '%passport%', '%driver license%', "%driver's license%",
        '%philhealth%', '%sss number%', '%sss no%', '%tin number%', '%tin no%',
        '%bank account%', '%credit card%', '%account number%',
        '%home address%', '%residential address%', '%my address%', '%his address%', '%her address%',
        '%i live at%', '%i reside at%',
        '%medical record%', '%medical condition%', '%medical diagnosis%', '%diagnosed with%',
        '%pregnant%', '%pregnancy%', 'hiv', 'hiv %', '% hiv %', '% hiv', '%hiv-%',
        '%tirahan ko%', '%address ko%', '%numero ng id%', '%numero ng account%', '%buntis%', '%may sakit%',
    ];

    protected $table = 'concerns';

    protected static function booted(): void
    {
        static::saving(function (Concern $concern) {
            $category = $concern->category_id ? ConcernCategory::find($concern->category_id) : null;
            $code = $category?->code;
            $isVawcReport = self::isVawcReport(null, $concern->title ?? '', $concern->description ?? '');
            $subcategoryForcesPrivate = $concern->subcategory_id !== null
                && ConcernSubcategory::query()->whereKey($concern->subcategory_id)->where('force_private', true)->exists();

            if ($code === 'VAWC' || $concern->is_vawc || $isVawcReport) {
                $concern->visibility = 'private';
                $concern->is_vawc = true;
                $concern->is_blotter_candidate = true;
            }

            if (
                $category?->default_visibility === 'private'
                || $subcategoryForcesPrivate
                || self::containsSensitiveDetails($concern->title ?? '', $concern->description ?? '')
            ) {
                $concern->visibility = 'private';
            }
        });
    }

    protected $fillable = [
        'barangay_id',
        'reporter_id',
        'intake_logged_by',
        'intake_channel',
        'intake_reporter_name',
        'intake_reporter_phone',
        'intake_reporter_address',
        'incident_occurred_at',
        'title',
        'description',
        'category_id',
        'subcategory_id',
        'visibility',
        'severity',
        'severity_confirmed',
        'status',
        'location',
        'public_location',
        'address_text',
        'is_blotter_candidate',
        'duplicate_of_id',
        'ai_processed_at',
        'staff_reviewed_by',
        'staff_reviewed_at',
        'closed_summary',
        'original_category_id', 'category_realignment_reason', 'routed_department', 'routed_roles',
        'scope_status', 'scope_reason', 'is_vawc', 'content_revision',
        'archived_at', 'archive_reason',
    ];

    protected function casts(): array
    {
        return [
            'severity_confirmed' => 'boolean',
            'routed_roles' => 'array',
            'is_vawc' => 'boolean',
            'content_revision' => 'integer',
            'is_blotter_candidate' => 'boolean',
            'status' => ConcernStatus::class,
            'ai_processed_at' => 'datetime',
            'staff_reviewed_at' => 'datetime',
            'incident_occurred_at' => 'datetime',
            'archived_at' => 'datetime',
            'intake_reporter_name' => 'encrypted',
            'intake_reporter_phone' => 'encrypted',
            'intake_reporter_address' => 'encrypted',
        ];
    }

    public function locationLabel(): string
    {
        $address = trim((string) $this->address_text);

        if ($address === '' || preg_match('/^Coordinates\s*:/i', $address) === 1) {
            return 'Pinned location';
        }

        return $address;
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ConcernCategory::class, 'category_id');
    }

    public function originalCategory(): BelongsTo
    {
        return $this->belongsTo(ConcernCategory::class, 'original_category_id');
    }

    /** Routing history for the original reporter; callers must check ownership. */
    public function categoryRoutingStatus(): array
    {
        $rerouted = $this->original_category_id !== null
            && $this->category_id !== null
            && (int) $this->original_category_id !== (int) $this->category_id;

        return [
            'category_rerouted' => $rerouted,
            'original_category' => $this->originalCategory?->name,
            'category_realignment_reason' => $rerouted ? $this->category_realignment_reason : null,
        ];
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ConcernSubcategory::class, 'subcategory_id');
    }

    public function isVawcConcern(): bool
    {
        if ($this->is_vawc || ($this->category_id && $this->category?->code === 'VAWC')) {
            return true;
        }
        if ($this->subcategory?->code === 'VAWC') {
            return true;
        }

        if ($this->aiSuggestedSubcategory()?->code === 'VAWC') {
            return true;
        }

        $rawOutput = $this->getRelation('currentAiAnalysis')?->raw_model_output;
        if (is_array($rawOutput) && ($rawOutput['confidential_vawc_context'] ?? false) === true) {
            return true;
        }

        return self::isVawcReport(null, $this->title ?? '', $this->description ?? '');
    }

    public function isSensitiveConcern(): bool
    {
        return (bool) $this->is_blotter_candidate
            || $this->category?->default_visibility === 'private'
            || (bool) $this->subcategory?->force_private
            || (bool) $this->aiSuggestedSubcategory()?->force_private
            || self::containsSensitiveDetails($this->title ?? '', $this->description ?? '')
            || $this->isVawcConcern();
    }

    public function scopePubliclyDiscoverable(Builder $query): Builder
    {
        return $query
            ->whereNull('archived_at')
            ->where('visibility', 'public')
            ->where('scope_status', 'in_scope')
            ->whereNotIn('status', ['submitted', 'rejected', 'spam'])
            ->where(function (Builder $privacy) {
                $privacy->whereNull('is_blotter_candidate')
                    ->orWhere('is_blotter_candidate', false);
            })
            ->whereDoesntHave('subcategory', fn (Builder $subcategory) => $subcategory->where('force_private', true))
            ->whereDoesntHave('currentAiAnalysis.suggestedSubcategory', fn (Builder $subcategory) => $subcategory->where('force_private', true))
            ->whereNotVawc()
            ->whereTextIsNotSensitive();
    }

    public function scopeWhereTextIsNotSensitive(Builder $query): Builder
    {
        foreach (self::SENSITIVE_PUBLICATION_PATTERNS as $pattern) {
            $query->where(function (Builder $text) use ($pattern) {
                $text->whereRaw('LOWER(title) NOT LIKE ?', [$pattern])
                    ->whereRaw('LOWER(description) NOT LIKE ?', [$pattern]);
            });
        }

        return $query;
    }

    public static function isVawcReport(?string $categoryKey, string $title = '', string $description = ''): bool
    {
        $text = $title.' '.$description;
        if (strtolower((string) $categoryKey) === 'vawc' || preg_match(
            '/\b(vawc|violence\s+against\s+women|domestic\s+(?:violence|dispute|conflict|abuse)|family\s+violence|spousal\s+abuse|sexual\s+(?:abuse|violence|assault)|child\s+abuse|abuse(?:d|s)?|abus(?:ing|ive)|assault(?:ed|ing)?|molest(?:ed|ation|ing)?|rape(?:d)?|ra\s*9262|pang[-\s]?aabuso|inaabuso|binubugbog|bugbog|sinaktan|sinasaktan|pinapalo|sinasampal|sinusuntok|ginagahasa|hinahalay|pananakit)\b/iu',
            $text
        ) === 1) {
            return true;
        }

        // Recognize described family violence even when no abuse label is used.
        foreach (preg_split('/[.!?\n]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            if (preg_match('/\b(father|dad|mother|mom|parent|husband|wife|partner|boyfriend|girlfriend|tatay|nanay|asawa)\b/iu', $sentence)
                && preg_match('/\b(girl|boy|child|children|daughter|son|woman|wife|baby|me|her|him|bata|anak)\b/iu', $sentence)
                && preg_match('/\b(beat(?:s|en|ing)?|hit(?:s|ting)?|hurt(?:s|ing)?|punch(?:es|ed|ing)?|kick(?:s|ed|ing)?|slap(?:s|ped|ping)?)\b/iu', $sentence)) {
                return true;
            }
        }

        return false;
    }

    private function aiSuggestedSubcategory(): ?ConcernSubcategory
    {
        if (! $this->relationLoaded('currentAiAnalysis')) {
            $this->setRelation(
                'currentAiAnalysis',
                $this->exists ? $this->currentAiAnalysis()->with('suggestedSubcategory')->first() : null,
            );
        }

        $analysis = $this->getRelation('currentAiAnalysis');

        if (! $analysis) {
            return null;
        }

        $analysis->loadMissing('suggestedSubcategory');

        return $analysis->suggestedSubcategory;
    }

    public function scopeWhereNotVawc(Builder $query): Builder
    {
        $query->where('is_vawc', false);
        $query->whereDoesntHave('category', fn (Builder $category) => $category->where('code', 'VAWC'));
        $query->whereDoesntHave('subcategory', fn (Builder $subcategory) => $subcategory->where('code', 'VAWC'));
        $query->whereDoesntHave('currentAiAnalysis.suggestedSubcategory', fn (Builder $subcategory) => $subcategory->where('code', 'VAWC'));

        foreach (['%vawc%', '%violence against women%', '%domestic violence%', '%domestic dispute%', '%ra 9262%', '%ra9262%'] as $pattern) {
            $query->where(function (Builder $text) use ($pattern) {
                $text->whereRaw('LOWER(title) NOT LIKE ?', [$pattern])
                    ->whereRaw('LOWER(description) NOT LIKE ?', [$pattern]);
            });
        }

        return $query;
    }

    public function suggestedPersonnelDepartment(): string
    {
        $definition = $this->categoryDefinition();

        return $definition?->department()?->label() ?? 'Admin Triage';
    }

    public function categoryDefinition(): ?ConcernCategoryCode
    {
        if ($this->isVawcConcern()) {
            return ConcernCategoryCode::Vawc;
        }

        return ConcernCategoryCode::tryFrom((string) $this->category?->code);
    }

    public function assertInScope(): void
    {
        if ($this->scope_status === 'out_of_scope' || app(ConcernClassification::class)->isActiveEmergency($this->title.' '.$this->description)) {
            throw ValidationException::withMessages(['confirmed_action' => ConcernClassification::EMERGENCY_NOTICE]);
        }
        if ($this->scope_status !== null && $this->scope_status !== 'in_scope') {
            throw ValidationException::withMessages(['confirmed_action' => 'Scope must be confirmed as non-emergency before this concern can be approved or dispatched.']);
        }
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function intakeLogger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intake_logged_by');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'duplicate_of_id');
    }

    public function duplicates(): HasMany
    {
        return $this->hasMany(Concern::class, 'duplicate_of_id');
    }

    public function primaryDuplicateLinks(): HasMany
    {
        return $this->hasMany(ConcernDuplicateLink::class, 'primary_concern_id');
    }

    public function secondaryDuplicateLinks(): HasMany
    {
        return $this->hasMany(ConcernDuplicateLink::class, 'linked_concern_id');
    }

    public function staffReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_reviewed_by');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ConcernMedia::class);
    }

    public function currentAiAnalysis(): HasOne
    {
        return $this->hasOne(ConcernAiAnalysis::class)->where('is_current', true);
    }

    public function aiAnalyses(): HasMany
    {
        return $this->hasMany(ConcernAiAnalysis::class);
    }

    public function clarifications(): HasMany
    {
        return $this->hasMany(ConcernClarification::class)->orderBy('created_at')->orderBy('id');
    }

    public function withdrawalRequests(): HasMany
    {
        return $this->hasMany(ConcernWithdrawalRequest::class, 'concern_id')->latest();
    }

    public function isAwaitingStaffDecision(): bool
    {
        return in_array($this->status?->value, ['submitted', 'ai_processed', 'under_review'], true);
    }

    public function canRequestClarification(): bool
    {
        return $this->reporter_id !== null
            && $this->isAwaitingStaffDecision()
            && ! $this->clarifications()->whereNull('answered_at')->exists();
    }

    public function mission(): HasOne
    {
        return $this->hasOne(Mission::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(ConcernVote::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(ConcernStatusHistory::class);
    }

    public function latestStatusHistory(): HasOne
    {
        return $this->hasOne(ConcernStatusHistory::class)->latestOfMany('created_at');
    }

    public function denyUnlessVisibleToResident(User $user): void
    {
        if ($this->barangay_id !== $user->barangay_id) {
            abort(403, 'Unauthorized access request outside geographic boundary.');
        }

        if ($this->archived_at !== null && $this->reporter_id !== $user->id) {
            abort(404);
        }

        if (
            ($this->visibility === 'private' || $this->isSensitiveConcern() || $this->scope_status !== 'in_scope' || in_array($this->status?->value, ['submitted', 'rejected', 'spam'], true))
            && $this->reporter_id !== $user->id
        ) {
            abort(403, 'This concern is private and restricted to the original reporter.');
        }
    }

    public static function shouldForcePrivate(?string $categoryKey, string $title = '', string $description = ''): bool
    {
        return self::isVawcReport($categoryKey, $title, $description);
    }

    public static function containsSensitiveDetails(string $title, string $description): bool
    {
        $text = mb_strtolower($title.' '.$description);

        return self::isVawcReport(null, $title, $description)
            || preg_match('/\b[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}\b/i', $text) === 1
            || preg_match('/(?<!\d)(?:\+?63|0)9\d{9}(?!\d)/', $text) === 1
            || preg_match('/\b(?:violence|violent|abuse(?:d|s|ing|ive)?|assault(?:ed|ing)?|molest(?:ed|ation|ing)?|harass(?:ment|ed|ing)?|stalk(?:ing|ed)?|threat(?:en(?:ed|ing)?|s)?|blackmail|coerc(?:ion|ive)|sexual\s+harassment|self[- ]harm|suicid(?:e|al)|government\s+id|national\s+id|passport|driver[\'’]?s?\s+licen[cs]e|philhealth|sss\s+(?:number|no\.?)|tin\s+(?:number|no\.?)|bank\s+account|credit\s+card|account\s+number|home\s+address|residential\s+address|(?:my|his|her)\s+address|i\s+(?:live|reside)\s+at|medical\s+(?:record|condition|diagnosis)|diagnosed\s+with|pregnan(?:t|cy)|hiv|tirahan\s+ko|address\s+ko|numero\s+ng\s+(?:id|account)|buntis|may\s+sakit)\b/u', $text) === 1;
    }
}
