<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Real sales, customer, plant, and admin data are imported via:
     * php artisan rootstock:migrate-v1
     */
    public function run(): void
    {
        // Intentionally left empty so no dummy records are seeded.
    }
}
