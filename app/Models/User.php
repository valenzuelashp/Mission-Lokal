<?php

namespace App\Models;

use App\Enums\AdminType;
use App\Enums\UserRole;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;

class User extends Authenticatable
{
    use HasFactory, HasUuids, Notifiable;

    protected $fillable = [
        'barangay_id',
        'account_id',
        'role',
        'preferred_locale',
        'admin_type',
        'is_view_only',
        'first_name',
        'middle_name',
        'last_name',
        'name_extension',
        'birthday',
        'address',
        'email',
        'email_verified_at',
        'mobile',
        'profile_photo_path',
        'password',
        'profile_edit_status',
        'is_active',
        'password_prompt_snoozed_on',
        'must_change_password',
        'last_login_at',
        // --- PARENT FIELDS FOR MINORS ---
        'parent_user_id',
        'parent_name',
        'parent_contact',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'active_session_token',
        'session_pin_hash',
        'session_locked_at',
        'session_lock_version',
        'session_away_at',
        'suspension_reason',
        'suspended_by',
    ];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'admin_type' => AdminType::class,
            'is_view_only' => 'boolean',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'password_prompt_snoozed_on' => 'date',
            'must_change_password' => 'boolean',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'birthday' => 'date',
            'suspended_at' => 'datetime',
            'session_locked_at' => 'datetime',
            'session_away_at' => 'datetime',
        ];
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function residentProfile(): HasOne
    {
        return $this->hasOne(ResidentProfile::class);
    }

    public function personnelProfile(): HasOne
    {
        return $this->hasOne(Personnel::class, 'user_id');
    }

    public function concerns(): HasMany
    {
        return $this->hasMany(Concern::class, 'reporter_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_user_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(User::class, 'parent_user_id');
    }

    public function isMinor(): bool
    {
        if ($this->role !== UserRole::Resident && $this->role !== 'resident') {
            return false;
        }

        if (! $this->birthday) {
            $profile = $this->residentProfile;
            if (! $profile || ! $profile->birthday) {
                return false;
            }

            return Carbon::parse($profile->birthday)->age < 18;
        }

        return Carbon::parse($this->birthday)->age < 18;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function needsPasswordSetup(): bool
    {
        return $this->must_change_password
            || ! $this->password
            || ! $this->is_active
            || Hash::check('password', $this->password)
            || $this->usesProvisionedAdminPassword();
    }

    public function usesLegacyResidentPassword(): bool
    {
        $role = $this->role instanceof \BackedEnum ? $this->role->value : $this->role;
        if ($role !== UserRole::Resident->value || ! $this->password || ! $this->account_id) {
            return false;
        }

        $lastName = (string) $this->last_name;
        $cleanLastName = preg_replace('/[^a-zA-Z0-9]/', '', $lastName);
        $candidates = array_unique([
            $this->account_id.'!'.ucfirst(strtolower($cleanLastName ?: 'Resident')),
            $this->account_id.'!'.ucfirst(strtolower($lastName)),
        ]);

        foreach ($candidates as $candidate) {
            if (Hash::check($candidate, $this->password)) {
                return true;
            }
        }

        return false;
    }

    private function usesProvisionedAdminPassword(): bool
    {
        $role = $this->role instanceof \BackedEnum ? $this->role->value : $this->role;
        if ($role !== UserRole::Admin->value || ! $this->password || ! $this->barangay_id) {
            return false;
        }

        $barangay = $this->barangay;
        if (! $barangay?->code) {
            return false;
        }

        $adminType = $this->admin_type instanceof \BackedEnum ? $this->admin_type->value : $this->admin_type;
        $fallback = $this->is_view_only ? 'Official' : ($adminType === AdminType::RadioRoom->value ? 'Radio' : 'Admin');
        $lastName = preg_replace('/[^a-zA-Z0-9]/', '', (string) $this->last_name);
        $candidate = $barangay->code.'!'.ucfirst(strtolower($lastName ?: $fallback));

        return Hash::check($candidate, $this->password);
    }

    public function shouldShowPasswordPrompt(): bool
    {
        return $this->needsPasswordSetup();
    }

    public function canModifySystem(): bool
    {
        // If assigned as a view-only official (e.g. Captain, Secretary), block write actions
        if (($this->role === UserRole::Admin || $this->role === 'admin' || $this->role === UserRole::SuperAdmin || $this->role === 'super_admin') && $this->is_view_only) {
            return false;
        }

        if ($this->role === UserRole::Admin || $this->role === 'admin' || $this->role === UserRole::SuperAdmin || $this->role === 'super_admin') {
            return true;
        }

        return $this->role === UserRole::Personnel || $this->role === 'personnel';
    }

    public function profilePhotoUrl(): ?string
    {
        if (! $this->profile_photo_path) {
            return null;
        }

        return asset('storage/'.$this->profile_photo_path);
    }

    public function governmentIdFileLabel(): string
    {
        $last = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $this->last_name)));
        $firstName = trim((string) $this->first_name);
        $middle = trim((string) $this->middle_name);

        $initials = '';
        if ($firstName !== '') {
            $initials .= mb_strtoupper(mb_substr($firstName, 0, 1)).'.';
        }

        // Cleanly check and ignore empty, blank, or 'N/A' middle names
        if ($middle !== '' && strtoupper($middle) !== 'N/A') {
            $initials .= ' '.mb_strtoupper(mb_substr($middle, 0, 1)).'.';
        }

        $last = $last !== '' ? $last : 'UNKNOWN';
        $initials = trim($initials) !== '' ? trim($initials) : 'X';

        return "{$last}, {$initials} ID";
    }
}
