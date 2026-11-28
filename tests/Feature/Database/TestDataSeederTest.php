<?php

namespace Tests\Feature\Database;

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_staff_for_every_role_including_suspended_accounts(): void
    {
        $this->seedRbac();

        $this->seed(TestDataSeeder::class);

        $this->assertSame(16, User::role('doctor')->count());
        $this->assertSame(1, User::role('doctor')->where('status', UserStatus::Suspended)->count());
        $this->assertSame(0, User::role('doctor')->whereNull('employee_no')->count());
    }

    public function test_creates_patients_without_employee_numbers(): void
    {
        $this->seedRbac();

        $this->seed(TestDataSeeder::class);

        $this->assertSame(100, User::role('patient')->count());
        $this->assertSame(0, User::role('patient')->whereNotNull('employee_no')->count());
    }

    public function test_every_patient_user_has_a_linked_patient_record_plus_walk_ins(): void
    {
        $this->seedRbac();

        $this->seed(TestDataSeeder::class);

        $this->assertSame(100, Patient::query()->whereNotNull('user_id')->count());
        $this->assertSame(80, Patient::query()->where('source', 'staff')->whereNull('user_id')->count());
        $this->assertSame(20, Patient::query()->where('source', 'public')->count());
        $this->assertSame(0, AuditLog::count());
    }

    public function test_running_twice_does_not_duplicate_test_data(): void
    {
        $this->seedRbac();

        $this->seed(TestDataSeeder::class);
        $users = User::withTrashed()->count();
        $patients = Patient::count();
        $this->seed(TestDataSeeder::class);

        $this->assertSame($users, User::withTrashed()->count());
        $this->assertSame($patients, Patient::count());
    }

    public function test_creates_soft_deleted_accounts_for_trash_views(): void
    {
        $this->seedRbac();

        $this->seed(TestDataSeeder::class);

        $this->assertSame(3, User::onlyTrashed()->count());
    }

    public function test_does_nothing_when_demo_data_is_disabled(): void
    {
        $this->seedRbac();
        config(['seeding.demo_data' => false]);

        $this->runSeederDirectly(TestDataSeeder::class);

        $this->assertSame(0, User::count());
    }

    public function test_database_seed_only_creates_roles_when_demo_data_is_disabled(): void
    {
        config(['seeding.demo_data' => false]);

        $this->runSeederDirectly(DatabaseSeeder::class);

        $this->assertSame(0, User::count());
        $this->assertDatabaseHas('roles', ['name' => 'doctor']);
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
