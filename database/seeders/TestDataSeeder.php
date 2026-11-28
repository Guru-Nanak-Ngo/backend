<?php

namespace Database\Seeders;

use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Bulk, realistic-looking data for local development and QA.
 * Skipped when SEED_DEMO_DATA=false. Idempotent. Extend it as each hospital module lands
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

    /**
     * Patients with a patient-app account (user + linked patient record).
     */
    public const PATIENTS = 100;

    /**
     * Patients registered at the front desk without an account.
     */
    public const WALK_IN_PATIENTS = 80;

    public const PUBLIC_PATIENTS = 20;

    public const SUSPENDED_STAFF_PER_ROLE = 1;

    public function run(): void
    {
        if (! config('seeding.demo_data')) {
            return;
        }

        if ($this->alreadySeeded()) {
            return;
        }

        User::withoutAuditing(fn () => Patient::withoutAuditing(fn () => $this->createUsers()));
    }

    /**
     * Factory users have example.* emails; their presence means this ran before.
     */
    private function alreadySeeded(): bool
    {
        return User::withTrashed()->where('email', 'like', '%@example.%')->exists();
    }

    private function createUsers(): void
    {
        foreach (self::STAFF_PER_ROLE as $role => $count) {
            User::factory()->count($count)->staff()->withRole($role)->create();

            User::factory()->count(self::SUSPENDED_STAFF_PER_ROLE)->staff()->suspended()->withRole($role)->create();
        }

        User::factory()->count(self::PATIENTS)->withRole('patient')->create()
            ->each(fn (User $user) => Patient::factory()->forUser($user)->create(['first_name' => strtok($user->name, ' ')]));

        Patient::factory()->count(self::WALK_IN_PATIENTS)->create();
        Patient::factory()->count(self::PUBLIC_PATIENTS)->fromPublicBooking()->create();

        User::factory()->count(3)->staff()->withRole('nurse')->create()->each->delete();
    }
}
