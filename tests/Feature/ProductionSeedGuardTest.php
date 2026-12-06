<?php

namespace Tests\Feature;

use Database\Seeders\ComprehensiveSystemSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SuperAdminSeeder;
use LogicException;
use Tests\TestCase;

class ProductionSeedGuardTest extends TestCase
{
    public function test_default_sample_seeders_are_blocked_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(LogicException::class);
        (new DatabaseSeeder)->run();
    }

    public function test_privileged_sample_seeders_cannot_be_run_directly_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(LogicException::class);
        (new SuperAdminSeeder)->run();
    }

    public function test_comprehensive_sample_seeder_cannot_be_run_directly_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(LogicException::class);
        (new ComprehensiveSystemSeeder)->run();
    }
}
