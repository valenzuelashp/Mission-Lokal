<?php

namespace Tests\Feature;

use App\Models\User;
use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Middleware\EnsureSessionIsUnlocked;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentSuspensionTest extends TestCase
{
    private string $barangayId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureSessionIsCurrent::class,
            EnsureSessionIsUnlocked::class,
            HandleInertiaRequests::class,
            EnsureBarangayIsActive::class,
        ]);
        $this->barangayId = (string) Str::uuid();

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('resident_profiles');
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id')->nullable();
            $table->string('role');
            $table->string('account_id')->nullable();
            $table->string('password')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->text('suspension_reason')->nullable();
            $table->uuid('suspended_by')->nullable();
            $table->string('active_session_token')->nullable();
            $table->timestamp('session_locked_at')->nullable();
            $table->timestamp('session_away_at')->nullable();
            $table->string('remember_token')->nullable();
            $table->timestamps();
        });
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id');
            $table->unsignedInteger('civic_xp')->default(50);
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('barangay_id')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->string('entity_id');
            $table->text('metadata')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('channel');
            $table->string('event_type');
            $table->string('title')->nullable();
            $table->text('body');
            $table->json('payload')->nullable();
            $table->boolean('is_read')->default(false);
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
    }

    private function admin(): User
    {
        $admin = new User;
        $admin->setRawAttributes([
            'id' => (string) Str::uuid(),
            'role' => 'admin',
            'is_view_only' => false,
            'barangay_id' => $this->barangayId,
        ], true);

        return $admin;
    }

    private function resident(int $xp): User
    {
        $resident = User::query()->create([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'role' => 'resident',
            'account_id' => 'RES-'.Str::random(8),
        ]);
        DB::table('resident_profiles')->insert([
            'user_id' => $resident->id,
            'civic_xp' => $xp,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $resident;
    }

    public function test_admin_can_suspend_only_at_25_xp_or_lower_and_can_reinstate_with_reason(): void
    {
        $resident = $this->resident(25);
        $this->actingAs($this->admin());

        $this->post(route('admin.residents.suspend', $resident->id), [
            'reason' => 'Resident account reached the low Civic XP review threshold.',
        ])->assertRedirect();

        self::assertNotNull($resident->fresh()->suspended_at);
        self::assertSame(1, DB::table('audit_logs')->count());
        self::assertDatabaseHas('audit_logs', ['action' => 'SUSPEND_RESIDENT', 'entity_id' => $resident->id]);
        self::assertDatabaseHas('notifications', [
            'user_id' => $resident->id,
            'event_type' => 'resident_account_suspended',
        ]);

        $this->post(route('admin.residents.reinstate', $resident->id), [
            'reason' => 'Account reinstated after administrative review.',
        ])->assertRedirect();

        self::assertNull($resident->fresh()->suspended_at);
        self::assertDatabaseHas('audit_logs', ['action' => 'REINSTATE_RESIDENT', 'entity_id' => $resident->id]);
        self::assertDatabaseHas('notifications', [
            'user_id' => $resident->id,
            'event_type' => 'resident_account_reinstated',
        ]);
    }

    public function test_server_rejects_suspension_above_threshold(): void
    {
        $resident = $this->resident(26);
        $this->actingAs($this->admin());

        $this->post(route('admin.residents.suspend', $resident->id), [
            'reason' => 'Resident account reached the low Civic XP review threshold.',
        ])->assertSessionHasErrors('suspension');

        self::assertNull($resident->fresh()->suspended_at);
        self::assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_suspended_resident_cannot_log_in_or_continue_an_existing_session(): void
    {
        $resident = User::query()->create([
            'id' => (string) Str::uuid(),
            'barangay_id' => $this->barangayId,
            'role' => 'resident',
            'account_id' => 'RES-'.Str::random(8),
            'password' => Hash::make('ResidentPassword!123'),
        ]);
        $resident->forceFill([
            'suspended_at' => now(),
            'suspension_reason' => 'Repeated fabricated reports were confirmed.',
        ])->save();

        $this->post('/login', [
            'account_id' => $resident->account_id,
            'password' => 'ResidentPassword!123',
        ])->assertSessionHasErrors('account_id');
        $this->assertGuest();

        $this->actingAs($resident)
            ->withHeader('X-Inertia', 'true')
            ->get('/feed')
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
