<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResidentRegistration extends Model
{
    use HasFactory;

    protected $table = 'resident_registrations';

    protected $fillable = [
        'barangay_id',
        'first_name',
        'middle_name',
        'last_name',
        'name_extension',
        'birthday',
        'house_street',
        'barangay_name',
        'city',
        'province',
        'email',
        'mobile',
        'government_id_path',
        'parent_name',
        'parent_contact',
        'consent_given_at',
        'guardian_consent_attested_at',
        'guardian_consent_verified_at',
        'guardian_consent_verification_method',
    ];

    protected function casts(): array
    {
        return [
            'consent_given_at' => 'datetime',
            'guardian_consent_attested_at' => 'datetime',
            'guardian_consent_verified_at' => 'datetime',
        ];
    }
}