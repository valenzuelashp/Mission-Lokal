<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonnelScheduleChangeRequest extends Model
{
    use HasUuids;

    protected $fillable = [
        'personnel_id',
        'label',
        'shift_code',
        'days_of_week',
        'starts_at',
        'ends_at',
        'effective_from',
        'reason',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected $casts = [
        'days_of_week' => 'array',
        'effective_from' => 'date',
        'reviewed_at' => 'datetime',
    ];

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
