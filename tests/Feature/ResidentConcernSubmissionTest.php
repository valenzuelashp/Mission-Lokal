<?php

namespace Tests\Feature;

use App\Enums\ConcernCategoryCode;
use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureResidentIsVerified;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\Ai\ProcessConcernWithAi;
use App\Models\Concern;
use App\Models\ConcernWithdrawalRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ConcernSchema;
use Tests\TestCase;

class ResidentConcernSubmissionTest extends TestCase
{
    private User $resident;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class, EnsureResidentIsVerified::class]);
        DB::connection()->getPdo()->sqliteCreateFunction('ST_GeomFromText', fn (string $point) => $point, -1);
        DB::connection()->getPdo()->sqliteCreateFunction('ST_X', fn (string $point) => sscanf($point, 'POINT(%f %f)')[0]);
        DB::connection()->getPdo()->sqliteCreateFunction('ST_Y', fn (string $point) => sscanf($point, 'POINT(%f %f)')[1]);
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('role');
            $table->date('birthday');
            $table->timestamps();
        });
        (require database_path('migrations/2026_07_21_170342_create_notifications_table.php'))->up();
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->uuid('barangay_id')->nullable();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        foreach (ConcernCategoryCode::cases() as $definition) {
            DB::table('concern_categories')->insert(['code' => $definition->value, 'name' => $definition->label()]);
        }
        Schema::create('concern_subcategories', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->unsignedSmallInteger('category_id');
            $table->string('code');
            $table->boolean('force_private')->default(false);
        });
        Schema::create('concerns', function (Blueprint $table) {
            ConcernSchema::classification($table, true);
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('reporter_id')->nullable();
            $table->string('title');
            $table->text('description');
            $table->unsignedSmallInteger('category_id');
            $table->unsignedSmallInteger('subcategory_id')->nullable();
            $table->string('visibility');
            $table->string('status');
            $table->text('location');
            $table->text('address_text')->nullable();
            $table->timestamp('incident_occurred_at')->nullable();
            $table->boolean('is_blotter_candidate')->default(false);
            $table->boolean('severity_confirmed')->default(false);
            $table->timestamp('ai_processed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->boolean('is_current')->default(true);
            $table->unsignedSmallInteger('suggested_subcategory_id')->nullable();
            $table->json('raw_model_output')->nullable();
            $table->timestamps();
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
            $table->id();
            $table->uuid('barangay_id')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->string('entity_id');
            $table->text('metadata')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
        });
        $this->resident = User::create(['barangay_id' => (string) Str::uuid(), 'role' => 'resident', 'birthday' => '1990-01-01']);
        $this->actingAs($this->resident);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['title' => 'Street needs repair', 'description' => 'The sidewalk has broken paving stones.', 'category_id' => 'infra', 'lat' => 14.5173, 'lng' => 120.9933, 'visibility' => 'public'], $overrides);
    }

    public function test_all_nine_categories_are_accepted_and_unknown_or_legacy_values_are_rejected(): void
    {
        foreach (ConcernCategoryCode::options() as $option) {
            $this->post('/concerns', $this->payload(['category_id' => $option['value']]))->assertSessionHasNoErrors()->assertRedirect('/feed');
        }

        $this->assertSame(9, Concern::count());
        $this
            ->post('/concerns', $this->payload(['category_id' => 'fire']))
            ->assertSessionHasErrors('category_id');
        $this->post('/concerns', $this->payload(['category_id' => 'invented']))->assertSessionHasErrors('category_id');
    }

    public function test_null_island_coordinates_are_rejected(): void
    {
        $this->post('/concerns', $this->payload(['lat' => 0, 'lng' => 0]))
            ->assertSessionHasErrors(['lat', 'lng']);

        $this->assertDatabaseCount('concerns', 0);
    }

    public function test_selecting_vawc_forces_private_despite_a_forged_public_visibility(): void
    {
        $this->post('/concerns', $this->payload(['category_id' => 'vawc']))->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();
        $this->assertSame('private', $concern->visibility);
        $this->assertTrue($concern->is_vawc);
        $this->patch('/concerns/'.$concern->id.'/visibility', ['visibility' => 'public'])->assertNotFound();
        $this->assertSame('private', $concern->fresh()->visibility);
    }

    public function test_sensitive_text_forces_privacy_even_when_a_non_sensitive_category_is_selected(): void
    {
        $this->post('/concerns', $this->payload([
            'category_id' => 'drainage',
            'title' => 'Request for help',
            'description' => 'My partner abuses me at home and I need help.',
        ]))->assertSessionHasNoErrors();

        $concern = Concern::firstOrFail();
        $this->assertSame('private', $concern->visibility);
        $this->assertTrue($concern->is_vawc);
        $this->assertTrue($concern->is_blotter_candidate);

        $concern->update(['visibility' => 'public']);
        $this->assertSame('private', $concern->fresh()->visibility);
    }

    public function test_other_sensitive_text_is_private_under_a_public_category(): void
    {
        foreach ([
            'A neighbor keeps stalking me after I reported the blocked drain.',
            'I was threatened and blackmailed by someone nearby.',
            'I am struggling with self-harm and need private help.',
            'My home address is 12 Example Street and my passport number is ABC123.',
            'I was diagnosed with a medical condition and do not want it public.',
        ] as $description) {
            $this->post('/concerns', $this->payload([
                'category_id' => 'drainage',
                'title' => 'Request for confidential help',
                'description' => $description,
            ]))->assertSessionHasNoErrors();

            $concern = Concern::where('description', $description)->firstOrFail();
            $this->assertSame('private', $concern->visibility, $description);
        }
    }

    public function test_a_force_private_subcategory_cannot_be_made_public_later(): void
    {
        $categoryId = DB::table('concern_categories')->where('code', 'NOISE')->value('id');
        DB::table('concern_subcategories')->insert([
            'id' => 1,
            'category_id' => $categoryId,
            'code' => 'NOISE',
            'force_private' => true,
        ]);

        $this->post('/concerns', $this->payload([
            'category_id' => 'noise',
            'title' => 'Routine noise complaint',
            'description' => 'A nearby videoke is too loud at night.',
        ]))->assertSessionHasNoErrors();

        $concern = Concern::firstOrFail();
        $this->assertSame('private', $concern->visibility);

        $concern->update(['visibility' => 'public']);
        $this->assertSame('private', $concern->fresh()->visibility);
    }

    public function test_resident_cannot_choose_visibility_and_sensitive_contact_details_are_private(): void
    {
        $admin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);

        $this->post('/concerns', $this->payload(['visibility' => 'private']))->assertSessionHasNoErrors();
        $publicConcern = Concern::firstOrFail();
        $this->assertSame('public', $publicConcern->visibility);

        $this->post('/concerns', $this->payload([
            'description' => 'Please call me at 09171234567 about the broken street light.',
            'visibility' => 'public',
        ]))->assertSessionHasNoErrors();
        $sensitiveConcern = Concern::where('description', 'Please call me at 09171234567 about the broken street light.')->firstOrFail();
        $this->assertSame('private', $sensitiveConcern->visibility);

        $notification = Notification::where('user_id', $admin->id)->firstOrFail();
        $this->assertSame('concern_submitted', $notification->event_type);
        $this->assertSame($publicConcern->id, $notification->payload['concern_id']);
        $this->assertStringNotContainsString('broken street light', $notification->body);
    }

    public function test_barangay_announcement_notifications_only_reach_local_residents(): void
    {
        $localResident = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'resident',
            'birthday' => '1992-01-01',
        ]);
        $localAdmin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);
        $localPersonnel = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'personnel',
            'birthday' => '1985-01-01',
        ]);
        $outsideResident = User::create([
            'barangay_id' => (string) Str::uuid(),
            'role' => 'resident',
            'birthday' => '1993-01-01',
        ]);

        Notification::notifyBarangayResidents(
            $this->resident->barangay_id,
            'announcement_published',
            'New barangay announcement',
            'A new announcement is available.',
            ['announcement_id' => (string) Str::uuid()],
        );

        $this->assertSame(
            1,
            Notification::where('user_id', $this->resident->id)
                ->where('event_type', 'announcement_published')
                ->count(),
        );
        $this->assertDatabaseHas('notifications', [
            'user_id' => $localResident->id,
            'event_type' => 'announcement_published',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $localAdmin->id,
            'event_type' => 'announcement_published',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $localPersonnel->id,
            'event_type' => 'announcement_published',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $outsideResident->id,
            'event_type' => 'announcement_published',
        ]);
    }

    public function test_resident_inbox_keeps_notifications_unread_until_explicitly_cleared(): void
    {
        $notification = Notification::create([
            'user_id' => $this->resident->id,
            'channel' => 'in_app',
            'event_type' => 'announcement_published',
            'title' => 'Community notice',
            'body' => 'A new announcement is available.',
            'payload' => [],
            'is_read' => false,
        ]);

        $this->getJson('/notifications?panel=1')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.id', $notification->id)
            ->assertJsonPath('notifications.0.read', false);
        $this->assertFalse($notification->fresh()->is_read);

        $this->post('/notifications/read-all')->assertRedirect();
        $this->assertTrue($notification->fresh()->is_read);
    }

    public function test_admin_inbox_marks_only_the_current_admins_notifications_read(): void
    {
        $admin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);
        $adminNotification = Notification::create([
            'user_id' => $admin->id,
            'channel' => 'in_app',
            'event_type' => 'resident_registration',
            'title' => 'Resident registration',
            'body' => 'A resident registration needs review.',
            'payload' => [],
            'is_read' => false,
        ]);
        $residentNotification = Notification::create([
            'user_id' => $this->resident->id,
            'channel' => 'in_app',
            'event_type' => 'announcement_published',
            'title' => 'Community notice',
            'body' => 'A new announcement is available.',
            'payload' => [],
            'is_read' => false,
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/notifications?panel=1')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.id', $adminNotification->id)
            ->assertJsonPath('notifications.0.read', false);

        $this->post('/admin/notifications/read-all')->assertRedirect();
        $this->assertTrue($adminNotification->fresh()->is_read);
        $this->assertFalse($residentNotification->fresh()->is_read);
    }

    public function test_active_emergency_is_saved_and_queued_for_staff_review(): void
    {
        $this->post('/concerns', $this->payload(['title' => 'A house is on fire now']))->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();
        $this->assertSame('submitted', $concern->status->value ?? $concern->status);
        $this->assertNull($concern->currentAiAnalysis);
        Queue::assertPushed(ProcessConcernWithAi::class);
    }

    public function test_resident_can_edit_a_concern_to_report_an_active_emergency_for_staff_review(): void
    {
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();

        $this->put('/concerns/'.$concern->id, $this->payload(['title' => 'A house is on fire now']))
            ->assertSessionHasNoErrors();

        $this->assertSame('submitted', $concern->fresh()->status->value ?? $concern->fresh()->status);
        Queue::assertPushed(ProcessConcernWithAi::class, 2);
    }

    public function test_owner_can_edit_a_pending_concern_and_triggers_fresh_analysis(): void
    {
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();
        $this->get('/concerns/'.$concern->id.'/edit', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.initialConcern.title', 'Street needs repair');
        $this->put('/concerns/'.$concern->id, $this->payload(['category_id' => 'waste', 'description' => 'Uncollected garbage has accumulated beside the street.']))->assertSessionHasNoErrors()->assertRedirect('/concerns/'.$concern->id);
        $this->assertSame(2, $concern->fresh()->content_revision);
        $this->assertSame('pending', $concern->fresh()->scope_status);
        Queue::assertPushed(ProcessConcernWithAi::class, 2);
    }

    public function test_editing_cannot_publish_a_previously_confidential_case(): void
    {
        $this->post('/concerns', $this->payload(['category_id' => 'vawc']));
        $concern = Concern::firstOrFail();
        $this->put('/concerns/'.$concern->id, $this->payload())->assertSessionHasNoErrors();
        $this->assertSame('private', $concern->fresh()->visibility);
        $this->assertTrue($concern->fresh()->is_vawc);
    }

    public function test_other_residents_cannot_edit_the_report_and_deployed_reports_cannot_be_edited(): void
    {
        $this->post('/concerns', $this->payload());
        $concern = Concern::firstOrFail();
        $other = User::create(['barangay_id' => $this->resident->barangay_id, 'role' => 'resident', 'birthday' => '1990-01-01']);
        $this->actingAs($other)->put('/concerns/'.$concern->id, $this->payload())->assertNotFound();
        $concern->update(['status' => 'active']);
        $this->actingAs($this->resident)->put('/concerns/'.$concern->id, $this->payload())->assertForbidden();
    }

    public function test_resident_can_archive_an_unhandled_concern_without_deleting_its_record(): void
    {
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();

        $this->post('/concerns/'.$concern->id.'/withdrawal', ['reason' => 'The issue was fixed by the property owner.'])
            ->assertRedirect('/concerns/archived');

        $this->assertDatabaseHas('concerns', [
            'id' => $concern->id,
            'status' => 'submitted',
        ]);
        $this->assertNotNull($concern->fresh()->archived_at);
        $this->assertSame(0, Concern::query()->publiclyDiscoverable()->count());
        $this->get('/concerns/archived')->assertOk();
    }

    public function test_resident_withdrawal_after_staff_handling_begins_requires_an_admin_decision(): void
    {
        $admin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();
        $concern->update(['status' => 'active']);

        $this->post('/concerns/'.$concern->id.'/withdrawal', ['reason' => 'I no longer want to proceed.'])
            ->assertRedirect();

        $this->assertNull($concern->fresh()->archived_at);
        $this->assertSame('active', $concern->fresh()->status->value);
        $this->assertDatabaseHas('concern_withdrawal_requests', [
            'concern_id' => $concern->id,
            'status' => 'pending',
        ]);
        $this->put('/concerns/'.$concern->id, $this->payload())->assertForbidden();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'event_type' => 'concern_withdrawal_requested',
        ]);

        $this->post('/concerns/'.$concern->id.'/withdrawal', ['reason' => 'This issue was already fixed elsewhere.'])->assertRedirect();
        $this->assertSame(1, ConcernWithdrawalRequest::where('concern_id', $concern->id)->count());
    }

    public function test_withdrawal_requires_a_meaningful_reason(): void
    {
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();

        $this->post('/concerns/'.$concern->id.'/withdrawal')
            ->assertSessionHasErrors('reason');
        $this->post('/concerns/'.$concern->id.'/withdrawal', ['reason' => '       '])
            ->assertSessionHasErrors('reason');
        $this->assertNull($concern->fresh()->archived_at);
        $this->assertSame(0, ConcernWithdrawalRequest::where('concern_id', $concern->id)->count());
    }

    public function test_admin_can_decline_or_approve_a_post_handling_withdrawal_request(): void
    {
        $admin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);

        $concerns = [];
        foreach (['Decline this request', 'Approve this request'] as $title) {
            $this->post('/concerns', $this->payload(['title' => $title]))->assertSessionHasNoErrors();
            $concern = Concern::where('title', $title)->firstOrFail();
            $concern->update(['status' => 'active']);
            $withdrawal = ConcernWithdrawalRequest::create([
                'concern_id' => $concern->id,
                'reporter_id' => $this->resident->id,
                'reason' => 'I no longer want to proceed.',
                'status' => 'pending',
            ]);
            $concerns[] = [$concern, $withdrawal];
        }

        [$declinedConcern, $declinedRequest] = $concerns[0];
        $this->actingAs($admin)
            ->post("/admin/reports/{$declinedConcern->id}/withdrawal/{$declinedRequest->id}/resolve", [
                'action' => 'deny',
                'decision_note' => 'Staff confirmed that the concern still needs action.',
            ])
            ->assertRedirect();
        $this->assertSame('active', $declinedConcern->fresh()->status->value);
        $this->assertNull($declinedConcern->fresh()->archived_at);
        $this->assertSame('denied', $declinedRequest->fresh()->status);

        [$approvedConcern, $approvedRequest] = $concerns[1];
        $this->post("/admin/reports/{$approvedConcern->id}/withdrawal/{$approvedRequest->id}/resolve", [
            'action' => 'approve',
            'decision_note' => 'Staff approved the resident withdrawal request.',
        ])->assertRedirect();
        $this->assertSame('closed', $approvedConcern->fresh()->status->value);
        $this->assertNotNull($approvedConcern->fresh()->archived_at);
        $this->assertSame('approved', $approvedRequest->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'entity_id' => $approvedConcern->id,
            'action' => 'APPROVE_CONCERN_WITHDRAWAL',
        ]);
    }

    public function test_admin_can_archive_rejected_reports_but_not_active_concerns(): void
    {
        $admin = User::create([
            'barangay_id' => $this->resident->barangay_id,
            'role' => 'admin',
            'birthday' => '1980-01-01',
        ]);
        $this->post('/concerns', $this->payload())->assertSessionHasNoErrors();
        $concern = Concern::firstOrFail();

        $this->actingAs($admin)
            ->post('/admin/reports/'.$concern->id.'/archive')
            ->assertRedirect();
        $this->assertNull($concern->fresh()->archived_at);

        $concern->update(['status' => 'rejected']);
        $this->post('/admin/reports/'.$concern->id.'/archive', [
            'archive_reason' => 'Staff completed review of this rejected concern.',
        ])->assertRedirect();

        $this->assertNotNull($concern->fresh()->archived_at);
        $this->assertSame('Staff completed review of this rejected concern.', $concern->fresh()->archive_reason);
        $this->assertDatabaseHas('audit_logs', [
            'entity_id' => $concern->id,
            'action' => 'ARCHIVE_CONCERN',
        ]);
    }
}
