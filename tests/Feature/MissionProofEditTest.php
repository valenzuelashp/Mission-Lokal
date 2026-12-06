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

class MissionProofEditTest extends TestCase
{
    private string $barangayId;
    private string $missionId;
    private string $personnelId;
    private string $submitterId;
    private string $proofId;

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
            $table->string('title');
            $table->string('address_text')->nullable();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('department');
            $table->string('status');
            $table->dateTime('verified_at')->nullable();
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
        Schema::create('mission_proof', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('submitted_by')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('submitted_at', 3);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('location_accuracy_m', 8, 2)->nullable();
            $table->string('work_location')->nullable();
            $table->string('work_location_source')->nullable();
            $table->text('location_note')->nullable();
            $table->uuid('client_submission_id')->nullable();
        });
        Schema::create('mission_proof_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('proof_id');
            $table->string('storage_key');
            $table->string('mime_type');
            $table->dateTime('created_at')->nullable();
        });
        (require database_path('migrations/2026_12_06_000004_create_mission_proof_edits_table.php'))->up();

        $this->barangayId = (string) Str::uuid();
        $this->submitterId = (string) Str::uuid();
        $this->personnelId = (string) Str::uuid();
        $this->missionId = (string) Str::uuid();
        $this->proofId = (string) Str::uuid();
        $concernId = (string) Str::uuid();

        DB::table('users')->insert([
            'id' => $this->submitterId,
            'barangay_id' => $this->barangayId,
            'role' => 'personnel',
            'first_name' => 'Assigned',
            'last_name' => 'Submitter',
        ]);
        DB::table('personnel')->insert([
            'id' => $this->personnelId,
            'user_id' => $this->submitterId,
            'role' => 'staff',
            'department' => 'Maintenance',
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId,
            'title' => 'Repair reported street light',
            'address_text' => 'Main Road',
        ]);
        $mission = new Mission;
        $mission->forceFill([
            'id' => $this->missionId,
            'barangay_id' => $this->barangayId,
            'concern_id' => $concernId,
            'department' => 'Maintenance',
            'status' => 'completed',
        ]);
        $mission->save();
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $this->missionId,
            'personnel_id' => $this->personnelId,
        ]);
        DB::table('mission_proof')->insert([
            'id' => $this->proofId,
            'mission_id' => $this->missionId,
            'submitted_by' => $this->submitterId,
            'notes' => 'Completed the original repair and checked the light.',
            'submitted_at' => now(),
            'work_location' => 'Old location description',
            'work_location_source' => 'onsite_gps',
            'location_note' => 'Near the north corner.',
            'latitude' => 14.5,
            'longitude' => 120.9,
        ]);
        DB::table('mission_proof_media')->insert([
            'id' => (string) Str::uuid(),
            'proof_id' => $this->proofId,
            'storage_key' => 'proofs/submitted.jpg',
            'mime_type' => 'image/jpeg',
            'created_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'mission_proof_edits',
            'mission_proof_media',
            'mission_proof',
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

    public function test_submitter_can_correct_notes_and_location_before_verification_and_edits_are_audited(): void
    {
        $this->mockAccess();

        $this->actingAs(User::findOrFail($this->submitterId))
            ->patch(route('personnel.missions.proof.update', $this->missionId), [
                'notes' => 'Corrected report: replaced the faulty lamp and tested it after the repair.',
                'work_location' => 'Main Road, pole beside the north corner',
                'location_note' => 'The pole is across from the community center.',
            ])
            ->assertRedirect(route('personnel.missions.show', $this->missionId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('mission_proof', [
            'id' => $this->proofId,
            'notes' => 'Corrected report: replaced the faulty lamp and tested it after the repair.',
            'work_location' => 'Main Road, pole beside the north corner',
            'location_note' => 'The pole is across from the community center.',
            'work_location_source' => 'onsite_gps',
            'latitude' => 14.5,
            'longitude' => 120.9,
        ]);
        $this->assertDatabaseHas('mission_proof_edits', [
            'proof_id' => $this->proofId,
            'edited_by' => $this->submitterId,
        ]);
        $this->assertDatabaseCount('mission_proof_edits', 1);
    }

    public function test_non_submitter_and_verified_report_cannot_be_edited(): void
    {
        $otherUserId = (string) Str::uuid();
        $otherPersonnelId = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $otherUserId,
            'barangay_id' => $this->barangayId,
            'role' => 'personnel',
            'first_name' => 'Other',
            'last_name' => 'Assignee',
        ]);
        DB::table('personnel')->insert([
            'id' => $otherPersonnelId,
            'user_id' => $otherUserId,
            'role' => 'staff',
            'department' => 'Maintenance',
        ]);
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $this->missionId,
            'personnel_id' => $otherPersonnelId,
        ]);
        $this->mockAccess(2);

        $this->actingAs(User::findOrFail($otherUserId))
            ->patch(route('personnel.missions.proof.update', $this->missionId), [
                'notes' => 'Attempted change by a different assigned worker.',
                'work_location' => 'Changed location',
            ])
            ->assertStatus(409);

        DB::table('missions')->where('id', $this->missionId)->update([
            'status' => 'verified',
            'verified_at' => now(),
        ]);
        $this->actingAs(User::findOrFail($this->submitterId))
            ->patch(route('personnel.missions.proof.update', $this->missionId), [
                'notes' => 'Attempted edit after administrator verification.',
                'work_location' => 'Changed location',
            ])
            ->assertStatus(409);

        $this->assertSame('Completed the original repair and checked the light.', DB::table('mission_proof')->where('id', $this->proofId)->value('notes'));
        $this->assertDatabaseCount('mission_proof_edits', 0);
    }

    public function test_personnel_edit_page_shows_existing_photos_and_report_fields(): void
    {
        $this->mockAccess();

        $this->actingAs(User::findOrFail($this->submitterId))
            ->get(route('personnel.missions.proof.edit', $this->missionId), ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Personnel/Missions/EditProof')
            ->assertJsonPath('props.proof.notes', 'Completed the original repair and checked the light.')
            ->assertJsonPath('props.proof.work_location', 'Old location description')
            ->assertJsonCount(1, 'props.proof.photos');
    }

    private function mockAccess(int $times = 1): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->times($times);
        $this->app->instance(DepartmentMissionAccess::class, $access);
    }
}
