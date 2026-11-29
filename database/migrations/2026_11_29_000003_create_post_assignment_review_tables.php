<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->timestamp('review_hold_at')->nullable();
        });

        Schema::create('concern_review_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('mission_id')->constrained('missions')->cascadeOnDelete();
            $table->foreignUuid('concern_id')->constrained('concerns')->cascadeOnDelete();
            $table->foreignUuid('reported_by')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('evidence');
            $table->string('status', 32)->default('pending');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['mission_id', 'status'], 'idx_concern_review_mission_status');
        });

        Schema::create('resident_report_appeals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('concern_id')->constrained('concerns')->cascadeOnDelete();
            $table->text('reason');
            $table->string('status', 24)->default('pending');
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique('concern_id', 'uk_resident_report_appeal_concern');
            $table->index(['user_id', 'status'], 'idx_resident_report_appeal_user_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_report_appeals');
        Schema::dropIfExists('concern_review_requests');

        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn('review_hold_at');
        });
    }
};
