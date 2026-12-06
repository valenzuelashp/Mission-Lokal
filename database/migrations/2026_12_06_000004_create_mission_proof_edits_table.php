<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mission_proof_edits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('proof_id');
            $table->uuid('edited_by')->nullable();
            $table->json('previous_values');
            $table->json('new_values');
            $table->timestamp('created_at', 3)->useCurrent();

            $table->foreign('proof_id')->references('id')->on('mission_proof')->cascadeOnDelete();
            $table->foreign('edited_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['proof_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mission_proof_edits');
    }
};
