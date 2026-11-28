<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserStatusControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspending_user_revokes_all_tokens(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();
        $user->createToken('phone');
        $user->createToken('laptop');

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'suspended', 'reason' => 'Left hospital'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('message', 'User suspended.');

        $this->assertFalse($user->fresh()->isActive());
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_reactivating_user_sets_status_active(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->suspended()->create();

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'active'])->assertOk();

        $this->assertTrue($user->fresh()->isActive());
    }

    public function test_invalid_status_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'banned'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'The selected status is invalid.');
    }

    public function test_changing_own_status_returns_422(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->patchJson("/api/v1/users/{$admin->ulid}/status", ['status' => 'suspended'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You cannot change the status of your own account.');
    }

    public function test_doctor_cannot_suspend_users_403(): void
    {
        $this->actingAsRole('doctor');
        $user = User::factory()->create();

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'suspended'])->assertForbidden();

        $this->assertTrue($user->fresh()->isActive());
    }

    public function test_hospital_admin_cannot_suspend_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');
        $superAdmin = User::factory()->create()->assignRole('super_admin');

        $this->patchJson("/api/v1/users/{$superAdmin->ulid}/status", ['status' => 'suspended'])->assertForbidden();
    }
}
