<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ImportResidentsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id')->nullable();
            $table->string('account_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('name_extension')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->date('password_prompt_snoozed_on')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('active_session_token')->nullable();
            $table->timestamp('session_locked_at')->nullable();
            $table->timestamp('session_away_at')->nullable();
            $table->string('remember_token')->nullable();
            $table->timestamps();
        });
        Schema::create('barangays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
        });
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id');
            $table->string('verification_status');
            $table->date('birthday');
            $table->text('address')->nullable();
            $table->string('digital_id_code')->nullable();
            $table->string('digital_id_verification_token')->nullable();
            $table->unsignedInteger('civic_xp')->default(50);
            $table->timestamps();
        });
        \Illuminate\Support\Facades\DB::table('barangays')->insert([
            'id' => (string) Str::uuid(),
            'name' => 'Test Barangay',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('resident_profiles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('barangays');

        parent::tearDown();
    }

    public function test_import_keeps_existing_credentials_and_disables_accounts_without_verified_email(): void
    {
        $existing = User::create([
            'account_id' => 'RES-EXISTING',
            'role' => 'resident',
            'first_name' => 'Existing',
            'last_name' => 'Resident',
            'email' => 'resident@example.test',
            'password' => 'ExistingStrong!123',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $existingPasswordHash = $existing->password;

        $legacy = User::create([
            'account_id' => 'RES-LEGACY',
            'role' => 'resident',
            'first_name' => 'Legacy',
            'last_name' => 'Legacy Resident',
            'email' => 'res-legacy@system.local',
            'password' => 'RES-LEGACY!Legacy resident',
            'is_active' => true,
            'active_session_token' => Str::random(64),
        ]);

        $path = tempnam(sys_get_temp_dir(), 'resident-import-');
        self::assertIsString($path);
        file_put_contents($path, implode("\n", [
            'account_id,first_name,last_name,birthday',
            'RES-EXISTING,Updated,Resident,1990-01-01',
            'RES-LEGACY,Legacy,Legacy Resident,1991-02-02',
            'RES-NEW,New,Resident,1992-03-03',
        ]));

        try {
            self::assertSame(0, Artisan::call('residents:import', ['file' => $path]));
        } finally {
            unlink($path);
        }

        $existing->refresh();
        self::assertSame($existingPasswordHash, $existing->password);
        self::assertSame('resident@example.test', $existing->email);
        self::assertTrue($existing->is_active);
        self::assertNotNull($existing->email_verified_at);

        $legacy->refresh();
        self::assertNull($legacy->email);
        self::assertFalse($legacy->is_active);
        self::assertTrue($legacy->must_change_password);
        self::assertNull($legacy->active_session_token);
        self::assertTrue($legacy->usesLegacyResidentPassword());

        $newUser = User::where('account_id', 'RES-NEW')->firstOrFail();
        self::assertNull($newUser->email);
        self::assertFalse($newUser->is_active);
        self::assertTrue($newUser->must_change_password);
        self::assertTrue(Hash::check('RES-NEW!Resident', $newUser->password));
    }
}
