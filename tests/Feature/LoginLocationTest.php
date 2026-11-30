<?php

namespace Tests\Feature;

use App\Jobs\LocateLoginActivity;
use App\Models\LoginActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LoginLocationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('login_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('ip_address');
            $table->string('approximate_location')->default('Unknown');
        });
    }

    public function test_public_ip_location_is_enriched_and_cached(): void
    {
        Http::fake(['https://ipwho.is/*' => Http::response(['success' => true, 'ip' => '8.8.8.8', 'city' => 'Parañaque', 'region' => 'Metro Manila', 'country' => 'Philippines'])]);
        foreach ([1, 2] as $index) {
            $activity = LoginActivity::create(['ip_address' => '8.8.8.8']);
            (new LocateLoginActivity($activity->id))->handle();
            $this->assertSame('Parañaque, Metro Manila, Philippines', $activity->fresh()->approximate_location);
        }
        Http::assertSentCount(1);
    }

    public function test_private_addresses_are_not_sent_to_the_location_provider(): void
    {
        Http::fake();
        $activity = LoginActivity::create(['ip_address' => '127.0.0.1']);
        (new LocateLoginActivity($activity->id))->handle();
        $this->assertSame('Unknown', $activity->fresh()->approximate_location);
        Http::assertNothingSent();
    }

    public function test_provider_failure_keeps_the_login_record_with_unknown_location(): void
    {
        Http::fake(['https://ipwho.is/*' => Http::response([], 503)]);
        $activity = LoginActivity::create(['ip_address' => '8.8.4.4']);
        (new LocateLoginActivity($activity->id))->handle();
        $this->assertSame('Unknown', $activity->fresh()->approximate_location);
        $this->assertSame(1, LoginActivity::count());
    }

    public function test_forwarded_client_ip_is_used_only_when_the_proxy_is_trusted(): void
    {
        TrustProxies::flushState();
        TrustProxies::at(['10.0.0.10']);
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
        $middleware = new TrustProxies;

        $trustedRequest = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.10',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.20',
        ]);
        $trustedIp = $middleware->handle($trustedRequest, fn (Request $request) => $request->ip());
        $this->assertSame('203.0.113.20', $trustedIp);

        $untrustedRequest = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.11',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.20',
        ]);
        $untrustedIp = $middleware->handle($untrustedRequest, fn (Request $request) => $request->ip());
        $this->assertSame('10.0.0.11', $untrustedIp);

        TrustProxies::flushState();
    }

    public function test_location_provider_result_must_match_the_recorded_ip(): void
    {
        Http::fake(['https://ipwho.is/*' => Http::response([
            'success' => true,
            'ip' => '8.8.4.4',
            'city' => 'Somewhere',
            'region' => 'Other Region',
            'country' => 'Other Country',
        ])]);
        $activity = LoginActivity::create(['ip_address' => '8.8.8.8']);

        (new LocateLoginActivity($activity->id))->handle();

        $this->assertSame('Unknown', $activity->fresh()->approximate_location);
    }
}
