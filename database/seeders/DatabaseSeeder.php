<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Always syncs roles & permissions. Demo logins and test data follow
     * config('seeding.demo_data') (on by default). Every seeder is idempotent,
     * so this runs safely on every deploy.
     */
    public function run(): void
    {
        $this->call([RolePermissionSeeder::class, LabCatalogSeeder::class]);

        if (! config('seeding.demo_data')) {
            return;
        }

        $this->call([
            DemoUserSeeder::class,
            TestDataSeeder::class,
            ClinicSeeder::class,
            AppointmentSeeder::class,
            VisitAndTagSeeder::class,
            RegistrationSeeder::class,
            TriageSeeder::class,
            ConsultationSeeder::class,
            LabOrderSeeder::class,
            DrugCatalogSeeder::class,
            PrescriptionSeeder::class,
        ]);
    }
}
