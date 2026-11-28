<?php

namespace Tests;

use App\Models\User;
use App\Services\RbacMatrix;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /**
     * Sync config/rbac.php into the test database.
     */
    protected function seedRbac(): void
    {
        app(RbacMatrix::class)->sync();
    }

    /**
     * Create a user holding the given role (roles are synced first).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function userWithRole(string $role, array $attributes = []): User
    {
        $this->seedRbac();

        return User::factory()->create($attributes)->assignRole($role);
    }

    /**
     * Authenticate a Sanctum request as a new user holding the given role.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function actingAsRole(string $role, array $attributes = []): User
    {
        $user = $this->userWithRole($role, $attributes);
        Sanctum::actingAs($user);

        return $user;
    }
}
