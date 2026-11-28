<?php

namespace Tests\Feature\Database;

use App\Models\Patient;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_one_demo_user_per_role(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(9, User::query()->where('email', 'like', '%@gurunanak.test')->count());
        $this->assertTrue(User::query()->where('email', 'hospital.admin@gurunanak.test')->firstOrFail()->hasRole('hospital_admin'));
        $this->assertTrue(User::query()->where('email', 'lab.technician@gurunanak.test')->firstOrFail()->hasRole('lab_technician'));
    }

    public function test_demo_users_are_seeded_in_production_by_default(): void
    {
        $this->seedRbac();
        $this->app['env'] = 'production';

        $this->runSeederDirectly(DemoUserSeeder::class);

        $this->assertSame(9, User::query()->where('email', 'like', '%@gurunanak.test')->count());
    }

    public function test_demo_patient_has_a_linked_patient_record(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->where('email', 'patient@gurunanak.test')->firstOrFail();
        $this->assertSame(1, Patient::query()->where('user_id', $user->id)->count());
    }

    public function test_seeding_twice_does_not_duplicate_users(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(9, User::query()->where('email', 'like', '%@gurunanak.test')->count());
    }

    public function test_demo_users_are_not_created_when_demo_data_is_disabled(): void
    {
        $this->seedRbac();
        config(['seeding.demo_data' => false]);

        $this->runSeederDirectly(DemoUserSeeder::class);

        $this->assertSame(0, User::count());
    }

    /**
     * Run a seeder without the db:seed command, which refuses to run in
     * production without --force and would make the assertion pass vacuously.
     *
     * @param  class-string<Seeder>  $seeder
     */
    private function runSeederDirectly(string $seeder): void
    {
        $this->app->make($seeder)->setContainer($this->app)->__invoke();
    }
}
