<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Mail\LoginVerificationMail;
use App\Models\User;
use App\Services\LoginApprovalService;
use App\Services\WebPushService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class LoginApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(HandleInertiaRequests::class);
        Queue::fake();
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id')->nullable();
            $table->string('account_id');
            $table->string('email')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('role');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->date('password_prompt_snoozed_on')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id');
            $table->string('verification_status');
        });
        (require database_path('migrations/2026_11_28_000002_add_session_security.php'))->up();
        (require database_path('migrations/2026_11_28_000003_add_session_lock_version.php'))->up();
        (require database_path('migrations/2026_11_28_000005_add_session_away_timer.php'))->up();
        (require database_path('migrations/2026_11_29_000001_create_login_approval_tables.php'))->up();
        config(['push.public_key' => null, 'push.private_key' => null]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('login_approvals');
        Schema::dropIfExists('trusted_device_pairings');
        Schema::dropIfExists('trusted_push_subscriptions');
        Schema::dropIfExists('login_activities');
        Schema::dropIfExists('resident_profiles');
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    private function admin(): User
    {
        $user = User::create([
            'account_id' => strtoupper('ADMIN'.Str::random(8)),
            'email' => 'admin@example.test',
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'role' => 'admin',
            'password' => 'StrongPassword!123',
        ]);
        $user->forceFill([
            'active_session_token' => Str::random(64),
            'session_pin_hash' => Hash::make('123456'),
        ])->save();

        return $user;
    }

    private function resident(array $overrides = []): User
    {
        $resident = User::create(array_replace([
            'account_id' => 'RES'.Str::random(8),
            'email' => 'resident@example.test',
            'first_name' => 'Test',
            'last_name' => 'Resident',
            'role' => 'resident',
            'password' => 'RES-TEMP!Resident',
            'is_active' => true,
        ], $overrides));
        DB::table('resident_profiles')->insert([
            'user_id' => $resident->id,
            'verification_status' => 'approved',
        ]);

        return $resident;
    }

    public function test_email_code_approval_keeps_old_session_until_new_login_is_completed(): void
    {
        Mail::fake();
        $user = $this->admin();
        $oldToken = $user->active_session_token;
        self::assertTrue(Hash::check('StrongPassword!123', $user->fresh()->password));

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        self::assertNotEmpty(session('pending_login_approval_id'));
        self::assertNotEmpty(session('pending_login_approval_nonce'));
        $pending = DB::table('login_approvals')->where('id', session('pending_login_approval_id'))->first();
        self::assertNotNull($pending);
        self::assertSame(hash('sha256', session('pending_login_approval_nonce')), $pending->session_nonce_hash);
        $this->assertGuest();
        $this->assertSame($oldToken, $user->fresh()->active_session_token);

        $code = null;
        Mail::assertSent(LoginVerificationMail::class, function (LoginVerificationMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('admin@example.test');
        });
        self::assertIsString($code);

        $this->postJson('/login/confirmation/verify-email', ['code' => $code])->assertOk()->assertJson(['verified' => true]);
        $this->assertSame($oldToken, $user->fresh()->active_session_token);

        $this->post('/login/confirmation/complete')->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldToken, $user->fresh()->active_session_token);
        $this->assertNotNull($user->fresh()->session_locked_at);
        $this->assertNull(session('trusted_device_prompt_pending_until'));
        $this->get(route('admin.dashboard'))->assertRedirect(route('session.lock'));
    }

    public function test_unverified_resident_must_verify_email_then_change_legacy_temporary_password(): void
    {
        Mail::fake();
        $resident = $this->resident([
            'account_id' => 'RES-TEMP',
            'last_name' => 'Resident',
            'password' => 'RES-TEMP!Resident',
        ]);

        $this->post('/login', [
            'account_id' => $resident->account_id,
            'password' => 'RES-TEMP!Resident',
        ])->assertRedirect(route('login.confirmation'));

        $this->assertGuest();
        self::assertTrue($resident->fresh()->must_change_password);
        self::assertNotNull($resident->fresh()->active_session_token);

        $code = null;
        Mail::assertSent(LoginVerificationMail::class, function (LoginVerificationMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('resident@example.test');
        });
        self::assertIsString($code);

        $this->postJson('/login/confirmation/verify-email', ['code' => $code])
            ->assertOk()->assertJson(['verified' => true]);
        $this->post('/login/confirmation/complete')->assertRedirect(route('feed'));

        $this->assertAuthenticatedAs($resident);
        self::assertNotNull($resident->fresh()->email_verified_at);

        $resident = $resident->fresh();
        $resident->forceFill([
            'session_pin_hash' => Hash::make('123456'),
            'session_locked_at' => null,
        ])->save();
        $this->actingAs($resident);

        $this->get('/feed')->assertRedirect(route('password.custom.edit'));
        $this->post('/password/prompt/dismiss')->assertRedirect(route('password.custom.edit'));
        $this->get(route('password.custom.edit'))->assertOk();

        $this->post(route('password.custom.store'), [
            'password' => 'RES-TEMP!Resident',
            'password_confirmation' => 'RES-TEMP!Resident',
        ])->assertSessionHasErrors('password');

        $this->post(route('password.custom.store'), [
            'password' => 'ChangedPassword!123',
            'password_confirmation' => 'ChangedPassword!123',
        ])->assertRedirect(route('feed'));

        self::assertTrue(Hash::check('ChangedPassword!123', $resident->fresh()->password));
        self::assertFalse($resident->fresh()->must_change_password);
    }

    public function test_resident_without_email_cannot_start_a_portal_session(): void
    {
        $resident = $this->resident([
            'email' => null,
            'is_active' => false,
        ]);

        $this->post('/login', [
            'account_id' => $resident->account_id,
            'password' => 'RES-TEMP!Resident',
        ])->assertSessionHasErrors('account_id');

        $this->assertGuest();
        self::assertNull($resident->fresh()->active_session_token);
    }

    public function test_existing_resident_session_is_revoked_until_email_is_verified(): void
    {
        $resident = $this->resident([
            'email_verified_at' => null,
        ]);
        $resident->forceFill([
            'active_session_token' => Str::random(64),
            'session_pin_hash' => Hash::make('123456'),
        ])->save();

        $this->actingAs($resident)
            ->withSession(['active_session_token' => $resident->active_session_token])
            ->get('/feed')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_phone_approval_replaces_session_only_after_the_trusted_device_approves(): void
    {
        $user = $this->admin();
        $oldToken = $user->active_session_token;
        $approvalUrl = null;
        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('configured')->atLeast()->times(2)->andReturn(true);
        $push->shouldReceive('subscriptionsExist')->once()->withArgs(fn (User $candidate) => $candidate->is($user))->andReturn(true);
        $push->shouldReceive('send')->once()->andReturnUsing(function (User $candidate, array $payload) use (&$approvalUrl): int {
            $approvalUrl = $payload['url'];

            return 1;
        });
        $this->app->instance(WebPushService::class, $push);

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        $this->assertSame($oldToken, $user->fresh()->active_session_token);
        self::assertIsString($approvalUrl);
        $token = basename(parse_url($approvalUrl, PHP_URL_PATH));

        $this->postJson('/login-approval/'.$token, ['decision' => 'approve'])
            ->assertOk()
            ->assertJson(['status' => 'approved']);
        $this->assertSame($oldToken, $user->fresh()->active_session_token);

        $this->post('/login/confirmation/complete')->assertRedirect(route('admin.dashboard'));
        $this->assertNotSame($oldToken, $user->fresh()->active_session_token);
        $this->assertNotNull($user->fresh()->session_locked_at);
        $this->get(route('admin.dashboard'))->assertRedirect(route('session.lock'));
    }

    public function test_approved_login_offers_current_device_pairing_only_after_pin_unlock(): void
    {
        config([
            'push.public_key' => 'test-public-key',
            'push.private_key' => 'test-private-key',
            'push.subject' => 'mailto:test@example.test',
        ]);
        $user = $this->admin();
        $existingDeviceId = (string) Str::uuid();
        $existingEndpoint = 'https://fcm.googleapis.com/fcm/send/existing-phone-subscription';
        DB::table('trusted_push_subscriptions')->insert([
            'id' => $existingDeviceId,
            'user_id' => $user->id,
            'endpoint_hash' => hash('sha256', $existingEndpoint),
            'endpoint' => Crypt::encryptString($existingEndpoint),
            'public_key' => Crypt::encryptString('existing-public-key'),
            'auth_token' => Crypt::encryptString('existing-auth-token'),
            'content_encoding' => 'aes128gcm',
            'device_label' => 'Existing phone',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $approvalUrl = null;
        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('configured')->atLeast()->times(3)->andReturn(true);
        $push->shouldReceive('subscriptionsExist')->once()->withArgs(fn (User $candidate) => $candidate->is($user))->andReturn(true);
        $push->shouldReceive('send')->once()->andReturnUsing(function (User $candidate, array $payload) use (&$approvalUrl): int {
            $approvalUrl = $payload['url'];

            return 1;
        });
        $this->app->instance(WebPushService::class, $push);

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        $token = basename(parse_url($approvalUrl, PHP_URL_PATH));
        $this->postJson('/login-approval/'.$token, ['decision' => 'approve'])->assertOk();
        $this->post('/login/confirmation/complete')->assertRedirect(route('admin.dashboard'));
        $this->assertNotNull(session('trusted_device_prompt_pending_until'));
        $this->assertNull(session('trusted_device_enrollment_until'));

        $this->postJson('/session/unlock', ['pin' => '123456'])
            ->assertOk()
            ->assertJsonPath('trusted_device_offer.public_key', 'test-public-key');
        $this->assertNotNull(session('trusted_device_enrollment_until'));

        $this->postJson('/session/trusted-devices/current', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/new-browser-subscription',
            'keys' => ['p256dh' => 'browser-public-key', 'auth' => 'browser-auth-token'],
            'device_label' => 'This device',
        ])->assertOk()->assertJson(['registered' => true]);
        $this->assertDatabaseHas('trusted_push_subscriptions', [
            'user_id' => $user->id,
            'device_label' => 'This device',
        ]);
        $this->assertDatabaseHas('trusted_push_subscriptions', [
            'id' => $existingDeviceId,
            'device_label' => 'Existing phone',
        ]);
        $this->assertDatabaseCount('trusted_push_subscriptions', 2);
        $this->assertNull(session('trusted_device_enrollment_until'));

        $this->postJson('/session/trusted-devices/current', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/another-subscription',
            'keys' => ['p256dh' => 'another-public-key', 'auth' => 'another-auth-token'],
        ])->assertForbidden();
    }

    public function test_email_code_is_sent_automatically_when_trusted_push_cannot_be_delivered(): void
    {
        Mail::fake();
        $user = $this->admin();
        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('configured')->once()->andReturn(true);
        $push->shouldReceive('subscriptionsExist')->once()->withArgs(fn (User $candidate) => $candidate->is($user))->andReturn(true);
        $push->shouldReceive('send')->once()->andReturn(0);
        $this->app->instance(WebPushService::class, $push);

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        Mail::assertSent(LoginVerificationMail::class, fn (LoginVerificationMail $mail) => $mail->hasTo('admin@example.test'));
        $this->assertDatabaseHas('login_approvals', [
            'user_id' => $user->id,
            'status' => 'pending',
            'email_code_sends' => 1,
        ]);
    }

    public function test_email_code_is_sent_when_trusted_push_delivery_throws(): void
    {
        Mail::fake();
        $user = $this->admin();
        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('configured')->once()->andReturn(true);
        $push->shouldReceive('subscriptionsExist')->once()->withArgs(fn (User $candidate) => $candidate->is($user))->andReturn(true);
        $push->shouldReceive('send')->once()->andThrow(new \RuntimeException('Push provider unavailable.'));
        $this->app->instance(WebPushService::class, $push);

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        Mail::assertSent(LoginVerificationMail::class, fn (LoginVerificationMail $mail) => $mail->hasTo('admin@example.test'));
        $this->assertDatabaseHas('login_approvals', [
            'user_id' => $user->id,
            'status' => 'pending',
            'email_code_sends' => 1,
        ]);
    }

    public function test_pending_new_login_can_resend_email_code_after_cooldown(): void
    {
        Mail::fake();
        $user = $this->admin();

        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        $codes = [Mail::sent(LoginVerificationMail::class)->first()->code];

        $this->postJson('/login/confirmation/email-code')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->travel(61)->seconds();
        $this->postJson('/login/confirmation/email-code')->assertOk()->assertJson(['sent' => true]);
        Mail::assertSentCount(2);
        $codes[] = Mail::sent(LoginVerificationMail::class)->values()[1]->code;
        self::assertNotSame($codes[0], $codes[1]);

        $this->postJson('/login/confirmation/verify-email', ['code' => $codes[0]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
        $this->postJson('/login/confirmation/verify-email', ['code' => $codes[1]])
            ->assertOk()
            ->assertJson(['verified' => true]);
    }

    public function test_invalid_email_code_cannot_take_over_the_active_session(): void
    {
        Mail::fake();
        $user = $this->admin();
        $oldToken = $user->active_session_token;
        $this->post('/admin-personnel/login', [
            'account_id' => $user->account_id,
            'password' => 'StrongPassword!123',
        ])->assertRedirect(route('login.confirmation'));

        $this->postJson('/login/confirmation/verify-email', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertSame($oldToken, $user->fresh()->active_session_token);
        $this->assertDatabaseHas('login_approvals', ['user_id' => $user->id, 'status' => 'pending']);
    }

    public function test_denied_phone_approval_leaves_the_existing_session_active(): void
    {
        $user = $this->admin();
        $oldToken = $user->active_session_token;
        $approvalToken = Str::random(64);
        DB::table('login_approvals')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'session_id' => 'phone-test-session',
            'session_nonce_hash' => hash('sha256', 'not-used'),
            'approval_token_hash' => hash('sha256', $approvalToken),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/login-approval/'.$approvalToken, ['decision' => 'deny'])
            ->assertOk()
            ->assertJson(['status' => 'denied']);

        $this->assertSame($oldToken, $user->fresh()->active_session_token);
        $this->assertDatabaseHas('login_approvals', ['user_id' => $user->id, 'status' => 'denied']);
    }

    public function test_authenticated_user_can_pair_and_remove_a_trusted_phone(): void
    {
        config(['push.public_key' => 'public-key', 'push.private_key' => 'private-key']);
        $user = $this->admin();
        $this->actingAs($user)->withSession(['active_session_token' => $user->active_session_token]);

        $pairing = $this->postJson('/session/trusted-devices/pair', ['pin' => '123456'])
            ->assertOk()
            ->json('url');
        $token = basename(parse_url($pairing, PHP_URL_PATH));
        $endpoint = 'https://fcm.googleapis.com/fcm/send/test-subscription';

        $this->postJson('/trusted-device/pair/'.$token, [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'browser-public-key', 'auth' => 'browser-auth-token'],
            'device_label' => 'Test phone',
        ])->assertOk()->assertJson(['registered' => true]);

        $subscription = DB::table('trusted_push_subscriptions')->where('user_id', $user->id)->first();
        self::assertNotNull($subscription);
        self::assertSame($endpoint, Crypt::decryptString($subscription->endpoint));

        $this->delete('/session/trusted-devices/'.$subscription->id)->assertRedirect();
        $this->assertDatabaseMissing('trusted_push_subscriptions', ['id' => $subscription->id]);
    }

    public function test_pairing_rejects_non_push_hosts_to_prevent_server_side_requests(): void
    {
        config(['push.public_key' => 'public-key', 'push.private_key' => 'private-key']);
        $user = $this->admin();
        $this->actingAs($user)->withSession(['active_session_token' => $user->active_session_token]);
        $pairing = $this->postJson('/session/trusted-devices/pair', ['pin' => '123456'])->json('url');
        $token = basename(parse_url($pairing, PHP_URL_PATH));

        $this->postJson('/trusted-device/pair/'.$token, [
            'endpoint' => 'https://127.0.0.1/internal',
            'keys' => ['p256dh' => 'browser-public-key', 'auth' => 'browser-auth-token'],
        ])->assertStatus(422);

        $this->assertDatabaseCount('trusted_push_subscriptions', 0);
    }
}
