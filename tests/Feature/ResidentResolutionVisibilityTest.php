<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureResidentIsVerified;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentResolutionVisibilityTest extends TestCase
{
    private string $barangayId;
    private User $resident;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureBarangayIsActive::class,
            EnsureResidentIsVerified::class,
            EnsureUserHasRole::class,
            HandleInertiaRequests::class,
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->timestamps();
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('title');
            $table->text('description');
            $table->string('status')->default('resolved');
            $table->string('visibility')->default('public');
            $table->string('scope_status')->default('in_scope');
            $table->timestamp('archived_at')->nullable();
            $table->boolean('is_blotter_candidate')->default(false);
            $table->boolean('is_vawc')->default(false);
            $table->unsignedSmallInteger('category_id')->nullable();
            $table->unsignedSmallInteger('subcategory_id')->nullable();
        });
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('code');
        });
        Schema::create('concern_subcategories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('code');
            $table->boolean('force_private')->default(false);
        });
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->unsignedSmallInteger('suggested_subcategory_id')->nullable();
            $table->boolean('is_current')->default(true);
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('mission_resolution_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->string('title');
            $table->text('body');
            $table->json('media_ids')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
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
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role');
            $table->string('department');
        });
        Schema::create('mission_proof', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
        });
        Schema::create('mission_proof_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('proof_id');
            $table->string('storage_key');
            $table->string('mime_type');
            $table->timestamp('created_at')->nullable();
        });

        $this->barangayId = (string) Str::uuid();
        $this->resident = new User;
        $this->resident->forceFill([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'role' => 'resident',
            'first_name' => 'Resident',
            'last_name' => 'Tester',
        ]);
        $this->resident->save();
    }

    protected function tearDown(): void
    {
        foreach ([
            'mission_proof_media',
            'mission_proof',
            'personnel',
            'mission_personnel',
            'mission_resolution_posts',
            'missions',
            'concern_ai_analysis',
            'concern_subcategories',
            'concern_categories',
            'concerns',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_resident_resolution_feed_shows_only_published_verified_public_resolutions(): void
    {
        $visiblePostId = $this->createResolution('public', false, false, 'verified');
        $this->createResolution('private', false, false, 'verified');
        $this->createResolution('public', true, false, 'verified');
        $this->createResolution('public', false, true, 'verified');
        $this->createResolution('public', false, false, 'completed', true);
        $this->createResolution('public', false, false, 'verified', published: false);
        $this->createResolution('public', false, false, 'verified', true, (string) Str::uuid());
        $this->createResolution('public', false, false, 'verified', scopeStatus: 'out_of_scope');
        $this->createResolution('public', false, false, 'verified', archived: true);
        $this->createResolution('public', false, false, 'verified', forcePrivate: true);

        $this->actingAs($this->resident)
            ->get('/resolutions', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Resident/Resolutions')
            ->assertJsonCount(1, 'props.resolutionPosts.data')
            ->assertJsonPath('props.resolutionPosts.data.0.id', $visiblePostId);
    }

    private function createResolution(
        string $visibility,
        bool $isBlotter,
        bool $isVawc,
        string $missionStatus,
        bool $published = true,
        ?string $barangayId = null,
        string $scopeStatus = 'in_scope',
        bool $archived = false,
        bool $forcePrivate = false,
    ): string {
        $concernId = (string) Str::uuid();
        $missionId = (string) Str::uuid();
        $postId = (string) Str::uuid();
        if ($forcePrivate) {
            DB::table('concern_subcategories')->insert([
                'id' => 1,
                'code' => 'PRIVATE_TEST',
                'force_private' => true,
            ]);
        }
        DB::table('concerns')->insert([
            'id' => $concernId,
            'barangay_id' => $barangayId ?? $this->barangayId,
            'title' => 'Streetlight repaired',
            'description' => 'The reported streetlight was repaired.',
            'status' => 'resolved',
            'visibility' => $visibility,
            'scope_status' => $scopeStatus,
            'archived_at' => $archived ? now() : null,
            'is_blotter_candidate' => $isBlotter,
            'is_vawc' => $isVawc,
            'subcategory_id' => $forcePrivate ? 1 : null,
        ]);
        DB::table('missions')->insert([
            'id' => $missionId,
            'barangay_id' => $barangayId ?? $this->barangayId,
            'concern_id' => $concernId,
            'status' => $missionStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('mission_resolution_posts')->insert([
            'id' => $postId,
            'mission_id' => $missionId,
            'title' => 'Resolved: Streetlight repaired',
            'body' => 'The barangay verified that the streetlight has been repaired.',
            'media_ids' => json_encode([]),
            'is_published' => $published,
            'published_at' => $published ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $postId;
    }
}
