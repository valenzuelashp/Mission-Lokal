<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Notification;
use App\Models\User;
use App\Services\Missions\DepartmentMissionAccess;
use App\Services\Missions\MissionLifecycleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use Tests\Support\ConcernSchema;
use Tests\Support\PersonnelRosterSchema;
use Tests\TestCase;

class PersonnelMissionProofTest extends TestCase
{
    private User $personnelUser;

    private string $missionId;

    private string $personnelId;

    private string $adminId;

    private string $proofStoragePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([EnsureBarangayIsActive::class, EnsureUserHasRole::class, HandleInertiaRequests::class]);
        $this->proofStoragePath = storage_path('framework/testing/disks/personnel-proof-'.Str::uuid());
        config(['filesystems.disks.local.root' => $this->proofStoragePath]);
        Storage::forgetDisk('local');

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id')->nullable();
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role');
            $table->string('department');
            $table->timestamps();
        });
        PersonnelRosterSchema::create();
        Schema::create('concerns', function (Blueprint $table) {
            ConcernSchema::classification($table, true);
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description');
            $table->text('location')->nullable();
            $table->string('address_text')->nullable();
            $table->string('visibility')->default('public');
            $table->string('severity')->default('medium');
            $table->string('status')->default('under_review');
            $table->timestamps();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id')->nullable();
            $table->uuid('concern_id');
            $table->string('department')->nullable();
            $table->string('status');
            $table->date('due_date')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('mission_personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('personnel_id');
            $table->uuid('assigned_by')->nullable();
            $table->string('status')->default('assigned');
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('sms_sent_at')->nullable();
            $table->timestamps();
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
        });
        Schema::create('mission_external_referrals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
        });
        Schema::create('mission_external_referral_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('referral_id');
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
        });
        (require database_path('migrations/2026_11_26_000001_add_work_context_to_mission_proof.php'))->up();
        Schema::create('mission_proof_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('proof_id');
            $table->string('storage_key');
            $table->string('mime_type');
            $table->string('caption')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable();
            $table->string('channel');
            $table->string('event_type');
            $table->string('title');
            $table->text('body');
            $table->json('payload')->nullable();
            $table->boolean('is_read')->default(false);
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });

        $userId = (string) Str::uuid();
        $this->adminId = (string) Str::uuid();
        $this->personnelId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        $this->missionId = (string) Str::uuid();
        $barangayId = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $userId, 'barangay_id' => $barangayId, 'role' => 'personnel',
            'first_name' => 'Proof', 'last_name' => 'Tester', 'is_active' => true,
        ]);
        DB::table('users')->insert([
            'id' => $this->adminId, 'barangay_id' => $barangayId, 'role' => 'admin',
            'first_name' => 'Admin', 'last_name' => 'Tester', 'is_active' => true,
        ]);
        DB::table('personnel')->insert([
            'id' => $this->personnelId, 'user_id' => $userId, 'role' => 'staff',
            'department' => 'Maintenance',
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId, 'title' => 'Street light repair',
            'description' => 'The street light was repaired by assigned personnel.',
            'address_text' => 'Main Road',
        ]);
        DB::table('missions')->insert([
            'id' => $this->missionId, 'barangay_id' => $barangayId, 'concern_id' => $concernId,
            'department' => 'Maintenance', 'status' => 'in_progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(), 'mission_id' => $this->missionId,
            'personnel_id' => $this->personnelId, 'status' => 'in_progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mission_checklist_items')->insert([
            'id' => (string) Str::uuid(), 'mission_id' => $this->missionId,
            'step_order' => 1, 'description' => 'Inspect and repair the reported issue.',
            'is_completed' => true,
        ]);

        $this->personnelUser = new User;
        $this->personnelUser->forceFill([
            'id' => $userId, 'barangay_id' => $barangayId, 'role' => 'personnel',
            'first_name' => 'Proof', 'last_name' => 'Tester',
        ]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->proofStoragePath)) {
            File::deleteDirectory($this->proofStoragePath);
        }

        foreach ([
            'mission_status_history', 'concern_ai_analysis', 'concern_categories',
            'mission_external_referral_updates', 'mission_external_referrals',
            'notifications', 'mission_proof_media', 'mission_proof', 'mission_checklist_items',
            'mission_personnel', 'missions', 'concerns', 'personnel', 'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_portrait_proof_can_be_submitted_without_gps_and_retry_does_not_duplicate_it(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->times(4);
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->twice();
        $lifecycle->shouldReceive('recordStatusChange')->once();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);
        $submissionId = (string) Str::uuid();
        $payload = [
            'client_submission_id' => $submissionId,
            'notes' => 'Replaced the damaged street light and tested it.',
            'photos' => [$this->proofPhoto(480, 720), $this->proofPhoto(720, 480)],
            'work_location' => 'Main Road, Barangay Tambo',
            'work_location_source' => 'mission_location',
            'latitude' => null,
            'longitude' => null,
            'location_accuracy_m' => null,
        ];

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), $payload)
            ->assertRedirect(route('personnel.missions.index'));

        $this->assertDatabaseHas('mission_proof', [
            'mission_id' => $this->missionId,
            'client_submission_id' => $submissionId,
            'work_location_source' => 'mission_location',
            'work_location' => 'Main Road, Barangay Tambo',
            'latitude' => null,
            'longitude' => null,
        ]);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'completed']);
        $this->assertDatabaseCount('mission_proof_media', 2);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->adminId,
            'event_type' => 'proof_uploaded',
        ]);

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), ['client_submission_id' => $submissionId])
            ->assertRedirect(route('personnel.missions.index'));

        $this->assertDatabaseCount('mission_proof', 1);
        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), ['client_submission_id' => (string) Str::uuid()])
            ->assertRedirect(route('personnel.missions.show', $this->missionId))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('proof_already_submitted', true);
        $this->assertDatabaseCount('mission_proof', 1);
        $this->assertDatabaseCount('mission_proof_media', 2);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_personnel_inbox_shows_unread_items_and_marks_only_visible_items_read_on_request(): void
    {
        $notification = Notification::create([
            'user_id' => $this->personnelUser->id,
            'channel' => 'in_app',
            'event_type' => 'personnel_account_created',
            'title' => 'Personnel account created',
            'body' => 'Your personnel account is active.',
            'payload' => [],
            'is_read' => false,
        ]);
        $inaccessibleMissionNotification = Notification::create([
            'user_id' => $this->personnelUser->id,
            'channel' => 'in_app',
            'event_type' => 'mission_updated',
            'title' => 'Mission update',
            'body' => 'A mission was updated.',
            'payload' => ['mission_id' => (string) Str::uuid()],
            'is_read' => false,
        ]);

        $this->actingAs($this->personnelUser)
            ->get(route('personnel.notifications'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Notifications')
                ->where('unread_count', 1)
                ->has('notifications', 1)
                ->where('notifications.0.id', $notification->id)
                ->where('notifications.0.read', false));
        $this->assertFalse($notification->fresh()->is_read);
        $this->assertFalse($inaccessibleMissionNotification->fresh()->is_read);

        $this->post(route('personnel.notifications.read-all'))->assertRedirect();
        $this->assertTrue($notification->fresh()->is_read);
        $this->assertFalse($inaccessibleMissionNotification->fresh()->is_read);
    }

    public function test_assigned_personnel_can_open_the_proof_form(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $this->actingAs($this->personnelUser)
            ->get(route('personnel.missions.proof', $this->missionId), ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Personnel/Missions/Proof')
            ->assertJsonPath('props.mission.id', $this->missionId)
            ->assertJsonPath('props.mission.work_location', 'Main Road');
    }

    public function test_proof_submission_can_omit_optional_gps_fields(): void
    {
        $this->mockProofSubmission();

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), $this->proofPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('personnel.missions.index'));

        $this->assertDatabaseHas('mission_proof', [
            'mission_id' => $this->missionId,
            'work_location_source' => 'mission_location',
            'latitude' => null,
            'longitude' => null,
            'location_accuracy_m' => null,
        ]);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'completed']);
        $this->assertDatabaseCount('mission_proof_media', 1);
    }

    public function test_onsite_gps_requires_coordinates_and_accuracy(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);
        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->once();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), [
                ...$this->proofPayload(),
                'work_location_source' => 'onsite_gps',
            ])
            ->assertSessionHasErrors(['latitude', 'longitude', 'location_accuracy_m']);

        $this->assertDatabaseCount('mission_proof', 0);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'in_progress']);
    }

    public function test_proof_gps_outside_the_resident_reporting_area_is_accepted(): void
    {
        $this->mockProofSubmission();

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), [
                ...$this->proofPayload(),
                'work_location_source' => 'onsite_gps',
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'location_accuracy_m' => 25,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('personnel.missions.index'));

        $this->assertDatabaseHas('mission_proof', [
            'mission_id' => $this->missionId,
            'work_location_source' => 'onsite_gps',
            'work_location' => 'Main Road, Barangay Tambo',
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'location_accuracy_m' => 25,
        ]);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'completed']);
    }

    public function test_gps_accuracy_larger_than_the_database_field_is_a_validation_error(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);
        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->once();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), [
                ...$this->proofPayload(),
                'work_location_source' => 'onsite_gps',
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'location_accuracy_m' => 1000000,
            ])
            ->assertSessionHasErrors('location_accuracy_m');

        $this->assertDatabaseCount('mission_proof', 0);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'in_progress']);
    }

    public function test_locked_session_blocks_the_proof_form_and_upload(): void
    {
        $this->personnelUser->forceFill([
            'active_session_token' => 'proof-test-session',
            'session_pin_hash' => 'enrolled-pin-hash',
            'session_locked_at' => now(),
        ]);
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldNotReceive('assertCanView');
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $this->actingAs($this->personnelUser)
            ->withSession(['active_session_token' => 'proof-test-session'])
            ->get(route('personnel.missions.proof', $this->missionId), ['X-Inertia' => 'true'])
            ->assertStatus(423)
            ->assertJsonPath('code', 'session_locked');

        $this->post(route('personnel.missions.proof.store', $this->missionId), $this->proofPayload(), ['X-Inertia' => 'true'])
            ->assertStatus(423)
            ->assertJsonPath('code', 'session_locked');

        $this->getJson(route('personnel.missions.proof.status', $this->missionId))
            ->assertStatus(423)->assertJsonPath('code', 'session_locked');

        $this->assertDatabaseCount('mission_proof', 0);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'in_progress']);
    }

    public function test_proof_form_and_submission_work_with_real_access_checks_and_lifecycle_writes(): void
    {
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('code');
        });
        Schema::table('concerns', fn (Blueprint $table) => $table->unsignedSmallInteger('category_id')->default(1));
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->uuid('suggested_subcategory_id')->nullable();
            $table->boolean('is_current')->default(true);
        });
        (require database_path('migrations/2026_06_19_071142_create_mission_status_history_table.php'))->up();
        DB::table('concern_categories')->insert(['id' => 1, 'code' => 'PROPERTY']);
        DB::table('personnel')->where('id', $this->personnelId)->update(['role' => 'maintenance']);
        $this->personnelUser->forceFill(['is_active' => true, 'password' => Hash::make('ProofTesterPassword123!')]);
        $this->personnelUser->setRelation('residentProfile', null);
        $this->withMiddleware([EnsureUserHasRole::class, HandleInertiaRequests::class]);
        $this->withoutVite();

        $this->actingAs($this->personnelUser)
            ->get(route('personnel.missions.proof', $this->missionId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personnel/Missions/Proof')
                ->where('mission.work_location', 'Main Road'));

        $this->post(route('personnel.missions.proof.store', $this->missionId), $this->proofPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('personnel.missions.index'));

        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'completed']);
        $this->assertDatabaseHas('mission_status_history', [
            'mission_id' => $this->missionId,
            'from_status' => 'in_progress',
            'to_status' => 'completed',
            'actor_id' => $this->personnelUser->id,
        ]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->adminId, 'event_type' => 'proof_uploaded']);
        Storage::disk('local')->assertExists(DB::table('mission_proof_media')->value('storage_key'));
    }

    public function test_failed_photo_storage_keeps_the_mission_open_and_removes_partial_uploads(): void
    {
        $this->mockProofSubmission(false);
        $disk = Storage::disk('local');
        $failingDisk = Mockery::mock($disk)->makePartial();
        $writes = 0;
        $failingDisk->shouldReceive('put')->twice()->andReturnUsing(
            function ($path, $contents, $options = []) use ($disk, &$writes) {
                return $writes++ === 0 ? $disk->put($path, $contents, $options) : false;
            },
        );
        Storage::shouldReceive('disk')->with('local')->andReturn($failingDisk);

        $this->actingAs($this->personnelUser)
            ->from(route('personnel.missions.proof', $this->missionId))
            ->post(route('personnel.missions.proof.store', $this->missionId), [
                ...$this->proofPayload(),
                'photos' => [$this->proofPhoto(), $this->proofPhoto()],
            ])
            ->assertRedirect(route('personnel.missions.proof', $this->missionId))
            ->assertSessionHasErrors('photos');

        $this->assertDatabaseCount('mission_proof', 0);
        $this->assertDatabaseCount('mission_proof_media', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'in_progress']);
        $this->assertCount(0, File::allFiles($this->proofStoragePath));
    }

    public function test_photo_storage_exceptions_return_a_form_error_instead_of_a_server_error(): void
    {
        $this->mockProofSubmission(false);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andThrow(UnableToWriteFile::atLocation('proofs', 'Permission denied'));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->actingAs($this->personnelUser)
            ->from(route('personnel.missions.proof', $this->missionId))
            ->post(route('personnel.missions.proof.store', $this->missionId), $this->proofPayload())
            ->assertRedirect(route('personnel.missions.proof', $this->missionId))
            ->assertSessionHasErrors('photos');

        $this->assertDatabaseCount('mission_proof', 0);
        $this->assertDatabaseHas('missions', ['id' => $this->missionId, 'status' => 'in_progress']);
    }

    public function test_proof_status_checks_the_server_and_detects_completion_on_another_device(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->twice();
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $response = $this->actingAs($this->personnelUser)
            ->getJson(route('personnel.missions.proof.status', $this->missionId))
            ->assertOk()
            ->assertJsonPath('mission_id', $this->missionId)
            ->assertJsonPath('proof_submitted', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        DB::table('mission_proof')->insert([
            'id' => (string) Str::uuid(), 'mission_id' => $this->missionId,
            'submitted_by' => $this->personnelUser->id, 'submitted_at' => now(),
        ]);
        $this->getJson(route('personnel.missions.proof.status', $this->missionId))
            ->assertOk()->assertJsonPath('proof_submitted', true);
    }

    public function test_completion_between_the_status_check_and_upload_keeps_the_existing_proof(): void
    {
        $checks = 0;
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->twice()->andReturnUsing(function () use (&$checks) {
            if (++$checks === 2) {
                DB::table('mission_proof')->insert([
                    'id' => (string) Str::uuid(), 'mission_id' => $this->missionId,
                    'submitted_by' => $this->personnelUser->id, 'submitted_at' => now(),
                ]);
            }
        });
        $this->app->instance(DepartmentMissionAccess::class, $access);
        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->once();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), $this->proofPayload())
            ->assertRedirect(route('personnel.missions.show', $this->missionId))
            ->assertSessionHasNoErrors()->assertSessionHas('proof_already_submitted', true);
        $this->assertDatabaseCount('mission_proof', 1);
        $this->assertDatabaseCount('mission_proof_media', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_proof_status_is_not_available_to_unassigned_personnel(): void
    {
        DB::table('mission_personnel')->delete();
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldNotReceive('assertCanView');
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $this->actingAs($this->personnelUser)
            ->getJson(route('personnel.missions.proof.status', $this->missionId))
            ->assertNotFound();
    }

    public function test_completed_proof_form_redirects_to_the_existing_proof(): void
    {
        DB::table('mission_proof')->insert([
            'id' => (string) Str::uuid(), 'mission_id' => $this->missionId,
            'submitted_by' => $this->personnelUser->id, 'submitted_at' => now(),
        ]);
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);

        $this->actingAs($this->personnelUser)
            ->get(route('personnel.missions.proof', $this->missionId))
            ->assertRedirect(route('personnel.missions.show', $this->missionId))
            ->assertSessionHas('proof_already_submitted', true);
    }

    public function test_invalid_phone_photo_returns_a_specific_validation_message(): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->once();
        $this->app->instance(DepartmentMissionAccess::class, $access);
        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->once();
        $this->app->instance(MissionLifecycleService::class, $lifecycle);

        $this->actingAs($this->personnelUser)
            ->post(route('personnel.missions.proof.store', $this->missionId), [
                ...$this->proofPayload(), 'photos' => [$this->proofPhoto(320, 240)],
            ])
            ->assertSessionHasErrors(['photos.0' => 'Each proof photo must be at least 720 × 480 pixels in either orientation.']);
        $this->assertDatabaseCount('mission_proof', 0);
    }

    private function mockProofSubmission(bool $succeeds = true): void
    {
        $access = Mockery::mock(DepartmentMissionAccess::class);
        $access->shouldReceive('assertCanView')->twice();
        $this->app->instance(DepartmentMissionAccess::class, $access);
        $lifecycle = Mockery::mock(MissionLifecycleService::class);
        $lifecycle->shouldReceive('ensureChecklist')->twice();
        if ($succeeds) {
            $lifecycle->shouldReceive('recordStatusChange')->once();
        } else {
            $lifecycle->shouldNotReceive('recordStatusChange');
        }
        $this->app->instance(MissionLifecycleService::class, $lifecycle);
    }

    private function proofPayload(): array
    {
        return [
            'client_submission_id' => (string) Str::uuid(),
            'notes' => 'Replaced the damaged street light and tested it.',
            'photos' => [$this->proofPhoto()],
            'work_location' => 'Main Road, Barangay Tambo',
            'work_location_source' => 'mission_location',
        ];
    }

    private function proofPhoto(int $width = 720, int $height = 480): UploadedFile
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)).$type.$data.pack('H*', hash('crc32b', $type.$data));
        };
        $pixels = str_repeat("\0".str_repeat("\0\0\0", $width), $height);
        $png = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress($pixels))
            .$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('work-proof.png', $png);
    }
}
