<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonnelSchedule extends Model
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
        'effective_until',
        'assigned_by',
    ];

    protected $casts = [
        'days_of_week' => 'array',
        'effective_from' => 'date',
        'effective_until' => 'date',
    ];

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
