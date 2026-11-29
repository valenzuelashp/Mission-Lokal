<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('concerns', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index();
            $table->text('archive_reason')->nullable();
        });

        Schema::create('concern_withdrawal_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('concern_id')->constrained('concerns')->cascadeOnDelete();
            $table->foreignUuid('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->text('reason')->nullable();
            $table->string('status', 24)->default('pending');
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['concern_id', 'status'], 'idx_withdrawal_concern_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concern_withdrawal_requests');

        Schema::table('concerns', function (Blueprint $table) {
            $table->dropColumn(['archived_at', 'archive_reason']);
        });
    }
};
