<?php

namespace Tests\Feature;

use App\Console\Commands\SendMissionAcknowledgementReminders;
use App\Services\Sms\SmsGatewayInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MissionAcknowledgementSmsReminderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('role');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('mobile')->nullable();
            $table->string('preferred_locale', 3)->default('en');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->boolean('sms_enabled')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('barangays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
        });
        Schema::create('barangay_settings', function (Blueprint $table) {
            $table->uuid('barangay_id')->primary();
            $table->unsignedSmallInteger('ack_timeout_hours')->default(4);
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('status');
            $table->date('due_date')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('review_hold_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mission_personnel', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('personnel_id');
            $table->uuid('assigned_by')->nullable();
            $table->string('status');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mission_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->uuid('personnel_id')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('unassigned_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->timestamp('sms_reminder_attempted_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('visibility')->default('public');
            $table->string('severity')->default('medium');
            $table->string('address_text')->nullable();
            $table->boolean('is_blotter_candidate')->default(false);
            $table->boolean('is_vawc')->default(false);
            $table->uuid('category_id')->nullable();
            $table->uuid('subcategory_id')->nullable();
            $table->unsignedInteger('content_revision')->default(1);
        });
        Schema::create('concern_subcategories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->nullable();
            $table->boolean('force_private')->default(false);
        });
        Schema::create('concern_ai_analysis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
            $table->uuid('suggested_subcategory_id')->nullable();
            $table->boolean('is_current')->default(true);
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'concern_ai_analysis',
            'concern_subcategories',
            'concerns',
            'mission_assignments',
            'mission_personnel',
            'missions',
            'barangay_settings',
            'barangays',
            'personnel',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_intervals_are_shorter_for_higher_severity(): void
    {
        $this->assertSame(10, SendMissionAcknowledgementReminders::intervalMinutesForSeverity('critical'));
        $this->assertSame(20, SendMissionAcknowledgementReminders::intervalMinutesForSeverity('HIGH'));
        $this->assertSame(30, SendMissionAcknowledgementReminders::intervalMinutesForSeverity('medium'));
        $this->assertSame(40, SendMissionAcknowledgementReminders::intervalMinutesForSeverity('low'));
        $this->assertSame(30, SendMissionAcknowledgementReminders::intervalMinutesForSeverity('unknown'));
    }

    public function test_reminder_includes_assignment_details_and_waits_for_next_interval(): void
    {
        $assignment = $this->createAssignment();
        $gateway = new RecordingSmsGateway;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(1, $gateway->messages);
        $message = $gateway->messages[0];
        $this->assertStringContainsString('Mission: MS-', $message);
        $this->assertStringContainsString('Priority: Critical', $message);
        $this->assertStringContainsString('Issue: Pothole near the school', $message);
        $this->assertStringContainsString('Details: A large pothole is blocking one lane.', $message);
        $this->assertStringContainsString('Location: Mabini Street', $message);
        $this->assertStringContainsString('Acknowledge: ', $message);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();
        $this->assertCount(1, $gateway->messages);
        $this->assertNotNull(DB::table('mission_assignments')->where('id', $assignment)->value('sms_reminder_attempted_at'));
    }

    public function test_private_assignment_sms_does_not_expose_report_details(): void
    {
        $this->createAssignment(visibility: 'private');
        $gateway = new RecordingSmsGateway;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(1, $gateway->messages);
        $message = $gateway->messages[0];
        $this->assertStringContainsString('Details are private.', $message);
        $this->assertStringNotContainsString('Pothole near the school', $message);
        $this->assertStringNotContainsString('Mabini Street', $message);
        $this->assertStringNotContainsString('blocking one lane', $message);
    }

    public function test_filipino_assignment_sms_uses_filipino_labels(): void
    {
        $this->createAssignment(locale: 'fil');
        $gateway = new RecordingSmsGateway;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(1, $gateway->messages);
        $this->assertStringContainsString('Kumusta Alex,', $gateway->messages[0]);
        $this->assertStringContainsString('Misyon: MS-', $gateway->messages[0]);
        $this->assertStringContainsString('Prayoridad: Kritikal', $gateway->messages[0]);
        $this->assertStringContainsString('Takdang petsa:', $gateway->messages[0]);
    }

    public function test_failed_reminder_attempt_is_not_retried_every_minute(): void
    {
        $assignment = $this->createAssignment();
        $gateway = new RecordingSmsGateway;
        $gateway->shouldSucceed = false;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();
        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(1, $gateway->messages);
        $this->assertNotNull(DB::table('mission_assignments')->where('id', $assignment)->value('sms_reminder_attempted_at'));
    }

    public function test_reminders_stop_after_four_hours_or_acknowledgment(): void
    {
        $expiredAssignment = $this->createAssignment(assignedAt: now()->subHours(4));
        $acknowledgedAssignment = $this->createAssignment(acknowledgedAt: now()->subMinute());
        $gateway = new RecordingSmsGateway;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(0, $gateway->messages);
        $this->assertNull(DB::table('mission_assignments')->where('id', $expiredAssignment)->value('sms_reminder_attempted_at'));
        $this->assertNull(DB::table('mission_assignments')->where('id', $acknowledgedAssignment)->value('sms_reminder_attempted_at'));
    }

    public function test_reminders_stop_at_an_earlier_barangay_escalation_timeout(): void
    {
        $assignment = $this->createAssignment(assignedAt: now()->subHours(2), ackTimeoutHours: 1);
        $gateway = new RecordingSmsGateway;
        $this->app->instance(SmsGatewayInterface::class, $gateway);

        $this->artisan('missions:send-acknowledgement-reminders')->assertSuccessful();

        $this->assertCount(0, $gateway->messages);
        $this->assertNull(DB::table('mission_assignments')->where('id', $assignment)->value('sms_reminder_attempted_at'));
    }

    private function createAssignment(
        string $severity = 'critical',
        string $visibility = 'public',
        $assignedAt = null,
        $acknowledgedAt = null,
        int $ackTimeoutHours = 4,
        string $locale = 'en',
    ): string {
        $now = now();
        $barangayId = (string) Str::uuid();
        $userId = (string) Str::uuid();
        $personnelId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        $missionId = (string) Str::uuid();
        $assignmentId = (string) Str::uuid();

        DB::table('barangays')->insert(['id' => $barangayId, 'name' => 'Barangay One']);
        DB::table('barangay_settings')->insert([
            'barangay_id' => $barangayId,
            'ack_timeout_hours' => $ackTimeoutHours,
        ]);
        DB::table('users')->insert([
            'id' => $userId,
            'barangay_id' => $barangayId,
            'role' => 'personnel',
            'first_name' => 'Alex',
            'mobile' => '09170000000',
            'preferred_locale' => $locale,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('personnel')->insert([
            'id' => $personnelId,
            'user_id' => $userId,
            'sms_enabled' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('concerns')->insert([
            'id' => $concernId,
            'title' => 'Pothole near the school',
            'description' => 'A large pothole is blocking one lane.',
            'visibility' => $visibility,
            'severity' => $severity,
            'address_text' => 'Mabini Street',
            'is_blotter_candidate' => false,
            'is_vawc' => false,
            'content_revision' => 1,
        ]);
        DB::table('missions')->insert([
            'id' => $missionId,
            'barangay_id' => $barangayId,
            'concern_id' => $concernId,
            'status' => 'assigned',
            'due_date' => $now->copy()->addDay()->toDateString(),
            'acknowledged_at' => $acknowledgedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('mission_personnel')->insert([
            'id' => (string) Str::uuid(),
            'mission_id' => $missionId,
            'personnel_id' => $personnelId,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('mission_assignments')->insert([
            'id' => $assignmentId,
            'mission_id' => $missionId,
            'personnel_id' => $userId,
            'assigned_at' => ($assignedAt ?? $now->copy()->subMinutes(6)),
            'sms_sent_at' => $now->copy()->subMinutes(11),
            'acknowledged_at' => $acknowledgedAt,
        ]);

        return $assignmentId;
    }
}

class RecordingSmsGateway implements SmsGatewayInterface
{
    public array $messages = [];

    public bool $shouldSucceed = true;

    public function send(string $mobile, string $message): bool
    {
        $this->messages[] = $message;

        return $this->shouldSucceed;
    }
}
