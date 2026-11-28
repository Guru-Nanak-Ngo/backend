<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Bulk, realistic-looking data for local development and QA.
 * Never runs in production. Extend it as each hospital module lands
 * (patients, appointments, records, ...).
 *
 *   php artisan db:seed --class=TestDataSeeder
 */
class TestDataSeeder extends Seeder
{
    /**
     * How many accounts to create per role.
     *
     * @var array<string, int>
     */
    public const STAFF_PER_ROLE = [
        'hospital_admin' => 2,
        'doctor' => 15,
        'nurse' => 25,
        'receptionist' => 6,
        'pharmacist' => 4,
        'lab_technician' => 5,
        'accountant' => 3,
    ];

    public const PATIENTS = 100;

    public const SUSPENDED_STAFF_PER_ROLE = 1;

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        User::withoutAuditing(fn () => $this->createUsers());
    }

    private function createUsers(): void
    {
        foreach (self::STAFF_PER_ROLE as $role => $count) {
            User::factory()->count($count)->staff()->withRole($role)->create();

            User::factory()->count(self::SUSPENDED_STAFF_PER_ROLE)->staff()->suspended()->withRole($role)->create();
        }

        User::factory()->count(self::PATIENTS)->withRole('patient')->create();

        User::factory()->count(3)->staff()->withRole('nurse')->create()->each->delete();
    }
}
