<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonnelAttendance extends Model
{
    use HasUuids;

    protected $fillable = [
        'personnel_id',
        'personnel_schedule_id',
        'shift_date',
        'checked_in_at',
        'checked_out_at',
    ];

    protected $casts = [
        'shift_date' => 'date',
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
    ];

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PersonnelSchedule::class, 'personnel_schedule_id');
    }
}
