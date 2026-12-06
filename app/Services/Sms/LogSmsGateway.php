<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;
use LogicException;

class LogSmsGateway implements SmsGatewayInterface
{
    public function send(string $mobile, string $message): bool
    {
        if (app()->environment('production')) {
            throw new LogicException('The log SMS gateway cannot be used in production.');
        }

        Log::info('SMS delivery simulated; no provider was called.');

        return false;
    }
}