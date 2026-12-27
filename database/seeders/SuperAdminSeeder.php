<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Support\Facades\Hash;
use LogicException;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('The local super-admin sample account cannot be seeded in production.');
        }

        User::updateOrCreate(
            ['email' => 'superadmin@missionlokal.com'],
            [
                'barangay_id' => null,
                'account_id' => 'SUP-001',
                'role' => UserRole::SuperAdmin,
                'is_view_only' => false,
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'password' => Hash::make('SuperAdm'),
                'must_change_password' => true,
                'password_prompt_snoozed_on' => null,
                'is_active' => true,
            ]
        );
    }
}