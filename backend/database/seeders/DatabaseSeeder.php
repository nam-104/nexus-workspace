<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database. Demo data is for development and tests only.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $this->call(DemoDataSeeder::class);
    }
}
