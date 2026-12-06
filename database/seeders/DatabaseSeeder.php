<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('Sample and demo seeders are disabled in production.');
        }

        $this->call([
            SuperAdminSeeder::class,
            ComprehensiveSystemSeeder::class,
            LibrarySeeder::class,
        ]);
    }
}