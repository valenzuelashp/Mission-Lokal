<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Mission;
use App\Models\User;
use App\Services\Missions\DepartmentMissionAccess;
use App\Services\Missions\MissionLifecycleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class MissionPolicyChecklistTest extends TestCase
{
    private string $barangayId;
    private string $missionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureBarangayIsActive::class,
            EnsureUserHasRole::class,
            HandleInertiaRequests::class,
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_view_only')->default(false);
            $table->timestamps();
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('status');
            $table->dateTime('review_hold_at')->nullable();
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role');
            $table->string('department');
        });
        Schema::create('mission_personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('personnel_id');
        });
        Schema::create('mission_checklist_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->unsignedSmallInteger('step_order');
            $table->text('description');
            $table->string('source')->default('generated');
            $table->string('policy_reference')->nullable();
            $table->uuid('created_by')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->dateTime('completed_at', 3)->nullable();
            $table->uuid('completed_by')->nullable();
            $table->unique(['mission_id', 'step_order']);
        });
        Schema::create('mission_proof', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
        });

        $this->barangayId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        DB::table('concerns')->insert(['id' => $concernId]);
        $mission = new Mission;
        $mission->forceFill([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'concern_id' => $concernId,
            'status' => 'in_progress',
        ]);
        $mission->save();
        $this->missionId = $mission->id;

        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->zeroOrMoreTimes();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);
    }

    protected function tearDown(): void
    {
        foreach ([
            'mission_proof',
            'mission_checklist_items',
            'mission_personnel',
            'personnel',
            'missions',
            'concerns',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_admin_can_add_a_policy_action_without_replacing_generated_steps(): void
    {
        $admin = $this->createUser('admin');
        DB::table('mission_checklist_items')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $this->missionId,
            'step_order' => 1,
            'description' => 'Generated procedure: inspect the reported issue.',
            'source' => 'generated',
        ]);

        $this->actingAs($admin)
            ->from('/admin/missions/'.$this->missionId)
            ->post(route('admin.missions.checklist-items.store', $this->missionId), [
                'description' => 'Notify the duty officer before closing the site.',
                'policy_reference' => 'Barangay Operations Memo 12',
            ])
            ->assertRedirect('/admin/missions/'.$this->missionId);

        $this->assertDatabaseHas('mission_checklist_items', [
            'mission_id' => $this->missionId,
            'step_order' => 1,
            'source' => 'generated',
        ]);
        $this->assertDatabaseHas('mission_checklist_items', [
            'mission_id' => $this->missionId,
            'step_order' => 2,
            'description' => 'Notify the duty officer before closing the site.',
            'source' => 'barangay_policy',
            'policy_reference' => 'Barangay Operations Memo 12',
            'created_by' => $admin->id,
        ]);
    }

    public function test_only_assigned_personnel_can_add_a_policy_action(): void
    {
        $personnelUser = $this->createUser('personnel');
        $personnelId = (string) Str::uuid();
        DB::table('personnel')->insert([
            'id' => $personnelId,
            'user_id' => $personnelUser->id,
            'role' => 'public_works',
            'department' => 'Utility & Infrastructure',
        ]);
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $this->missionId,
            'personnel_id' => $personnelId,
        ]);

        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $this->actingAs($personnelUser)
            ->post(route('personnel.missions.checklist-items.store', $this->missionId), [
                'description' => 'Record the site condition in the duty log.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('mission_checklist_items', [
            'mission_id' => $this->missionId,
            'description' => 'Record the site condition in the duty log.',
            'source' => 'barangay_policy',
            'created_by' => $personnelUser->id,
        ]);
    }

    public function test_policy_action_cannot_be_added_to_a_mission_on_review_hold(): void
    {
        DB::table('missions')->where('id', $this->missionId)->update([
            'review_hold_at' => now(),
        ]);
        $admin = $this->createUser('admin');

        $this->actingAs($admin)
            ->post(route('admin.missions.checklist-items.store', $this->missionId), [
                'description' => 'Notify the duty officer.',
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('mission_checklist_items', 0);
    }

    private function createUser(string $role, bool $viewOnly = false): User
    {
        $user = new User;
        $user->forceFill([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'role' => $role,
            'first_name' => ucfirst($role),
            'last_name' => 'Tester',
            'is_view_only' => $viewOnly,
        ]);
        $user->save();

        return $user;
    }
}
