<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminListPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class]);

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('role');
            $table->string('account_id')->nullable();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('name_extension')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile')->nullable();
            $table->string('address')->nullable();
            $table->string('profile_photo_path')->nullable();
            $table->timestamps();
        });
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('verification_status')->default('pending');
            $table->integer('civic_xp')->default(0);
            $table->string('address')->nullable();
        });
        Schema::create('resident_badges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('resident_profile_id')->nullable();
            $table->integer('threshold')->default(0);
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('reporter_id')->nullable();
        });
    }

    public function test_resident_list_is_paginated_filtered_and_stably_sorted(): void
    {
        $barangayId = (string) Str::uuid();
        $admin = User::query()->create([
            'id' => (string) Str::uuid(),
            'barangay_id' => $barangayId,
            'role' => 'admin',
            'first_name' => 'Admin',
            'last_name' => 'One',
        ]);

        for ($i = 1; $i <= 30; $i++) {
            $userId = (string) Str::uuid();
            User::query()->create([
                'id' => $userId,
                'barangay_id' => $barangayId,
                'role' => 'resident',
                'account_id' => 'RES-'.$i,
                'first_name' => 'Resident',
                'last_name' => str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            ]);
            \Illuminate\Support\Facades\DB::table('resident_profiles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'verification_status' => $i <= 15 ? 'approved' : 'pending',
                'civic_xp' => $i,
                'address' => 'Purok '.$i,
            ]);
        }

        $this->actingAs($admin)
            ->get('/admin/residents?per_page=10&page=2&sort=civic_xp', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(10, 'props.residents')
            ->assertJsonPath('props.pagination.total', 30)
            ->assertJsonPath('props.pagination.current_page', 2)
            ->assertJsonPath('props.pagination.last_page', 3)
            ->assertJsonPath('props.counts.all', 30);

        $this->actingAs($admin)
            ->get('/admin/residents?search=RES-30&per_page=10', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(1, 'props.residents')
            ->assertJsonPath('props.pagination.total', 1)
            ->assertJsonPath('props.residents.0.account_id', 'RES-30');
    }
}
