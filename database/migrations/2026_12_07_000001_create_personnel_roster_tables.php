<?php

use App\Enums\PersonnelShift;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_schedules', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->string('label', 100);
            $table->string('shift_code', 20)->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from')->index();
            $table->date('effective_until')->nullable()->index();
            $table->char('assigned_by', 36)->nullable();
            $table->timestamps(3);

            $table->foreign('personnel_id')->references('id')->on('personnel')->onDelete('cascade');
            $table->foreign('assigned_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['personnel_id', 'effective_from', 'effective_until'], 'personnel_schedule_lookup');
        });

        Schema::create('personnel_attendances', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->char('personnel_schedule_id', 36);
            $table->date('shift_date');
            $table->dateTime('checked_in_at', 3)->nullable();
            $table->dateTime('checked_out_at', 3)->nullable();
            $table->timestamps(3);

            $table->foreign('personnel_id')->references('id')->on('personnel')->onDelete('cascade');
            $table->foreign('personnel_schedule_id')->references('id')->on('personnel_schedules')->onDelete('cascade');
            $table->unique(['personnel_id', 'shift_date']);
            $table->index(['shift_date', 'checked_in_at', 'checked_out_at'], 'personnel_attendance_availability');
        });

        Schema::create('personnel_schedule_change_requests', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('personnel_id', 36);
            $table->string('label', 100);
            $table->string('shift_code', 20)->nullable();
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->date('effective_from');
            $table->string('reason', 1000);
            $table->string('status', 20)->default('pending');
            $table->char('reviewed_by', 36)->nullable();
            $table->dateTime('reviewed_at', 3)->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->timestamps(3);

            $table->foreign('personnel_id')->references('id')->on('personnel')->onDelete('cascade');
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['personnel_id', 'status']);
        });

        $shiftTimes = [
            PersonnelShift::Morning->value => ['08:00:00', '16:00:00', 'First Shift'],
            PersonnelShift::Evening->value => ['16:00:00', '00:00:00', 'Second Shift'],
            PersonnelShift::Overnight->value => ['00:00:00', '08:00:00', 'Third Shift'],
        ];

        foreach (DB::table('personnel')->whereNotNull('shift')->get(['id', 'shift']) as $personnel) {
            if (! isset($shiftTimes[$personnel->shift])) {
                continue;
            }

            [$startsAt, $endsAt, $label] = $shiftTimes[$personnel->shift];
            DB::table('personnel_schedules')->insert([
                'id' => (string) Str::uuid(),
                'personnel_id' => $personnel->id,
                'label' => $label,
                'shift_code' => $personnel->shift,
                'days_of_week' => json_encode([1, 2, 3, 4, 5, 6, 7]),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'effective_from' => '2000-01-01',
                'assigned_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_schedule_change_requests');
        Schema::dropIfExists('personnel_attendances');
        Schema::dropIfExists('personnel_schedules');
    }
};
