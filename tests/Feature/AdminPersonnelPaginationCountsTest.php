<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Department;
use App\Models\Personnel;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PersonnelRosterSchema;
use Tests\TestCase;

class AdminPersonnelPaginationCountsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class]);

        Schema::create('barangays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('account_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('name_extension')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->string('department')->nullable();
            $table->date('birthday')->nullable();
            $table->string('shift')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('departments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('name');
            $table->timestamps();
        });
        PersonnelRosterSchema::create();
    }

    protected function tearDown(): void
    {
        foreach ([
            'personnel_schedule_change_requests',
            'personnel_attendances',
            'personnel_schedules',
            'departments',
            'personnel',
            'users',
            'barangays',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_active_personnel_count_includes_matching_records_on_other_pages(): void
    {
        $barangayId = (string) Str::uuid();
        \Illuminate\Support\Facades\DB::table('barangays')->insert([
            'id' => $barangayId,
            'name' => 'Test Barangay',
            'code' => 'TEST',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $admin = User::forceCreate([
            'barangay_id' => $barangayId,
            'account_id' => 'ADM-1',
            'role' => 'admin',
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'is_active' => true,
        ]);
        Department::create(['barangay_id' => $barangayId, 'name' => 'Maintenance']);

        for ($index = 1; $index <= 12; $index++) {
            $active = $index > 10;
            $createdAt = $active ? now()->subDays(1) : now()->subMinutes($index);
            $user = User::forceCreate([
                'barangay_id' => $barangayId,
                'account_id' => 'PER-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'role' => 'personnel',
                'first_name' => 'Team',
                'last_name' => (string) $index,
                'is_active' => $active,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            Personnel::forceCreate([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'department' => 'Maintenance',
                'role' => 'staff',
                'is_active' => $active,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $this->actingAs($admin)
            ->get('/admin/personnel?per_page=10&page=1', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(10, 'props.personnel')
            ->assertJsonPath('props.pagination.total', 12)
            ->assertJsonPath('props.counts.active', 2);
    }
}
