<?php

namespace Tests\Unit;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class HttpBootstrapTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_http_requests_boot_without_first_bootstrapping_the_console(): void
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->assertFalse($app->bound('config'));

        $kernel = $app->make(Kernel::class);
        $request = Request::create('/up');
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($app->bound('config'));
        $kernel->terminate($request, $response);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_trusted_proxy_configuration_is_applied_after_configuration_loads(): void
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $app->make('config')->set('app.trusted_proxies', ['10.0.0.1']);
        });
        $kernel = $app->make(Kernel::class);

        $request = Request::create('/up', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.20',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $response = $kernel->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('203.0.113.20', $request->ip());
        $this->assertSame('http', $request->getScheme());
        $kernel->terminate($request, $response);

        $request = Request::create('/up', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.20',
        ]);
        $response = $kernel->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('10.0.0.2', $request->ip());
        $kernel->terminate($request, $response);
    }
}
