<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationPreservesExistingTablesTest extends TestCase
{
    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('profile_edit_requests');

        parent::tearDown();
    }

    public function test_audit_log_creation_migration_does_not_drop_existing_records(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('preserved_marker');
        });
        DB::table('audit_logs')->insert(['preserved_marker' => 'retain']);

        $migration = require database_path('migrations/2026_07_20_172346_create_audit_logs_table.php');
        try {
            $migration->up();
            self::fail('The migration should not replace an existing audit log table.');
        } catch (QueryException) {
            self::assertSame('retain', DB::table('audit_logs')->value('preserved_marker'));
        }
    }

    public function test_profile_edit_request_creation_migration_does_not_drop_existing_records(): void
    {
        Schema::create('profile_edit_requests', function (Blueprint $table) {
            $table->increments('id');
            $table->string('preserved_marker');
        });
        DB::table('profile_edit_requests')->insert(['preserved_marker' => 'retain']);

        $migration = require database_path('migrations/2026_07_20_133101_create_profile_edit_requests_table.php');
        try {
            $migration->up();
            self::fail('The migration should not replace an existing profile-edit request table.');
        } catch (QueryException) {
            self::assertSame('retain', DB::table('profile_edit_requests')->value('preserved_marker'));
        }
    }
}
