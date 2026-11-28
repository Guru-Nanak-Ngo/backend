<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_one_demo_user_per_role(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(9, User::count());
        $this->assertTrue(User::query()->where('email', 'hospital.admin@gurunanak.test')->firstOrFail()->hasRole('hospital_admin'));
        $this->assertTrue(User::query()->where('email', 'lab.technician@gurunanak.test')->firstOrFail()->hasRole('lab_technician'));
    }

    public function test_seeding_twice_does_not_duplicate_users(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(9, User::count());
    }

    public function test_demo_users_are_not_created_in_production(): void
    {
        $this->seedRbac();
        $this->app['env'] = 'production';

        $this->seed(DemoUserSeeder::class);

        $this->assertSame(0, User::count());
    }
}
