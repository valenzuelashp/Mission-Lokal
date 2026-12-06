<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Mission;
use App\Models\User;
use App\Services\Missions\DepartmentMissionAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class MissionExternalReferralTest extends TestCase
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
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('department');
            $table->string('status');
            $table->uuid('created_by')->nullable();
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

        (require database_path('migrations/2026_12_06_000001_create_mission_external_agency_referrals_tables.php'))->up();
        (require database_path('migrations/2026_12_06_000002_add_assessment_reasons_to_mission_external_referrals.php'))->up();

        $this->barangayId = (string) Str::uuid();
        $admin = $this->createUser('admin');
        $mission = new Mission;
        $mission->forceFill([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'concern_id' => (string) Str::uuid(),
            'department' => 'Utility & Infrastructure',
            'status' => 'assigned',
            'created_by' => $admin->id,
        ]);
        $mission->save();
        $this->missionId = $mission->id;
    }

    protected function tearDown(): void
    {
        foreach ([
            'mission_external_referral_updates',
            'mission_external_referrals',
            'mission_personnel',
            'personnel',
            'missions',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_admin_can_record_a_referral_and_append_status_history(): void
    {
        $admin = $this->createUser('admin');

        $this->actingAs($admin)
            ->post(route('admin.missions.external-referrals.store', $this->missionId), [
                'agency_name' => 'Meralco',
                'external_reference' => 'REQ-1042',
                'note' => 'Reported a downed line and requested a utility crew.',
                'assessment_reasons' => ['safety_escalation'],
                'external_need_confirmed' => '1',
            ])
            ->assertRedirect();

        $referral = DB::table('mission_external_referrals')->first();
        $this->assertSame('pending', $referral->status);
        $this->assertSame('REQ-1042', $referral->external_reference);
        $this->assertSame(['safety_escalation'], json_decode($referral->assessment_reasons, true));
        $this->assertDatabaseHas('mission_external_referral_updates', [
            'referral_id' => $referral->id,
            'status' => 'pending',
            'note' => 'Reported a downed line and requested a utility crew.',
            'user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.missions.external-referrals.updates.store', [$this->missionId, $referral->id]), [
                'status' => 'awaiting_response',
                'note' => 'Agency acknowledged the report; crew dispatch is pending.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('mission_external_referrals', [
            'id' => $referral->id,
            'status' => 'awaiting_response',
        ]);
        $this->assertDatabaseCount('mission_external_referral_updates', 2);
    }

    public function test_only_assigned_personnel_can_record_external_referrals(): void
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
            ->post(route('personnel.missions.external-referrals.store', $this->missionId), [
                'agency_name' => 'Meralco',
                'note' => 'Requested a qualified utility crew.',
                'assessment_reasons' => ['agency_authority'],
                'external_need_confirmed' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseCount('mission_external_referrals', 1);
        $this->assertDatabaseCount('mission_external_referral_updates', 1);
    }

    public function test_external_referral_requires_a_valid_reason_and_confirmation(): void
    {
        $admin = $this->createUser('admin');

        $this->actingAs($admin)
            ->from('/admin/missions/'.$this->missionId)
            ->post(route('admin.missions.external-referrals.store', $this->missionId), [
                'agency_name' => 'Meralco',
                'external_need_confirmed' => false,
            ])
            ->assertRedirect('/admin/missions/'.$this->missionId)
            ->assertSessionHasErrors(['assessment_reasons', 'external_need_confirmed']);

        $this->assertDatabaseCount('mission_external_referrals', 0);

        $this->actingAs($admin)
            ->from('/admin/missions/'.$this->missionId)
            ->post(route('admin.missions.external-referrals.store', $this->missionId), [
                'agency_name' => 'Meralco',
                'assessment_reasons' => ['not_a_valid_reason'],
                'external_need_confirmed' => '1',
            ])
            ->assertSessionHasErrors(['assessment_reasons.0']);

        $this->assertDatabaseCount('mission_external_referrals', 0);
    }

    public function test_view_only_admin_cannot_change_external_referral_records(): void
    {
        $admin = $this->createUser('admin', true);

        $this->actingAs($admin)
            ->post(route('admin.missions.external-referrals.store', $this->missionId), [
                'agency_name' => 'Meralco',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('mission_external_referrals', 0);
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
