<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Production only receives roles & permissions. Local/QA also gets the
     * demo login accounts and bulk test data.
     */
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        if (app()->isProduction()) {
            return;
        }

        $this->call([
            DemoUserSeeder::class,
            TestDataSeeder::class,
            ClinicSeeder::class,
            AppointmentSeeder::class,
            VisitAndTagSeeder::class,
        ]);
    }
}
