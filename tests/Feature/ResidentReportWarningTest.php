<?php

namespace Tests\Feature;

use App\Models\Concern;
use App\Models\ConcernAiAnalysis;
use App\Services\ResidentReportWarningService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentReportWarningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 12:00:00');

        Schema::dropIfExists('notifications');
        Schema::dropIfExists('resident_report_warnings');
        Schema::dropIfExists('concerns');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role');
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('reporter_id')->nullable();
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
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('channel');
            $table->string('event_type');
            $table->string('title')->nullable();
            $table->text('body');
            $table->json('payload')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_confirmation_sends_one_ai_warning_per_concern_per_month(): void
    {
        $userId = (string) Str::uuid();
        $concernId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $userId, 'role' => 'resident']);
        $concern = new Concern;
        $concern->setRawAttributes(['id' => $concernId, 'reporter_id' => $userId, 'status' => 'spam'], true);
        $analysis = new ConcernAiAnalysis;
        $analysis->setRawAttributes([
            'id' => (string) Str::uuid(),
            'raw_model_output' => json_encode(['report_quality' => 'possible_spam']),
        ], true);
        $service = app(ResidentReportWarningService::class);

        $service->notifyConfirmedFalseSpam($concern, $analysis, 0, 5, 'The image was reused from another report.');
        $service->notifyConfirmedFalseSpam($concern, $analysis, 0, 5, 'The image was reused from another report.');
        self::assertSame(1, $service->countForCurrentMonth($userId));
        self::assertSame(1, DB::table('notifications')->where('event_type', 'report_possible_spam_warning')->count());

        Carbon::setTestNow('2026-12-01 00:01:00');
        self::assertSame(0, $service->countForCurrentMonth($userId));

        $newAnalysis = new ConcernAiAnalysis;
        $newAnalysis->setRawAttributes([
            'id' => (string) Str::uuid(),
            'raw_model_output' => json_encode(['report_quality' => 'possible_spam']),
        ], true);
        $service->notifyConfirmedFalseSpam($concern, $newAnalysis, 0, 5, 'The image was reused from another report.');
        self::assertSame(1, $service->countForCurrentMonth($userId));
        self::assertSame(2, DB::table('notifications')->where('event_type', 'report_possible_spam_warning')->count());
    }

    public function test_non_spam_analysis_sends_decision_notice_without_ai_warning(): void
    {
        $userId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $userId, 'role' => 'resident']);
        $concern = new Concern;
        $concern->setRawAttributes(['id' => (string) Str::uuid(), 'reporter_id' => $userId, 'status' => 'spam'], true);
        $analysis = new ConcernAiAnalysis;
        $analysis->setRawAttributes([
            'id' => (string) Str::uuid(),
            'raw_model_output' => json_encode(['report_quality' => 'ready_for_review']),
        ], true);

        app(ResidentReportWarningService::class)->notifyConfirmedFalseSpam($concern, $analysis, 0, 5, 'This report was intentionally fabricated.');

        self::assertSame(0, DB::table('resident_report_warnings')->count());
        self::assertSame(1, DB::table('notifications')->where('event_type', 'report_false_spam_decision')->count());
    }
}
