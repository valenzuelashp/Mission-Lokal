<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mission_assignments', function (Blueprint $table) {
            $table->dateTime('sms_reminder_attempted_at', 3)->nullable()->after('sms_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('mission_assignments', function (Blueprint $table) {
            $table->dropColumn('sms_reminder_attempted_at');
        });
    }
};
