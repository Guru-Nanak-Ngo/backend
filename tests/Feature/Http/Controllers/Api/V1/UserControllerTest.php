<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return [
            'name' => 'Dr. Harpreet Singh',
            'email' => 'harpreet@gurunanak.test',
            'phone' => '+919811111111',
            'employee_no' => 'EMP-0100',
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'roles' => ['doctor'],
            ...$overrides,
        ];
    }

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/users')->assertUnauthorized();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutUserAccess(): array
    {
        return [
            'doctor' => ['doctor'],
            'nurse' => ['nurse'],
            'receptionist' => ['receptionist'],
            'patient' => ['patient'],
        ];
    }

    #[DataProvider('rolesWithoutUserAccess')]
    public function test_index_returns_403_for_roles_without_users_view(string $role): void
    {
        $this->actingAsRole($role);

        $this->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to perform this action.');
    }

    public function test_index_paginates_users_with_roles(): void
    {
        $this->actingAsRole('hospital_admin');
        User::factory()->count(3)->create();

        $this->getJson('/api/v1/users?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.total', 4)
            ->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonStructure(['data' => [['id', 'name', 'email', 'status', 'roles']]]);
    }

    public function test_index_filters_by_search_role_and_status(): void
    {
        $this->actingAsRole('hospital_admin', ['name' => 'Admin Person']);
        $target = User::factory()->suspended()->create(['name' => 'Gurpreet Nurse'])->assignRole('nurse');
        User::factory()->create(['name' => 'Gurpreet Active'])->assignRole('nurse');
        User::factory()->suspended()->create(['name' => 'Gurpreet Doctor'])->assignRole('doctor');

        $this->getJson('/api/v1/users?search=gurpreet&role=nurse&status=suspended')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->ulid);
    }

    public function test_index_search_treats_wildcards_literally(): void
    {
        $this->actingAsRole('hospital_admin', ['name' => 'Admin']);
        User::factory()->create(['name' => 'Plain Name']);

        $this->getJson('/api/v1/users?search=%25')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_index_sorts_by_whitelisted_column(): void
    {
        $this->actingAsRole('hospital_admin', ['name' => 'Mohan']);
        User::factory()->create(['name' => 'Arjun']);
        User::factory()->create(['name' => 'Zoya']);

        $this->getJson('/api/v1/users?sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Arjun')
            ->assertJsonPath('data.2.name', 'Zoya');
    }

    public function test_index_rejects_unknown_sort_column_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/users?sort=password;drop table users')
            ->assertUnprocessable()
            ->assertJsonPath('errors.sort.0', 'The selected sort is invalid.');
    }

    public function test_index_rejects_per_page_above_100_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/users?per_page=500')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    }

    public function test_store_creates_user_with_roles_and_returns_201(): void
    {
        $this->actingAsRole('hospital_admin');

        $response = $this->postJson('/api/v1/users', $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('data.email', 'harpreet@gurunanak.test')
            ->assertJsonPath('data.roles', ['doctor'])
            ->assertJsonPath('data.status', 'active')
            ->assertJsonMissingPath('data.password');

        $user = User::query()->where('email', 'harpreet@gurunanak.test')->firstOrFail();
        $this->assertSame($response->json('data.id'), $user->ulid);
        $this->assertTrue($user->hasRole('doctor'));
    }

    public function test_store_with_empty_payload_returns_422_for_required_fields(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/users', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'The name field is required.')
            ->assertJsonPath('errors.email.0', 'The email field is required.')
            ->assertJsonPath('errors.password.0', 'The password field is required.')
            ->assertJsonPath('errors.roles.0', 'The roles field is required.');
    }

    public function test_store_rejects_duplicate_email_with_422(): void
    {
        $this->actingAsRole('hospital_admin');
        User::factory()->create(['email' => 'harpreet@gurunanak.test']);

        $this->postJson('/api/v1/users', $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'The email has already been taken.');
    }

    public function test_store_rejects_unknown_role_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/users', $this->validPayload(['roles' => ['wizard']]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['roles.0' => ['The selected roles.0 is invalid.']]);
    }

    public function test_store_ignores_unexpected_attributes(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/users', $this->validPayload(['last_login_ip' => '6.6.6.6', 'ulid' => 'forged']))
            ->assertCreated();

        $user = User::query()->where('email', 'harpreet@gurunanak.test')->firstOrFail();
        $this->assertNull($user->last_login_ip);
        $this->assertNotSame('forged', $user->ulid);
    }

    public function test_hospital_admin_cannot_create_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/users', $this->validPayload(['roles' => ['super_admin']]))->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'harpreet@gurunanak.test']);
    }

    public function test_super_admin_can_create_super_admin(): void
    {
        $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/users', $this->validPayload(['roles' => ['super_admin']]))
            ->assertCreated()
            ->assertJsonPath('data.roles', ['super_admin']);
    }

    public function test_show_returns_user_by_ulid(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('nurse');

        $this->getJson("/api/v1/users/{$user->ulid}")
            ->assertOk()
            ->assertJsonPath('data.id', $user->ulid)
            ->assertJsonPath('data.roles', ['nurse']);
    }

    public function test_show_by_numeric_id_returns_404(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->getJson("/api/v1/users/{$user->id}")->assertNotFound();
    }

    public function test_update_changes_profile_fields(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create(['phone' => '+910000000000']);

        $this->putJson("/api/v1/users/{$user->ulid}", ['name' => 'Renamed', 'phone' => '+919999999999'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Renamed', 'phone' => '+919999999999']);
    }

    public function test_update_cannot_change_status_through_profile_endpoint(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->putJson("/api/v1/users/{$user->ulid}", ['status' => 'suspended'])->assertOk();

        $this->assertTrue($user->fresh()->isActive());
    }

    public function test_update_password_revokes_target_tokens(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();
        $user->createToken('phone');

        $this->putJson("/api/v1/users/{$user->ulid}", [
            'password' => 'Reset1234',
            'password_confirmation' => 'Reset1234',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_update_rejects_email_taken_by_another_user_with_422(): void
    {
        $this->actingAsRole('hospital_admin');
        User::factory()->create(['email' => 'taken@gurunanak.test']);
        $user = User::factory()->create();

        $this->putJson("/api/v1/users/{$user->ulid}", ['email' => 'taken@gurunanak.test'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'The email has already been taken.');
    }

    public function test_hospital_admin_cannot_update_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');
        $superAdmin = User::factory()->create(['name' => 'Root'])->assignRole('super_admin');

        $this->putJson("/api/v1/users/{$superAdmin->ulid}", ['name' => 'Hacked'])->assertForbidden();

        $this->assertSame('Root', $superAdmin->fresh()->name);
    }

    public function test_destroy_soft_deletes_user_and_revokes_tokens(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();
        $user->createToken('phone');

        $this->deleteJson("/api/v1/users/{$user->ulid}")->assertOk()->assertJsonPath('message', 'User deleted.');

        $this->assertSoftDeleted($user);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_destroy_own_account_returns_422(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->deleteJson("/api/v1/users/{$admin->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You cannot delete your own account.');

        $this->assertNotSoftDeleted($admin);
    }

    public function test_hospital_admin_cannot_delete_super_admin_403(): void
    {
        $this->actingAsRole('hospital_admin');
        $superAdmin = User::factory()->create()->assignRole('super_admin');

        $this->deleteJson("/api/v1/users/{$superAdmin->ulid}")->assertForbidden();

        $this->assertNotSoftDeleted($superAdmin);
    }
}
