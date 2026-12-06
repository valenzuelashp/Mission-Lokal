<?php

namespace App\Models;

use App\Enums\ExternalAgencyReferralStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MissionExternalReferralUpdate extends Model
{
    use HasUuids;

    protected $fillable = [
        'referral_id',
        'user_id',
        'status',
        'note',
        'contacted_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExternalAgencyReferralStatus::class,
            'contacted_at' => 'datetime',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(MissionExternalReferral::class, 'referral_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
