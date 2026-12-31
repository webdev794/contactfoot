<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use App\Services\DemoDates;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Local test logins and demo data only (listed in README.md). Never seed these on the live site.
        if (! DemoDates::allowed()) {
            $this->command?->warn('Skipping test users and demo data in production.');

            return;
        }

        $this->call(DemoSeeder::class);
        // "Found on the web" offers (decisions.md 2026-12-31): two examples, once (its own marker).
        $this->call(WebOfferExamplesSeeder::class);
    }
}
