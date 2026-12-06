<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class PersonnelRosterSchema
{
    public static function create(): void
    {
        Schema::create('personnel_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('personnel_id');
            $table->string('label', 100);
            $table->string('shift_code', 20)->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->uuid('assigned_by')->nullable();
            $table->timestamps();
        });

        Schema::create('personnel_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('personnel_id');
            $table->uuid('personnel_schedule_id');
            $table->date('shift_date');
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('checked_out_at')->nullable();
            $table->timestamps();
        });

        Schema::create('personnel_schedule_change_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('personnel_id');
            $table->string('label', 100);
            $table->string('shift_code', 20)->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from');
            $table->string('reason', 1000);
            $table->string('status', 20)->default('pending');
            $table->uuid('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->timestamps();
        });
    }
}
