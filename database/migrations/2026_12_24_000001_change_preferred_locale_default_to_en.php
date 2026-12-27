<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'preferred_locale')) {
            return;
        }

        DB::table('users')
            ->whereNull('preferred_locale')
            ->update(['preferred_locale' => 'en']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('preferred_locale', 3)->default('en')->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'preferred_locale')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('preferred_locale', 3)->default('fil')->change();
        });
    }
};
