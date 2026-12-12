<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Sample data matching the frontend sample data (branches, roles, staff, menu, orders, back office).
     */
    public function run(): void
    {
        $this->call([
            BranchSeeder::class,
            RolePermissionSeeder::class,
            StaffSeeder::class,
            CatalogSeeder::class,
            SampleOrderSeeder::class,
            BackofficeSeeder::class,
            PastOrderSeeder::class,
        ]);
    }
}
