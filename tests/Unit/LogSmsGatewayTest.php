<?php

namespace Tests\Unit;

use App\Services\Sms\LogSmsGateway;
use Illuminate\Support\Facades\Log;
use LogicException;
use Tests\TestCase;

class LogSmsGatewayTest extends TestCase
{
    public function test_simulated_sms_does_not_log_recipient_or_message(): void
    {
        $this->app['env'] = 'local';
        Log::shouldReceive('info')
            ->once()
            ->with('SMS delivery simulated; no provider was called.');

        $this->assertFalse((new LogSmsGateway)->send('09123456789', 'Private incident details'));
    }

    public function test_simulated_sms_is_rejected_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(LogicException::class);
        (new LogSmsGateway)->send('09123456789', 'Private incident details');
    }
}
