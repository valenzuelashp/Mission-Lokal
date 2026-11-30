<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ResidentProfile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminReportXpPenaltyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('concern_status_history');
        Schema::dropIfExists('civic_xp_events');
        Schema::dropIfExists('resident_report_warnings');
        Schema::dropIfExists('resident_report_appeals');
        Schema::dropIfExists('users');
        Schema::dropIfExists('concern_ai_analysis');
        Schema::dropIfExists('missions');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('resident_profiles');
        Schema::dropIfExists('concerns');

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role');
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('reporter_id');
            $table->string('status')->default('submitted');
            $table->string('severity')->nullable();
            $table->text('closed_summary')->nullable();
            $table->uuid('staff_reviewed_by')->nullable();
            $table->timestamp('staff_reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
        });
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->boolean('is_current')->default(true);
            $table->json('raw_model_output')->nullable();
            $table->float('severity_confidence')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('channel');
            $table->string('event_type');
            $table->string('title');
            $table->text('body');
            $table->json('payload')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('resident_report_warnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('concern_id');
            $table->uuid('analysis_id');
            $table->char('warning_month', 7);
            $table->timestamp('created_at');
            $table->unique(['user_id', 'concern_id', 'warning_month']);
        });
        Schema::create('resident_report_appeals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('concern_id');
            $table->text('reason');
            $table->string('status');
            $table->uuid('resolved_by')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id');
            $table->unsignedInteger('civic_xp')->default(50);
            $table->timestamps();
        });
        Schema::create('civic_xp_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('barangay_id');
            $table->string('action');
            $table->integer('points');
            $table->string('reference_type');
            $table->char('reference_id', 36);
            $table->timestamp('created_at');
            $table->unique(['user_id', 'action', 'reference_type', 'reference_id']);
        });
        Schema::create('concern_status_history', function (Blueprint $table) {
            $table->id();
            $table->uuid('concern_id');
            $table->string('from_status');
            $table->string('to_status');
            $table->uuid('actor_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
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
    }

    public function test_rejecting_a_concern_does_not_deduct_civic_xp_but_marking_spam_deducts_five(): void
    {
        $barangayId = (string) Str::uuid();
        $adminId = (string) Str::uuid();
        $reporterId = (string) Str::uuid();
        $rejectedConcernId = (string) Str::uuid();
        $spamConcernId = (string) Str::uuid();

        $admin = new User;
        $admin->setRawAttributes([
            'id' => $adminId,
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        DB::table('resident_profiles')->insert([
            'user_id' => $reporterId,
            'civic_xp' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([$rejectedConcernId, $spamConcernId] as $concernId) {
            DB::table('concerns')->insert([
                'id' => $concernId,
                'barangay_id' => $barangayId,
                'reporter_id' => $reporterId,
                'status' => 'submitted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->put(route('admin.reports.update', $rejectedConcernId), [
            'status' => 'rejected',
            'rejection_reason' => 'This concern cannot be resolved by this office.',
        ])->assertRedirect();

        self::assertSame(50, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(0, DB::table('civic_xp_events')->count());
        self::assertDatabaseHas('notifications', [
            'user_id' => $reporterId,
            'event_type' => 'concern_rejected',
        ]);

        $this->put(route('admin.reports.update', $spamConcernId), [
            'status' => 'spam',
            'false_report_reason' => 'misleading_evidence',
            'confirm_false_report' => 'yes',
            'rejection_reason' => 'The submitted image is reused from an unrelated older report.',
        ])->assertRedirect();

        self::assertSame(45, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(-5, (int) DB::table('civic_xp_events')->value('points'));
        self::assertSame(1, DB::table('notifications')->where('event_type', 'concern_rejected')->count());
    }

    public function test_visible_status_updates_notify_the_reporter(): void
    {
        $barangayId = (string) Str::uuid();
        $reporterId = (string) Str::uuid();
        $admin = new User;
        $admin->setRawAttributes([
            'id' => (string) Str::uuid(),
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        foreach (['active', 'resolved', 'closed'] as $status) {
            $concernId = (string) Str::uuid();
            DB::table('concerns')->insert([
                'id' => $concernId,
                'barangay_id' => $barangayId,
                'reporter_id' => $reporterId,
                'status' => 'under_review',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($status === 'active') {
                DB::table('missions')->insert([
                    'id' => (string) Str::uuid(),
                    'concern_id' => $concernId,
                ]);
            }

            $this->put(route('admin.reports.update', $concernId), [
                'status' => $status,
            ])->assertRedirect();

            self::assertDatabaseHas('notifications', [
                'user_id' => $reporterId,
                'event_type' => 'concern_'.$status,
            ]);
        }
    }

    public function test_dismissing_a_report_does_not_deduct_but_explicit_false_spam_classification_does(): void
    {
        $barangayId = (string) Str::uuid();
        $adminId = (string) Str::uuid();
        $reporterId = (string) Str::uuid();
        $dismissedConcernId = (string) Str::uuid();
        $abusiveConcernId = (string) Str::uuid();

        $admin = new User;
        $admin->setRawAttributes([
            'id' => $adminId,
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        DB::table('resident_profiles')->insert([
            'user_id' => $reporterId,
            'civic_xp' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([$dismissedConcernId, $abusiveConcernId] as $concernId) {
            DB::table('concerns')->insert([
                'id' => $concernId,
                'barangay_id' => $barangayId,
                'reporter_id' => $reporterId,
                'status' => 'submitted',
                'severity' => 'critical',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->post(route('admin.reports.confirm-ai-verdict', $dismissedConcernId), [
            'confirmed_action' => 'dismiss',
            'personnel_ids' => [],
            'rejection_reason' => 'This concern is outside the office jurisdiction.',
        ])->assertRedirect(route('admin.reports.index'));

        self::assertSame(50, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(0, DB::table('civic_xp_events')->count());

        $this->post(route('admin.reports.confirm-ai-verdict', $abusiveConcernId), [
            'confirmed_action' => 'spam',
            'personnel_ids' => [],
            'false_report_reason' => 'misleading_evidence',
            'confirm_false_report' => 'yes',
            'rejection_reason' => 'The attached image is copied from an unrelated report and incident.',
        ])->assertRedirect(route('admin.reports.index'));

        self::assertSame(45, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(-5, (int) DB::table('civic_xp_events')->where('reference_id', $abusiveConcernId)->value('points'));
        self::assertDatabaseHas('concerns', ['id' => $abusiveConcernId, 'status' => 'spam']);
    }

    public function test_dismissing_an_ai_possible_spam_report_does_not_deduct_xp(): void
    {
        $barangayId = (string) Str::uuid();
        $adminId = (string) Str::uuid();
        $reporterId = (string) Str::uuid();
        $concernId = (string) Str::uuid();

        $admin = new User;
        $admin->setRawAttributes([
            'id' => $adminId,
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        DB::table('resident_profiles')->insert([
            'user_id' => $reporterId,
            'civic_xp' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId,
            'barangay_id' => $barangayId,
            'reporter_id' => $reporterId,
            'status' => 'under_review',
            'severity' => 'critical',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('concern_ai_analysis')->insert([
            'id' => (string) Str::uuid(),
            'concern_id' => $concernId,
            'is_current' => true,
            'raw_model_output' => json_encode([
                'report_quality' => 'possible_spam',
                'dismissal_reason' => 'The image appears fabricated.',
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('admin.reports.confirm-ai-verdict', $concernId), [
            'confirmed_action' => 'dismiss',
            'personnel_ids' => [],
            'rejection_reason' => 'The issue is outside this office jurisdiction.',
        ])->assertRedirect(route('admin.reports.index'));

        self::assertSame(50, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(0, DB::table('civic_xp_events')->count());
        self::assertDatabaseHas('concerns', ['id' => $concernId, 'status' => 'rejected']);
        self::assertDatabaseHas('audit_logs', [
            'entity_id' => $concernId,
            'action' => 'CONFIRM_AI_DISMISS',
        ]);
        self::assertSame(0, DB::table('resident_report_warnings')->count());
        self::assertSame(0, DB::table('notifications')->where('event_type', 'report_possible_spam_warning')->count());
    }

    public function test_admin_confirming_ai_possible_spam_as_false_spam_sends_the_warning(): void
    {
        $barangayId = (string) Str::uuid();
        $admin = new User;
        $admin->setRawAttributes([
            'id' => (string) Str::uuid(),
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        $reporterId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $reporterId, 'role' => 'resident']);
        DB::table('resident_profiles')->insert([
            'user_id' => $reporterId,
            'civic_xp' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId,
            'barangay_id' => $barangayId,
            'reporter_id' => $reporterId,
            'status' => 'under_review',
            'severity' => 'critical',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $analysisId = (string) Str::uuid();
        DB::table('concern_ai_analysis')->insert([
            'id' => $analysisId,
            'concern_id' => $concernId,
            'is_current' => true,
            'raw_model_output' => json_encode(['report_quality' => 'possible_spam']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('admin.reports.confirm-ai-verdict', $concernId), [
            'confirmed_action' => 'spam',
            'personnel_ids' => [],
            'false_report_reason' => 'misleading_evidence',
            'confirm_false_report' => 'yes',
            'rejection_reason' => 'The attached image was copied from an unrelated report.',
        ])->assertRedirect(route('admin.reports.index'));

        self::assertSame(45, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertDatabaseHas('concerns', ['id' => $concernId, 'status' => 'spam']);
        self::assertDatabaseHas('resident_report_warnings', [
            'user_id' => $reporterId,
            'concern_id' => $concernId,
            'analysis_id' => $analysisId,
        ]);
        self::assertDatabaseHas('notifications', [
            'user_id' => $reporterId,
            'event_type' => 'report_possible_spam_warning',
            'title' => 'Confirmed False/Spam Report Warning',
        ]);
        self::assertSame(0, DB::table('notifications')->where('event_type', 'concern_rejected')->count());
    }

    public function test_false_spam_classification_requires_a_reason_and_explicit_confirmation(): void
    {
        $barangayId = (string) Str::uuid();
        $admin = new User;
        $admin->setRawAttributes([
            'id' => (string) Str::uuid(),
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        $reporterId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        DB::table('resident_profiles')->insert([
            'user_id' => $reporterId,
            'civic_xp' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId,
            'barangay_id' => $barangayId,
            'reporter_id' => $reporterId,
            'status' => 'submitted',
            'severity' => 'critical',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('admin.reports.confirm-ai-verdict', $concernId), [
            'confirmed_action' => 'spam',
            'personnel_ids' => [],
            'rejection_reason' => 'The attached image appears to have been altered.',
        ])->assertSessionHasErrors(['false_report_reason', 'confirm_false_report']);

        self::assertSame(50, (int) DB::table('resident_profiles')->where('user_id', $reporterId)->value('civic_xp'));
        self::assertSame(0, DB::table('civic_xp_events')->count());
        self::assertDatabaseHas('concerns', ['id' => $concernId, 'status' => 'submitted']);
    }

    public function test_false_spam_xp_changes_are_ledgered_and_reversible_on_appeal(): void
    {
        $userId = (string) Str::uuid();
        $barangayId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        DB::table('resident_profiles')->insert([
            'user_id' => $userId,
            'civic_xp' => 53,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('civic_xp_events')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'barangay_id' => $barangayId,
            'action' => 'valid_report',
            'points' => 3,
            'reference_type' => 'concern',
            'reference_id' => $concernId,
            'created_at' => now(),
        ]);

        $profile = ResidentProfile::where('user_id', $userId)->firstOrFail();
        self::assertSame(3, $profile->reverseValidReportAwardForConcern($concernId, $barangayId));
        self::assertSame(5, $profile->penalize('report_false_spam', 5, 'concern', $concernId, $barangayId));
        self::assertSame(0, $profile->penalize('report_false_spam', 5, 'concern', $concernId, $barangayId));
        self::assertSame(45, (int) $profile->fresh()->civic_xp);

        self::assertSame(8, $profile->restoreFalseSpamAdjustmentsForConcern($concernId, $barangayId));
        self::assertSame(53, (int) $profile->fresh()->civic_xp);
        self::assertSame(0, $profile->restoreFalseSpamAdjustmentsForConcern($concernId, $barangayId));
    }

    public function test_approving_an_appeal_overturns_spam_and_restores_ledgered_xp(): void
    {
        $barangayId = (string) Str::uuid();
        $adminId = (string) Str::uuid();
        $userId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        $appealId = (string) Str::uuid();
        $admin = new User;
        $admin->setRawAttributes([
            'id' => $adminId,
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $barangayId,
        ], true);
        $this->actingAs($admin);

        DB::table('concerns')->insert([
            'id' => $concernId,
            'barangay_id' => $barangayId,
            'reporter_id' => $userId,
            'status' => 'spam',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('resident_profiles')->insert([
            'user_id' => $userId,
            'civic_xp' => 45,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([
            ['action' => 'valid_report_reversal', 'points' => -3],
            ['action' => 'report_false_spam', 'points' => -5],
        ] as $event) {
            DB::table('civic_xp_events')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'barangay_id' => $barangayId,
                'action' => $event['action'],
                'points' => $event['points'],
                'reference_type' => 'concern',
                'reference_id' => $concernId,
                'created_at' => now(),
            ]);
        }
        DB::table('resident_report_appeals')->insert([
            'id' => $appealId,
            'user_id' => $userId,
            'concern_id' => $concernId,
            'reason' => 'The evidence does not support a false report finding.',
            'status' => 'pending',
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('admin.reports.appeal.resolve', $concernId), [
            'action' => 'approve',
            'resolution_note' => 'The review confirms the concern was genuine and the original decision was incorrect.',
        ])->assertRedirect();

        self::assertDatabaseHas('concerns', ['id' => $concernId, 'status' => 'rejected']);
        self::assertDatabaseHas('resident_report_appeals', ['id' => $appealId, 'status' => 'approved']);
        self::assertSame(53, (int) DB::table('resident_profiles')->where('user_id', $userId)->value('civic_xp'));
        self::assertSame(8, (int) DB::table('civic_xp_events')
            ->where('reference_id', $concernId)
            ->whereIn('action', ['false_spam_appeal_restore', 'valid_report_appeal_restore'])
            ->sum('points'));
    }
}
