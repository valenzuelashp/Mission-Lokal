<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelAttendanceTest extends TestCase
{
    private string $barangayId;
    private User $personnelUser;
    private string $personnelId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-02 09:00:00', 'Asia/Manila'));

        Schema::create('users', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('barangay_id', 36)->nullable();
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('user_id', 36);
            $table->string('role')->nullable();
            $table->string('department')->nullable();
            $table->string('shift')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personnel_schedules', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->string('label');
            $table->string('shift_code')->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->char('assigned_by', 36)->nullable();
            $table->timestamps();
        });
        Schema::create('personnel_attendances', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->char('personnel_schedule_id', 36);
            $table->date('shift_date');
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('checked_out_at')->nullable();
            $table->timestamps();
            $table->unique(['personnel_id', 'shift_date']);
        });
        Schema::create('personnel_schedule_change_requests', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->string('label');
            $table->string('shift_code')->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from');
            $table->string('reason');
            $table->string('status');
            $table->char('reviewed_by', 36)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('user_id', 36);
            $table->string('channel');
            $table->string('event_type');
            $table->string('title')->nullable();
            $table->text('body');
            $table->json('payload')->nullable();
            $table->boolean('is_read')->default(false);
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('mission_personnel', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('mission_id', 36);
            $table->char('personnel_id', 36);
            $table->char('assigned_by', 36)->nullable();
            $table->string('status');
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('sms_sent_at')->nullable();
            $table->timestamps();
        });

        $this->barangayId = (string) Str::uuid();
        $this->personnelUser = $this->createUser('personnel', 'Staff');
        $this->personnelId = (string) Str::uuid();
        DB::table('personnel')->insert([
            'id' => $this->personnelId,
            'user_id' => $this->personnelUser->id,
            'role' => 'clerk',
            'department' => 'Administration',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createSchedule($this->personnelId);

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'notifications',
            'personnel_schedule_change_requests',
            'personnel_attendances',
            'personnel_schedules',
            'mission_personnel',
            'missions',
            'personnel',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_personnel_can_check_in_and_out_only_during_their_assigned_schedule(): void
    {
        $this->actingAs($this->personnelUser)
            ->post('/personnel/attendance/check-in')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'You are checked in and marked on duty.');

        $this->assertTrue(DB::table('personnel_attendances')
            ->where('personnel_id', $this->personnelId)
            ->whereDate('shift_date', '2026-11-02')
            ->exists());

        Carbon::setTestNow(Carbon::parse('2026-11-02 17:05:00', 'Asia/Manila'));
        $this->actingAs($this->personnelUser)
            ->post('/personnel/attendance/check-out')
            ->assertSessionHasNoErrors();

        $this->assertNotNull(DB::table('personnel_attendances')
            ->where('personnel_id', $this->personnelId)
            ->value('checked_out_at'));
    }

    public function test_personnel_cannot_check_in_outside_the_assigned_work_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-02 17:01:00', 'Asia/Manila'));

        $this->actingAs($this->personnelUser)
            ->from('/personnel/attendance')
            ->post('/personnel/attendance/check-in')
            ->assertSessionHasErrors('attendance');

        $this->assertDatabaseCount('personnel_attendances', 0);
    }

    public function test_schedule_change_requires_admin_approval_and_applies_on_the_effective_date(): void
    {
        $admin = $this->createUser('admin', 'Admin');
        $this->actingAs($this->personnelUser)
            ->post('/personnel/attendance/schedule-requests', [
                'label' => 'Early Desk',
                'days_of_week' => [1, 2, 3, 4, 5],
                'starts_at' => '07:00',
                'ends_at' => '16:00',
                'effective_from' => '2026-11-04',
                'reason' => 'Transport schedule changed.',
            ])
            ->assertSessionHasNoErrors();

        $requestId = DB::table('personnel_schedule_change_requests')->value('id');
        $this->assertDatabaseHas('personnel_schedule_change_requests', [
            'id' => $requestId,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('notifications', [
            'event_type' => 'personnel_schedule_change_requested',
        ]);

        $this->actingAs($admin)
            ->post("/admin/attendance/requests/{$requestId}/resolve", ['decision' => 'approve'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('personnel_schedule_change_requests', [
            'id' => $requestId,
            'status' => 'approved',
            'reviewed_by' => $admin->id,
        ]);
        $this->assertTrue(DB::table('personnel_schedules')
            ->where('personnel_id', $this->personnelId)
            ->where('label', 'Early Desk')
            ->whereDate('effective_from', '2026-11-04')
            ->exists());
        $this->assertTrue(DB::table('personnel_schedules')
            ->where('personnel_id', $this->personnelId)
            ->whereDate('effective_until', '2026-11-03')
            ->exists());
    }

    public function test_schedule_change_cannot_strand_an_active_mission(): void
    {
        $admin = $this->createUser('admin', 'Admin');
        $missionId = (string) Str::uuid();
        DB::table('missions')->insert([
            'id' => $missionId,
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $missionId,
            'personnel_id' => $this->personnelId,
            'assigned_by' => $admin->id,
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->personnelUser)
            ->post('/personnel/attendance/schedule-requests', [
                'label' => 'Early Desk',
                'days_of_week' => [1, 2, 3, 4, 5],
                'starts_at' => '07:00',
                'ends_at' => '16:00',
                'effective_from' => '2026-11-04',
                'reason' => 'Transport schedule changed.',
            ])
            ->assertSessionHasNoErrors();
        $requestId = DB::table('personnel_schedule_change_requests')->value('id');

        $this->actingAs($admin)
            ->from('/admin/attendance')
            ->post("/admin/attendance/requests/{$requestId}/resolve", ['decision' => 'approve'])
            ->assertSessionHasErrors('effective_from');

        $this->assertDatabaseHas('personnel_schedule_change_requests', [
            'id' => $requestId,
            'status' => 'pending',
        ]);
        $this->assertTrue(DB::table('personnel_schedules')
            ->where('personnel_id', $this->personnelId)
            ->whereNull('effective_until')
            ->where('label', 'Standard Office')
            ->exists());
    }

    private function createUser(string $role, string $firstName): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'barangay_id' => $this->barangayId ?? (string) Str::uuid(),
            'role' => $role,
            'first_name' => $firstName,
            'last_name' => 'Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function createSchedule(string $personnelId): string
    {
        $id = (string) Str::uuid();
        DB::table('personnel_schedules')->insert([
            'id' => $id,
            'personnel_id' => $personnelId,
            'label' => 'Standard Office',
            'days_of_week' => json_encode([1, 2, 3, 4, 5]),
            'starts_at' => '08:00',
            'ends_at' => '17:00',
            'effective_from' => '2026-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
