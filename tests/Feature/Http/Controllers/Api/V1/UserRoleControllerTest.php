<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRoleControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_replaces_user_roles(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('nurse');

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['doctor', 'receptionist']])
            ->assertOk()
            ->assertJsonPath('data.roles', ['doctor', 'receptionist']);

        $this->assertSame(['doctor', 'receptionist'], $user->fresh()->getRoleNames()->sort()->values()->all());
    }

    public function test_empty_list_removes_every_role(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('nurse');

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => []])->assertOk();

        $this->assertSame([], $user->fresh()->getRoleNames()->all());
    }

    public function test_new_role_permissions_apply_immediately(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('receptionist');

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['doctor']])->assertOk();

        $this->assertTrue($user->fresh()->can('prescriptions.create'));
        $this->assertFalse($user->fresh()->can('billing.create'));
    }

    public function test_unknown_role_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['wizard']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['roles.0']);
    }

    public function test_missing_roles_key_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->putJson("/api/v1/users/{$user->ulid}/roles", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.roles.0', 'The roles field must be present.');
    }

    public function test_hospital_admin_cannot_grant_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('nurse');

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['super_admin']])->assertForbidden();

        $this->assertFalse($user->fresh()->hasRole('super_admin'));
    }

    public function test_hospital_admin_cannot_demote_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');
        $superAdmin = User::factory()->create()->assignRole('super_admin');

        $this->putJson("/api/v1/users/{$superAdmin->ulid}/roles", ['roles' => ['nurse']])->assertForbidden();

        $this->assertTrue($superAdmin->fresh()->hasRole('super_admin'));
    }

    public function test_changing_own_roles_returns_422(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->putJson("/api/v1/users/{$admin->ulid}/roles", ['roles' => ['doctor']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You cannot change your own roles.');
    }

    public function test_nurse_cannot_assign_roles_403(): void
    {
        $this->actingAsRole('nurse');
        $user = User::factory()->create();

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['doctor']])->assertForbidden();
    }
}
