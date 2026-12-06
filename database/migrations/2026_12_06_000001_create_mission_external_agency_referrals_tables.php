<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mission_external_referrals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('mission_id');
            $table->string('agency_name', 120);
            $table->string('external_reference', 120)->nullable();
            $table->string('status', 32)->default('pending');
            $table->uuid('created_by')->nullable();
            $table->timestamps(3);

            $table->foreign('mission_id')->references('id')->on('missions')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['mission_id', 'status']);
        });

        Schema::create('mission_external_referral_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('referral_id');
            $table->uuid('user_id')->nullable();
            $table->string('status', 32);
            $table->text('note')->nullable();
            $table->timestamp('contacted_at', 3)->nullable();
            $table->timestamps(3);

            $table->foreign('referral_id')->references('id')->on('mission_external_referrals')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['referral_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mission_external_referral_updates');
        Schema::dropIfExists('mission_external_referrals');
    }
};
