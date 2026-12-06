<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MissionProofEdit extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'proof_id',
        'edited_by',
        'previous_values',
        'new_values',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function proof(): BelongsTo
    {
        return $this->belongsTo(MissionProof::class, 'proof_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
