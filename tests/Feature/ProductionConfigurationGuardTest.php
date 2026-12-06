<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use LogicException;
use Tests\TestCase;

class ProductionConfigurationGuardTest extends TestCase
{
    public function test_production_rejects_debug_output(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.debug' => true,
            'services.sms.driver' => 'iprog',
        ]);

        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('Production debug mode should be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('APP_DEBUG must be false in production.', $exception->getMessage());
            $this->assertFalse(config('app.debug'));
        }
    }

    public function test_production_rejects_the_log_sms_driver(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.debug' => false,
            'services.sms.driver' => 'log',
        ]);

        $this->expectException(LogicException::class);
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_production_rejects_an_unconfigured_iprog_provider(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.debug' => false,
            'services.sms.driver' => 'iprog',
            'services.sms.iprog.api_token' => null,
        ]);

        $this->expectException(LogicException::class);
        (new AppServiceProvider($this->app))->boot();
    }
}
