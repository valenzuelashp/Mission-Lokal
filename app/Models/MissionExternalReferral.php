<?php

namespace App\Models;

use App\Enums\ExternalAgencyReferralStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MissionExternalReferral extends Model
{
    use HasUuids;

    protected $fillable = [
        'mission_id',
        'agency_name',
        'external_reference',
        'status',
        'assessment_reasons',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExternalAgencyReferralStatus::class,
            'assessment_reasons' => 'array',
        ];
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(MissionExternalReferralUpdate::class, 'referral_id');
    }

    public function toPageData(): array
    {
        return [
            'id' => $this->id,
            'agency_name' => $this->agency_name,
            'external_reference' => $this->external_reference,
            'assessment_reasons' => $this->assessment_reasons ?? [],
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'created_at' => $this->created_at?->format('M j, Y g:i A'),
            'updates' => $this->updates->sortBy('created_at')->values()->map(fn (MissionExternalReferralUpdate $update) => [
                'id' => $update->id,
                'status' => $update->status->value,
                'status_label' => $update->status->label(),
                'note' => $update->note,
                'contacted_at' => $update->contacted_at?->format('M j, Y g:i A'),
                'created_at' => $update->created_at?->format('M j, Y g:i A'),
                'reported_by' => trim(($update->user?->first_name ?? '').' '.($update->user?->last_name ?? '')) ?: 'Staff',
            ]),
        ];
    }
}
