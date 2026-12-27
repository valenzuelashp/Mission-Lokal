<?php

namespace Tests\Feature;

use Database\Seeders\ComprehensiveSystemSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SuperAdminSeeder;
use LogicException;
use Tests\TestCase;

class ProductionSeedGuardTest extends TestCase
{
    public function test_seeders_mark_fixed_local_credentials_for_password_change(): void
    {
        $superAdminSeeder = file_get_contents(database_path('seeders/SuperAdminSeeder.php'));
        $comprehensiveSeeder = file_get_contents(database_path('seeders/ComprehensiveSystemSeeder.php'));

        $this->assertIsString($superAdminSeeder);
        $this->assertIsString($comprehensiveSeeder);
        $this->assertStringContainsString("'must_change_password' => true", $superAdminSeeder);
        $this->assertSame(4, substr_count($comprehensiveSeeder, "'must_change_password' => true"));
    }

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
