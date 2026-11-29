<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->text('suspension_reason')->nullable();
            $table->foreignUuid('suspended_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('resident_report_warnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('concern_id')->constrained('concerns')->cascadeOnDelete();
            $table->foreignUuid('analysis_id')->constrained('concern_ai_analysis')->cascadeOnDelete();
            $table->char('warning_month', 7);
            $table->timestamp('created_at');
            $table->unique(['user_id', 'concern_id', 'warning_month'], 'uk_resident_report_warning_month');
            $table->index(['user_id', 'warning_month'], 'idx_resident_warning_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_report_warnings');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['suspended_by']);
            $table->dropColumn(['suspended_at', 'suspension_reason', 'suspended_by']);
        });
    }
};
