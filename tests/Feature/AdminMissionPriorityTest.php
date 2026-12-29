<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMissionPriorityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class]);

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('account_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('reporter_id')->nullable();
            $table->uuid('duplicate_of_id')->nullable();
            $table->unsignedSmallInteger('category_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('title');
            $table->text('description');
            $table->string('status')->default('active');
            $table->string('visibility')->default('public');
            $table->string('severity')->nullable();
            $table->string('address_text')->nullable();
            $table->boolean('is_blotter_candidate')->default(false);
            $table->timestamps();
        });
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('name');
        });
        Schema::create('concern_votes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->uuid('user_id');
            $table->integer('vote');
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('department')->nullable();
            $table->string('status')->default('assigned');
            $table->date('due_date')->nullable();
            $table->boolean('is_overdue')->default(false);
            $table->boolean('is_escalated')->default(false);
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->string('department')->nullable();
            $table->string('shift')->nullable();
        });
        Schema::create('mission_personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('personnel_id');
            $table->uuid('assigned_by')->nullable();
            $table->string('status')->default('assigned');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['mission_personnel', 'personnel', 'missions', 'concern_votes', 'concern_categories', 'concerns', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_mission_priority_orders_by_severity_votes_and_merged_reports_before_pagination(): void
    {
        $barangayId = (string) Str::uuid();
        $admin = User::forceCreate([
            'barangay_id' => $barangayId,
            'account_id' => 'ADM-1',
            'role' => 'admin',
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'is_active' => true,
        ]);
        $criticalConcernId = $this->concern($barangayId, 'critical', 'critical');
        $votedConcernId = $this->concern($barangayId, 'highly supported low severity', 'low');
        $this->mission($barangayId, $criticalConcernId);
        $this->mission($barangayId, $votedConcernId);

        for ($index = 0; $index < 13; $index++) {
            DB::table('concern_votes')->insert([
                'id' => (string) Str::uuid(),
                'concern_id' => $votedConcernId,
                'user_id' => (string) Str::uuid(),
                'vote' => 1,
            ]);
        }
        DB::table('concerns')->insert([
            'id' => (string) Str::uuid(),
            'barangay_id' => $barangayId,
            'duplicate_of_id' => $votedConcernId,
            'title' => 'Related report',
            'description' => 'A merged report.',
            'status' => 'submitted',
            'visibility' => 'public',
            'severity' => 'low',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get('/admin/missions?per_page=10', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.missions.0.concern_id', $votedConcernId)
            ->assertJsonPath('props.missions.0.priority_score', 500);
    }

    private function concern(string $barangayId, string $title, string $severity): string
    {
        $id = (string) Str::uuid();
        DB::table('concerns')->insert([
            'id' => $id,
            'barangay_id' => $barangayId,
            'title' => $title,
            'description' => 'Mission priority test report.',
            'status' => 'active',
            'visibility' => 'public',
            'severity' => $severity,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function mission(string $barangayId, string $concernId): void
    {
        DB::table('missions')->insert([
            'id' => (string) Str::uuid(),
            'barangay_id' => $barangayId,
            'concern_id' => $concernId,
            'department' => 'Maintenance',
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
