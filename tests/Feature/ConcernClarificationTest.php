<?php

namespace Tests\Feature;

use App\Enums\PersonnelShift;
use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureResidentIsVerified;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\Ai\ProcessConcernWithAi;
use App\Models\Concern;
use App\Models\ConcernAiAnalysis;
use App\Models\ConcernClarification;
use App\Models\ConcernReanalysis;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ConcernSchema;
use Tests\Support\PersonnelRosterSchema;
use Tests\TestCase;

class ConcernClarificationTest extends TestCase
{
    private string $barangayId;

    private User $admin;

    private User $resident;

    private Concern $concern;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class, EnsureResidentIsVerified::class]);
        $this->barangayId = (string) Str::uuid();

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('account_id');
            $table->string('role');
            $table->string('admin_type')->nullable();
            $table->boolean('is_view_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('first_name');
            $table->string('last_name');
            $table->timestamps();
        });
        Schema::create('concerns', function (Blueprint $table) {
            ConcernSchema::classification($table, false);
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('reporter_id')->nullable();
            $table->uuid('intake_logged_by')->nullable();
            $table->uuid('duplicate_of_id')->nullable();
            $table->unsignedSmallInteger('category_id')->nullable();
            $table->unsignedSmallInteger('subcategory_id')->nullable();
            $table->string('intake_channel')->default('resident_portal');
            $table->string('title');
            $table->text('description');
            $table->string('status')->default('under_review');
            $table->string('visibility')->default('public');
            $table->string('severity')->default('high');
            $table->boolean('is_blotter_candidate')->default(false);
            $table->text('location')->nullable();
            $table->string('address_text')->nullable();
            $table->text('closed_summary')->nullable();
            $table->uuid('staff_reviewed_by')->nullable();
            $table->timestamp('staff_reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('concern_withdrawal_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->uuid('reporter_id');
            $table->text('reason')->nullable();
            $table->string('status')->default('pending');
            $table->uuid('decided_by')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('barangay_id');
            $table->uuid('actor_id');
            $table->string('action');
            $table->string('entity_type');
            $table->uuid('entity_id');
            $table->text('metadata')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('blotters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('complainant_id');
            $table->string('ticket_number')->nullable();
            $table->string('type')->default('two_party');
            $table->timestamp('incident_at')->nullable();
            $table->string('status')->default('pending_approval');
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_15_120000_create_concern_clarifications_table.php'))->up();
        (require database_path('migrations/2026_07_21_170342_create_notifications_table.php'))->up();

        // Minimal related tables let the real report pages verify serialization privacy.
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
        });
        Schema::create('resident_badges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('name');
            $table->unsignedInteger('threshold')->default(0);
        });
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('name');
            $table->string('code');
        });
        Schema::create('concern_subcategories', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('code');
            $table->boolean('force_private')->default(false);
        });
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->unsignedInteger('content_revision')->default(1);
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->unsignedSmallInteger('suggested_category_id')->nullable();
            $table->unsignedSmallInteger('suggested_subcategory_id')->nullable();
            $table->uuid('duplicate_candidate_id')->nullable();
            $table->boolean('is_current')->default(true);
            $table->decimal('severity_confidence', 4, 3)->nullable();
            $table->json('raw_model_output')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_15_130000_create_concern_reanalyses_table.php'))->up();
        Schema::create('concern_votes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->uuid('user_id');
            $table->integer('vote');
        });
        Schema::create('concern_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
        });
        Schema::create('concern_status_history', function (Blueprint $table) {
            $table->id();
            $table->uuid('concern_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->uuid('actor_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->string('status')->default('assigned');
            $table->timestamp('verified_at')->nullable();
        });
        Schema::create('mission_proof', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('submitted_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });
        Schema::create('resident_report_appeals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->string('status')->default('pending');
            $table->text('reason')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->string('department')->nullable();
            $table->string('shift')->nullable();
            $table->boolean('is_active')->default(true);
        });
        PersonnelRosterSchema::create();
        Schema::create('concern_duplicate_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('primary_concern_id');
            $table->uuid('linked_concern_id');
            $table->string('link_type');
            $table->uuid('created_by');
            $table->timestamp('created_at')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('ST_X', fn () => 120.9934);
        DB::connection()->getPdo()->sqliteCreateFunction('ST_Y', fn () => 14.5173);

        $this->admin = $this->actor('admin');
        $this->resident = $this->actor('resident');
        $this->concern = Concern::create([
            'barangay_id' => $this->barangayId,
            'reporter_id' => $this->resident->id,
            'title' => 'Baha dito sa amin',
            'description' => 'May baha dito.',
            'status' => 'under_review',
            'severity' => 'high',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('concern_reanalyses');
        foreach (['concern_clarifications', 'notifications', 'concern_duplicate_links', 'personnel', 'missions',
            'announcements', 'announcement_volunteers', 'mission_resolution_posts',
            'concern_status_history', 'concern_media', 'concern_votes', 'concern_ai_analysis', 'blotters', 'resident_report_appeals',
            'mission_proof',
            'concern_subcategories', 'concern_categories', 'resident_badges', 'resident_profiles', 'audit_logs',
            'concern_withdrawal_requests', 'concerns', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_admin_reviews_questions_and_resident_replies_without_changing_original_report(): void
    {
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['Which landmark is affected?', 'Is water entering houses?']])
            ->assertRedirect()->assertSessionHasNoErrors();

        $entry = $this->concern->clarifications()->firstOrFail();
        $this->assertSame(['Which landmark is affected?', 'Is water entering houses?'], $entry->questions);
        $notification = Notification::where('user_id', $this->resident->id)->firstOrFail();
        $this->assertSame('concern_clarification_requested', $notification->event_type);
        $this->assertSame($this->concern->id, $notification->payload['concern_id']);

        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['responses' => ['Near the school gate.', 'Water is entering two houses.']])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($entry->fresh()->answered_at);
        $this->assertSame("Answer to question 1:\nNear the school gate.\n\nAnswer to question 2:\nWater is entering two houses.", $entry->fresh()->response);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->admin->id, 'event_type' => 'concern_clarification_answered']);
        $this->assertSame('May baha dito.', $this->concern->fresh()->description);
        $this->assertSame('high', $this->concern->fresh()->severity);
        $this->assertSame('under_review', $this->concern->fresh()->status->value);

        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['When did the flooding begin?']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->concern->clarifications()->count());
    }

    public function test_report_queue_sorts_priority_and_community_support_before_pagination(): void
    {
        $routineReports = [];
        for ($index = 0; $index < 11; $index++) {
            $routineReports[] = Concern::create([
                'barangay_id' => $this->barangayId,
                'title' => 'Routine street maintenance',
                'description' => 'A routine maintenance report.',
                'status' => 'submitted',
                'severity' => 'medium',
            ]);
        }

        $urgentReport = Concern::create([
            'barangay_id' => $this->barangayId,
            'title' => 'Fire flood live wire electrical collapse injury danger gas leak outbreak',
            'description' => 'Immediate safety response required.',
            'status' => 'submitted',
            'severity' => 'medium',
        ]);
        DB::table('concerns')->where('id', $urgentReport->id)->update([
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $this->actingAs($this->admin)
            ->get('/admin/reports?per_page=10', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.concern_id', $urgentReport->id)
            ->assertJsonPath('props.reports.0.rank', 1)
            ->assertJsonPath('props.reports.0.priority_score', 473)
            ->assertJsonPath('props.pagination.total', 13);

        $upvotedReport = $routineReports[0];
        foreach (range(1, 3) as $vote) {
            DB::table('concern_votes')->insert([
                'id' => (string) Str::uuid(),
                'concern_id' => $upvotedReport->id,
                'user_id' => (string) Str::uuid(),
                'vote' => 1,
            ]);
        }

        $this->actingAs($this->admin)
            ->get('/admin/reports?sort=community&per_page=10', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.concern_id', $upvotedReport->id)
            ->assertJsonPath('props.filters.sort', 'community');

        $this->actingAs($this->admin)
            ->get('/admin/reports?sort=community&per_page=10&page=2', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.rank', 11);
    }

    public function test_only_one_unanswered_request_can_be_sent(): void
    {
        $this->entry();
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['Another question?']])
            ->assertSessionHasErrors('questions');
        $this->assertSame(1, $this->concern->clarifications()->count());
        $this->assertSame(0, Notification::count());
    }

    public function test_only_original_reporter_can_reply_even_for_a_public_concern(): void
    {
        $entry = $this->entry();
        $this->actingAs($this->actor('resident'))->post($this->replyUrl($entry), ['response' => 'Unauthorized reply'])->assertForbidden();
        $this->actingAs($this->actor('resident', (string) Str::uuid()))->post($this->replyUrl($entry), ['response' => 'Other barangay'])->assertNotFound();
        $this->assertNull($entry->fresh()->response);
    }

    public function test_cross_barangay_admins_view_only_admins_and_other_roles_cannot_send_questions(): void
    {
        $payload = ['questions' => ['Where is it?']];
        $this->actingAs($this->actor('admin', (string) Str::uuid()))->post($this->requestUrl(), $payload)->assertNotFound();
        $viewOnly = $this->actor('admin');
        $viewOnly->forceFill(['is_view_only' => true])->save();
        $this->actingAs($viewOnly)->post($this->requestUrl(), $payload)->assertForbidden();
        $this->actingAs($this->resident)->post($this->requestUrl(), $payload)->assertForbidden();
        $this->actingAs($this->actor('personnel'))->post($this->requestUrl(), $payload)->assertForbidden();
        $this->assertSame(0, ConcernClarification::count());
    }

    public function test_reply_must_belong_to_the_concern_and_cannot_be_overwritten(): void
    {
        $entry = $this->entry();
        $other = $this->concern->replicate();
        $other->save();
        $this->actingAs($this->resident)->post("/concerns/{$other->id}/clarifications/{$entry->id}/reply", ['response' => 'Wrong concern'])->assertNotFound();
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['response' => 'Original reply'])->assertSessionHasNoErrors();
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['response' => 'Replacement reply'])->assertSessionHasErrors('response');
        $this->assertSame('Original reply', $entry->fresh()->response);
        $this->assertSame(1, Notification::where('event_type', 'concern_clarification_answered')->count());
    }

    public function test_closed_or_dispatched_concerns_cannot_receive_new_requests_or_replies(): void
    {
        $entry = $this->entry();
        $this->concern->update(['status' => 'active']);
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['Where is it?']])->assertSessionHasErrors('questions');
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['response' => 'A late reply'])->assertSessionHasErrors('response');
        $this->assertNull($entry->fresh()->response);
    }

    public function test_dispatched_concerns_are_no_longer_labeled_as_awaiting_a_reply(): void
    {
        $this->entry();
        $this->concern->update(['status' => 'active']);

        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.reports.0.clarification_status', null);
        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.concern.can_reply_to_clarification', false);
    }

    public function test_accountless_intake_cannot_receive_an_in_app_request(): void
    {
        $this->concern->update(['reporter_id' => null]);
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['Where is it?']])->assertSessionHasErrors('questions');
        $this->assertSame(0, Notification::count());
    }

    public function test_questions_and_replies_are_validated(): void
    {
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['  ']])->assertSessionHasErrors('questions.0');
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['Where?', 'Where?']])->assertSessionHasErrors('questions.0');
        $this->actingAs($this->admin)->post($this->requestUrl(), ['questions' => ['One?', 'Two?', 'Three?', 'Four?', 'Five?', 'Six?']])->assertSessionHasErrors('questions');
        $entry = $this->entry();
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['responses' => []])->assertSessionHasErrors('responses');
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['responses' => ['', 'extra']])->assertSessionHasErrors('responses');
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['responses' => [str_repeat('a', 951)]])->assertSessionHasErrors('responses.0');
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['response' => '  '])->assertSessionHasErrors('response');
        $this->actingAs($this->resident)->post($this->replyUrl($entry), ['response' => str_repeat('a', 5001)])->assertSessionHasErrors('response');
        $this->assertNull($entry->fresh()->response);
    }

    public function test_resident_can_answer_questions_individually_and_leave_one_blank(): void
    {
        $entry = $this->concern->clarifications()->create([
            'requested_by' => $this->admin->id,
            'questions' => ['Which landmark is affected?', 'Are any homes flooded?'],
        ]);

        $this->actingAs($this->resident)->post($this->replyUrl($entry), [
            'responses' => ['Near the school gate.', ''],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame("Answer to question 1:\nNear the school gate.", $entry->fresh()->response);
    }

    public function test_other_residents_cannot_see_questions_or_replies_in_a_public_report(): void
    {
        $entry = $this->entry();
        $entry->update(['response' => 'Private reply for staff only.', 'answered_at' => now()]);
        $this->actingAs($this->actor('resident'))->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.concern.clarifications', [])
            ->assertJsonPath('props.concern.can_reply_to_clarification', false)
            ->assertJsonPath('props.concern.has_pending_clarification', false)
            ->assertDontSee('Private reply for staff only.');

        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.concern.clarifications.0.response', 'Private reply for staff only.')
            ->assertJsonPath('props.concern.has_pending_clarification', false);
    }

    public function test_only_reporter_sees_private_verified_completion_notes(): void
    {
        $this->concern->update(['status' => 'resolved', 'visibility' => 'private']);
        $missionId = (string) Str::uuid();
        $verifiedAt = now();

        DB::table('missions')->insert([
            'id' => $missionId,
            'concern_id' => $this->concern->id,
            'status' => 'verified',
            'verified_at' => $verifiedAt,
        ]);
        DB::table('mission_proof')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $missionId,
            'submitted_by' => $this->admin->id,
            'notes' => 'Personnel cleared the blocked drain and verified water flow.',
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->resident)
            ->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concern.private_resolution.notes', 'Personnel cleared the blocked drain and verified water flow.')
            ->assertJsonPath('props.concern.private_resolution.verified_at', $verifiedAt->timezone('Asia/Manila')->format('M d, Y g:i A'));

        $this->actingAs($this->actor('resident'))
            ->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertForbidden();
    }

    public function test_owner_sees_a_pending_clarification_indicator_in_the_report_detail(): void
    {
        $this->entry();

        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.concern.has_pending_clarification', true)
            ->assertJsonPath('props.concern.can_reply_to_clarification', true);
    }

    public function test_reporter_sees_private_category_rerouting_in_tracking_cards_and_details(): void
    {
        DB::table('concern_categories')->insert([
            ['id' => 8, 'code' => 'NOISE', 'name' => 'Public Disturbance'],
            ['id' => 9, 'code' => 'VAWC', 'name' => 'Domestic abuse and family safety'],
        ]);
        $this->concern->update([
            'original_category_id' => 8, 'category_id' => 9,
            'category_realignment_reason' => 'The incident details describe abuse of a child.',
        ]);

        $this->actingAs($this->resident)->get('/blotters', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concerns.0.category_rerouted', true)
            ->assertJsonPath('props.concerns.0.original_category', 'Public Disturbance')
            ->assertJsonPath('props.concerns.0.category', 'Domestic abuse and family safety')
            ->assertJsonPath('props.concerns.0.category_realignment_reason', 'The incident details describe abuse of a child.');

        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concern.category_rerouted', true)
            ->assertJsonPath('props.concern.original_category', 'Public Disturbance')
            ->assertJsonPath('props.concern.category', 'Domestic abuse and family safety')
            ->assertJsonPath('props.concern.visibility', 'private');

        $otherResident = $this->actor('resident');
        $this->actingAs($otherResident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])->assertForbidden();
        $this->actingAs($otherResident)->get('/blotters', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonCount(0, 'props.concerns');
    }

    public function test_category_routing_history_is_hidden_from_other_residents_of_a_public_report(): void
    {
        DB::table('concern_categories')->insert([
            ['id' => 1, 'code' => 'INFRA', 'name' => 'Road and utility problems'],
            ['id' => 2, 'code' => 'DRAINAGE', 'name' => 'Flooding and blocked drains'],
        ]);
        $this->concern->update([
            'original_category_id' => 1, 'category_id' => 2,
            'category_realignment_reason' => 'The description reports a blocked canal.',
        ]);

        $this->actingAs($this->actor('resident'))->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concern.category', 'Flooding and blocked drains')
            ->assertJsonPath('props.concern.category_rerouted', false)
            ->assertJsonPath('props.concern.original_category', null)
            ->assertJsonPath('props.concern.category_realignment_reason', null)
            ->assertDontSee('The description reports a blocked canal.');
    }

    public function test_feed_cards_expose_rerouting_only_to_the_reporter_and_keep_vawc_private(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
        });
        Schema::create('announcement_volunteers', function (Blueprint $table) {
            $table->uuid('announcement_id');
            $table->uuid('user_id');
        });
        Schema::create('mission_resolution_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
        });
        DB::table('concern_categories')->insert([
            ['id' => 1, 'code' => 'INFRA', 'name' => 'Road and utility problems'],
            ['id' => 2, 'code' => 'DRAINAGE', 'name' => 'Flooding and blocked drains'],
            ['id' => 9, 'code' => 'VAWC', 'name' => 'Domestic abuse and family safety'],
        ]);
        $this->concern->update([
            'original_category_id' => 1, 'category_id' => 2,
            'category_realignment_reason' => 'The description reports a blocked canal.',
        ]);
        $this->actingAs($this->resident)->get('/feed', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concerns.data.0.category_rerouted', true)
            ->assertJsonPath('props.concerns.data.0.original_category', 'Road and utility problems')
            ->assertJsonPath('props.concerns.data.0.category', 'Flooding and blocked drains');

        $otherResident = $this->actor('resident');
        $this->actingAs($otherResident)->get('/feed', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concerns.data.0.category', 'Flooding and blocked drains')
            ->assertJsonMissingPath('props.concerns.data.0.category_rerouted')
            ->assertJsonMissingPath('props.concerns.data.0.original_category')
            ->assertDontSee('The description reports a blocked canal.');

        $this->concern->update(['category_id' => 9]);
        $this->actingAs($this->resident)->get('/feed', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concerns.data.0.category_rerouted', true)
            ->assertJsonPath('props.concerns.data.0.category', 'Domestic abuse and family safety')
            ->assertJsonPath('props.concerns.data.0.visibility', 'private');
        $this->actingAs($otherResident)->get('/feed', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonCount(0, 'props.concerns.data');
    }

    public function test_unchanged_categories_do_not_show_a_rerouting_notice_even_with_a_stale_reason(): void
    {
        DB::table('concern_categories')->insert(['id' => 1, 'code' => 'DRAINAGE', 'name' => 'Flooding and blocked drains']);
        $this->concern->update([
            'category_id' => 1, 'original_category_id' => 1,
            'category_realignment_reason' => 'An old assessment reason.',
        ]);

        $this->actingAs($this->resident)->get('/blotters', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concerns.0.category_rerouted', false)
            ->assertJsonPath('props.concerns.0.category_realignment_reason', null);
        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concern.category_rerouted', false)
            ->assertJsonPath('props.concern.category_realignment_reason', null);
    }

    public function test_my_records_lists_only_the_residents_concerns_and_marks_pending_questions(): void
    {
        $this->entry();
        $otherConcern = $this->concern->replicate();
        $otherConcern->reporter_id = $this->actor('resident')->id;
        $otherConcern->title = 'Another resident concern';
        $otherConcern->save();

        $this->actingAs($this->resident)->get('/blotters', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(1, 'props.concerns')
            ->assertJsonPath('props.concerns.0.id', $this->concern->id)
            ->assertJsonPath('props.concerns.0.has_pending_clarification', true)
            ->assertJsonCount(0, 'props.blotters');

        $this->concern->update(['status' => 'resolved']);
        $this->actingAs($this->resident)->get('/blotters', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.concerns.0.has_pending_clarification', false);
    }

    public function test_resident_records_badge_counts_only_unread_updates_for_owned_concerns_and_blotters(): void
    {
        $otherResident = $this->actor('resident');
        $otherConcern = $this->concern->replicate();
        $otherConcern->reporter_id = $otherResident->id;
        $otherConcern->save();
        $blotterId = (string) Str::uuid();
        DB::table('blotters')->insert([
            'id' => $blotterId,
            'complainant_id' => $this->resident->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            ['concern_active', ['concern_id' => $this->concern->id], false],
            ['concern_clarification_requested', ['concern_id' => $this->concern->id], false],
            ['report_possible_spam_warning', ['concern_id' => $this->concern->id], false],
            ['resident_report_appeal_resolved', ['concern_id' => $this->concern->id], false],
            ['blotter_filed', ['blotter_id' => $blotterId], false],
            ['concern_resolved', ['concern_id' => $otherConcern->id], false],
            ['announcement_published', ['concern_id' => $this->concern->id], false],
            ['concern_merged', ['concern_id' => $this->concern->id], true],
        ] as [$eventType, $payload, $isRead]) {
            Notification::create([
                'user_id' => $this->resident->id,
                'channel' => 'in_app',
                'event_type' => $eventType,
                'body' => 'Update',
                'payload' => $payload,
                'is_read' => $isRead,
            ]);
        }

        $request = Request::create('/feed');
        $request->setUserResolver(fn () => $this->resident);
        $shared = (new HandleInertiaRequests)->share($request);

        $this->assertSame(5, $shared['records_unread_count']);
    }

    public function test_low_confidence_admin_recommendation_is_review_instead_of_dismissal(): void
    {
        ConcernAiAnalysis::create(['concern_id' => $this->concern->id, 'severity_confidence' => 0.02, 'is_current' => true]);
        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.report_quality', 'needs_clarification')
            ->assertJsonPath('props.report.ai_recommended_action', 'review')
            ->assertJsonPath('props.report.lat', 14.5173)
            ->assertJsonPath('props.report.lng', 120.9934)
            ->assertJsonPath('props.report.can_request_clarification', true);
    }

    public function test_admin_can_review_a_non_emergency_ai_out_of_scope_suggestion(): void
    {
        $this->concern->update(['scope_status' => 'out_of_scope']);
        ConcernAiAnalysis::create(['concern_id' => $this->concern->id, 'is_current' => true, 'severity_confidence' => 0.9]);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.report.ai_recommended_action', 'review');

        $this->actingAs($this->admin)
            ->post("/admin/reports/{$this->concern->id}/review-scope", ['confirmed_non_emergency' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('in_scope', $this->concern->fresh()->scope_status);
        $this->assertSame('under_review', $this->concern->fresh()->status->value);
    }

    public function test_admin_receives_evidence_severity_factors_and_playbook_source(): void
    {
        ConcernAiAnalysis::create([
            'concern_id' => $this->concern->id, 'is_current' => true, 'severity_confidence' => 0.9,
            'raw_model_output' => [
                'analysis_source' => 'gemini', 'severity_reason' => 'The reported flooding needs staff verification.',
                'severity_factors' => ['community_severity' => 'high', 'reporter_count' => 4],
                'evidence_summary' => ['Reported: flooding near the school.'],
                'uncertainties' => ['Water depth is unknown.'],
                'response_plan' => ['source' => 'playbook', 'playbook_title' => 'Drainage inspection procedure'],
            ],
        ]);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.triage_explanation.analysis_source', 'gemini')
            ->assertJsonPath('props.report.triage_explanation.reporter_count', 4)
            ->assertJsonPath('props.report.triage_explanation.community_severity', 'high')
            ->assertJsonPath('props.report.triage_explanation.current_severity', 'high')
            ->assertJsonPath('props.report.triage_explanation.evidence_summary.0', 'Reported: flooding near the school.')
            ->assertJsonPath('props.report.triage_explanation.uncertainties.0', 'Water depth is unknown.')
            ->assertJsonPath('props.report.triage_explanation.response_plan.playbook_title', 'Drainage inspection procedure');
    }

    public function test_submitted_concern_is_pending_and_does_not_show_synthetic_ai_results(): void
    {
        $this->concern->update(['status' => 'submitted']);

        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.queue_status', 'ai_pending')
            ->assertJsonPath('props.reports.0.ai_category', 'Awaiting AI assessment')
            ->assertJsonPath('props.reports.0.ai_severity', null);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.report.ai_analysis_pending', true)
            ->assertJsonPath('props.report.ai_analysis_missing', false)
            ->assertJsonPath('props.report.severity', null)
            ->assertJsonPath('props.report.report_quality', null)
            ->assertJsonPath('props.report.ai_recommended_action', null);
    }

    public function test_ai_processed_concern_without_analysis_is_marked_missing_not_processed(): void
    {
        $this->concern->update(['status' => 'ai_processed']);

        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.queue_status', 'analysis_missing')
            ->assertJsonPath('props.reports.0.ai_severity', null);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.report.ai_analysis_pending', false)
            ->assertJsonPath('props.report.ai_analysis_missing', true)
            ->assertJsonPath('props.report.severity', null)
            ->assertJsonPath('props.report.ai_recommended_action', null);
    }

    public function test_ai_processed_queue_label_requires_a_current_analysis(): void
    {
        $this->concern->update(['status' => 'ai_processed']);
        ConcernAiAnalysis::create([
            'concern_id' => $this->concern->id,
            'is_current' => true,
            'severity_confidence' => 0.9,
        ]);

        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.reports.0.queue_status', 'ai_processed')
            ->assertJsonPath('props.reports.0.ai_severity', 78);
    }

    public function test_queue_and_report_show_waiting_and_answered_clarifications(): void
    {
        $entry = $this->entry();
        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.reports.0.clarification_status', 'awaiting_reply');
        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.ai_recommended_action', null)
            ->assertJsonPath('props.report.severity', null)
            ->assertJsonPath('props.report.can_request_clarification', false);

        $entry->update(['response' => 'The water is near the school gate.', 'answered_at' => now()]);
        $this->actingAs($this->admin)->get('/admin/reports', ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.reports.0.clarification_status', 'answered');
        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.clarifications.0.response', 'The water is near the school gate.')
            ->assertJsonPath('props.report.can_request_clarification', true);
    }

    public function test_unanswered_optional_questions_do_not_replace_the_assessment_or_block_staff_decisions(): void
    {
        ConcernAiAnalysis::create([
            'concern_id' => $this->concern->id, 'is_current' => true, 'severity_confidence' => 0.9,
            'raw_model_output' => ['report_quality' => 'ready_for_review', 'severity_reason' => 'Floodwater is entering homes.'],
        ]);
        $entry = $this->entry();

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.severity', 'high')
            ->assertJsonPath('props.report.triage_explanation.severity_reason', 'Floodwater is entering homes.')
            ->assertJsonPath('props.report.ai_recommended_action', 'escalate')
            ->assertJsonPath('props.report.can_confirm_verdict', true)
            ->assertJsonPath('props.report.can_reanalyse', false);

        $this->assertNull($entry->fresh()->answered_at);
        $this->assertSame(1, $this->concern->aiAnalyses()->count());
    }

    public function test_supplementary_replies_do_not_require_reanalysis_before_a_staff_decision(): void
    {
        $this->entry()->update(['response' => 'Near the school gate.', 'answered_at' => now()]);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.ai_recommended_action', null)
            ->assertJsonPath('props.report.severity', null)
            ->assertJsonPath('props.report.can_confirm_verdict', true)
            ->assertJsonPath('props.report.can_reanalyse', true);
        $this->assertSame(0, ConcernReanalysis::count());
    }

    public function test_optional_clarification_does_not_hide_a_duplicate_recommendation(): void
    {
        $original = $this->concern->replicate();
        $original->title = 'Original flood report';
        $original->save();
        ConcernAiAnalysis::create([
            'concern_id' => $this->concern->id, 'is_current' => true, 'severity_confidence' => 0.5,
            'duplicate_candidate_id' => $original->id, 'raw_model_output' => ['report_quality' => 'needs_clarification'],
        ]);
        $this->entry();

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.ai_recommended_action', 'merge')
            ->assertJsonPath('props.report.ai_duplicate_id', $original->id)
            ->assertJsonPath('props.report.severity', 'high')
            ->assertJsonPath('props.report.can_confirm_verdict', true);
    }

    public function test_possible_spam_assessment_recommends_staff_review_for_false_spam_finding(): void
    {
        $this->concern->update(['scope_status' => 'needs_review']);
        ConcernAiAnalysis::create([
            'concern_id' => $this->concern->id, 'severity_confidence' => 0.9, 'is_current' => true,
            'raw_model_output' => ['report_quality' => 'possible_spam'],
        ]);
        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.report.ai_recommended_action', 'spam')
            ->assertJsonPath('props.report.ai_action_reason', 'The report was flagged as possible spam. Review the evidence and confirm a false/spam finding only if intentional deception is supported.');
    }

    public function test_reanalysis_requires_new_replies_and_prevents_duplicate_queue_requests(): void
    {
        Bus::fake([ProcessConcernWithAi::class]);
        $url = "/admin/reports/{$this->concern->id}/reanalyse";
        $this->actingAs($this->admin)->post($url)->assertSessionHasErrors('reanalysis');
        $entry = $this->entry();
        $entry->update(['response' => 'Water is entering two houses.', 'answered_at' => now()]);
        $this->actingAs($this->admin)->post($url)->assertSessionHasNoErrors();
        $run = ConcernReanalysis::firstOrFail();
        $this->assertSame([$entry->id], $run->clarification_ids);
        Bus::assertDispatched(ProcessConcernWithAi::class, fn ($job) => $job->reanalysisId === $run->id);
        $this->actingAs($this->admin)->post($url)->assertSessionHasErrors('reanalysis');
        $this->assertSame(1, ConcernReanalysis::count());
        $run->update(['status' => 'completed']);
        $this->actingAs($this->admin)->post($url)->assertSessionHasErrors('reanalysis');
    }

    public function test_reanalysis_is_restricted_to_writable_admins_in_the_same_barangay(): void
    {
        Bus::fake([ProcessConcernWithAi::class]);
        $url = "/admin/reports/{$this->concern->id}/reanalyse";
        $entry = $this->entry();
        $entry->update(['response' => 'Additional details.', 'answered_at' => now()]);
        $this->actingAs($this->resident)->post($url)->assertForbidden();
        $this->actingAs($this->actor('admin', (string) Str::uuid()))->post($url)->assertNotFound();
        $readonly = $this->actor('admin');
        $readonly->forceFill(['is_view_only' => true])->save();
        $this->actingAs($readonly)->post($url)->assertForbidden();
        Bus::assertNotDispatched(ProcessConcernWithAi::class);
    }

    public function test_staff_review_reports_still_include_active_personnel_for_dispatch(): void
    {
        DB::table('concern_categories')->insert(['id' => 9, 'name' => 'Noise & Public Disturbance', 'code' => 'NOISE']);
        $this->concern->update(['category_id' => 9, 'title' => 'Noise complaint', 'description' => 'Loud videoke near the court.', 'is_blotter_candidate' => true, 'visibility' => 'private']);
        ConcernAiAnalysis::create(['concern_id' => $this->concern->id, 'is_current' => true,
            'raw_model_output' => ['report_quality' => 'needs_clarification'], 'severity_confidence' => 0.02]);
        $tanod = $this->actor('personnel');
        $personnelId = (string) Str::uuid();
        DB::table('personnel')->insert(['id' => $personnelId, 'user_id' => $tanod->id, 'role' => 'tanod',
            'department' => 'Peace & Order', 'shift' => PersonnelShift::current()->next()->value, 'is_active' => true]);

        $this->actingAs($this->admin)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.ai_recommended_action', 'review')
            ->assertJsonPath('props.report.can_confirm_verdict', true)
            ->assertJsonPath('props.report.department', 'Peace & Order')
            ->assertJsonCount(1, 'props.personnel')
            ->assertJsonPath('props.personnel.0.id', $personnelId);
    }

    public function test_view_only_accounts_are_identified_before_verdict_confirmation(): void
    {
        $readonly = $this->actor('admin');
        $readonly->forceFill(['is_view_only' => true])->save();
        $this->actingAs($readonly)->get("/admin/reports/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('props.report.can_confirm_verdict', false);
    }

    public function test_resident_concern_detail_reports_private_visibility(): void
    {
        $this->concern->update(['visibility' => 'private']);

        $this->actingAs($this->resident)->get("/concerns/{$this->concern->id}", ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.concern.visibility', 'private');
    }

    public function test_merge_rejects_resolved_and_already_merged_parent_concerns(): void
    {
        $resolvedMaster = $this->concern->replicate();
        $resolvedMaster->id = (string) Str::uuid();
        $resolvedMaster->status = 'resolved';
        $resolvedMaster->save();

        $mergedMaster = $this->concern->replicate();
        $mergedMaster->id = (string) Str::uuid();
        $mergedMaster->status = 'resolved';
        $mergedMaster->duplicate_of_id = $resolvedMaster->id;
        $mergedMaster->save();

        foreach ([$resolvedMaster, $mergedMaster] as $master) {
            $this->actingAs($this->admin)
                ->post("/admin/reports/{$this->concern->id}/merge", ['master_concern_id' => $master->id])
                ->assertSessionHasErrors('master_concern_id');
        }

        $this->assertNull($this->concern->fresh()->duplicate_of_id);
        $this->assertSame('under_review', $this->concern->fresh()->status->value);
    }

    public function test_merge_records_the_childs_previous_status_for_an_active_master(): void
    {
        $master = $this->concern->replicate();
        $master->id = (string) Str::uuid();
        $master->status = 'active';
        $master->save();

        $this->actingAs($this->admin)
            ->post("/admin/reports/{$this->concern->id}/merge", ['master_concern_id' => $master->id])
            ->assertRedirect('/admin/reports');

        $this->assertDatabaseHas('concerns', [
            'id' => $this->concern->id,
            'status' => 'resolved',
            'duplicate_of_id' => $master->id,
        ]);
        $this->assertDatabaseHas('concern_status_history', [
            'concern_id' => $this->concern->id,
            'from_status' => 'under_review',
            'to_status' => 'resolved',
        ]);
    }

    private function actor(string $role, ?string $barangayId = null): User
    {
        return User::forceCreate([
            'barangay_id' => $barangayId ?? $this->barangayId,
            'account_id' => (string) Str::uuid(), 'role' => $role,
            'first_name' => 'Test', 'last_name' => ucfirst($role), 'is_active' => true,
        ]);
    }

    private function entry(): ConcernClarification
    {
        return $this->concern->clarifications()->create(['requested_by' => $this->admin->id, 'questions' => ['Which landmark is affected?']]);
    }

    private function requestUrl(): string
    {
        return "/admin/reports/{$this->concern->id}/clarifications";
    }

    private function replyUrl(ConcernClarification $entry): string
    {
        return "/concerns/{$this->concern->id}/clarifications/{$entry->id}/reply";
    }
}
