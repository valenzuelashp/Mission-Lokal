<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductionPreflight extends Command
{
    protected $signature = 'app:production-preflight';

    protected $description = 'Validate required production environment settings.';

    public function handle(): int
    {
        if (! app()->environment('production')) {
            $this->warn('This preflight is intended for production. Current environment: '.app()->environment());

            return self::FAILURE;
        }

        $failures = [];

        if (config('app.debug')) {
            $failures[] = 'APP_DEBUG must be false.';
        }
        if (! config('app.key')) {
            $failures[] = 'APP_KEY must be configured.';
        }
        if (config('services.sms.driver', 'log') !== 'iprog') {
            $failures[] = 'SMS_DRIVER must use the iprog provider.';
        }
        if (blank(config('services.sms.iprog.api_token'))) {
            $failures[] = 'IPROG_API_TOKEN must be configured.';
        }
        if (config('mail.default') === 'log') {
            $failures[] = 'MAIL_MAILER must not be log.';
        }
        if (! Schema::hasTable('jobs')) {
            $failures[] = 'Database queue table jobs is missing.';
        }
        if (! Schema::hasTable('failed_jobs')) {
            $failures[] = 'Failed-job table is missing.';
        }
        try {
            DB::select('select 1');
        } catch (\Throwable $exception) {
            $failures[] = 'Database connectivity check failed.';
        }

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error($failure);
            }
            return self::FAILURE;
        }

        $this->info('Production preflight passed.');
        return self::SUCCESS;
    }
}
