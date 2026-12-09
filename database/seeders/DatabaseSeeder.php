<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PlatformSeeder::class);
        // No demo tenants, no demo transactions: production dashboards must
        // show real data only. Super Admin is created via env / artisan command.
    }
}
