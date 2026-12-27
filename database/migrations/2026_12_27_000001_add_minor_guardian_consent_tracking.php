<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['resident_registrations', 'resident_profiles'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'guardian_consent_attested_at')) {
                    $table->timestamp('guardian_consent_attested_at')->nullable();
                }
                if (! Schema::hasColumn($tableName, 'guardian_consent_verified_at')) {
                    $table->timestamp('guardian_consent_verified_at')->nullable();
                }
                if (! Schema::hasColumn($tableName, 'guardian_consent_verification_method')) {
                    $table->string('guardian_consent_verification_method', 30)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['resident_registrations', 'resident_profiles'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $columns = array_values(array_filter(
                    ['guardian_consent_attested_at', 'guardian_consent_verified_at', 'guardian_consent_verification_method'],
                    fn (string $column): bool => Schema::hasColumn($tableName, $column),
                ));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
