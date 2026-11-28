<?php

namespace Tests\Feature\Http\Controllers\Api\V1\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Secret123';

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create(['password' => Hash::make(self::PASSWORD), ...$attributes]);
    }

    public function test_valid_credentials_return_token_profile_and_permissions(): void
    {
        $user = $this->makeUser(['email' => 'doctor@example.com']);
        $role = Role::create(['name' => 'doctor', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::create(['name' => 'patients.view', 'guard_name' => 'web']));
        $user->assignRole($role);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'doctor@example.com',
            'password' => self::PASSWORD,
            'device_name' => 'iPhone 16',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->ulid)
            ->assertJsonPath('data.user.email', 'doctor@example.com')
            ->assertJsonPath('data.roles', ['doctor'])
            ->assertJsonPath('data.permissions', ['patients.view'])
            ->assertJsonMissingPath('data.user.password');

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id, 'name' => 'iPhone 16']);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_issued_token_authenticates_subsequent_requests(): void
    {
        $this->makeUser(['email' => 'nurse@example.com']);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'nurse@example.com',
            'password' => self::PASSWORD,
            'device_name' => 'web',
        ])->json('data.token');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'nurse@example.com');
    }

    public function test_wrong_password_returns_422_without_issuing_token(): void
    {
        $this->makeUser(['email' => 'doctor@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'doctor@example.com',
            'password' => 'wrong-password',
            'device_name' => 'web',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unknown_email_returns_same_422_as_wrong_password(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'nobody@example.com',
            'password' => self::PASSWORD,
            'device_name' => 'web',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    }

    public function test_empty_payload_returns_422_for_every_required_field(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'The email field is required.')
            ->assertJsonPath('errors.password.0', 'The password field is required.')
            ->assertJsonPath('errors.device_name.0', 'The device name field is required.');
    }

    public function test_suspended_user_is_refused_with_403(): void
    {
        $this->makeUser(['email' => 'gone@example.com', 'status' => 'suspended']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'gone@example.com',
            'password' => self::PASSWORD,
            'device_name' => 'web',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Your account is suspended. Contact the hospital administrator.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_soft_deleted_user_cannot_log_in(): void
    {
        $this->makeUser(['email' => 'deleted@example.com'])->delete();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'deleted@example.com',
            'password' => self::PASSWORD,
            'device_name' => 'web',
        ])->assertUnprocessable();
    }

    public function test_login_is_rate_limited_after_five_attempts_with_429(): void
    {
        $payload = ['email' => 'doctor@example.com', 'password' => 'nope', 'device_name' => 'web'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', $payload)->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', $payload)
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many requests. Please slow down.');
    }

    public function test_me_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_me_returns_401_with_invalid_token(): void
    {
        $this->withToken('1|not-a-real-token')->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = $this->makeUser();
        $phoneToken = $user->createToken('phone')->plainTextToken;
        $user->createToken('laptop');

        $this->withToken($phoneToken)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(['laptop'], $user->tokens()->pluck('name')->all());
    }

    public function test_revoked_token_returns_401(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('phone')->plainTextToken;
        $user->createToken('laptop');

        $this->withToken($token)->postJson('/api/v1/auth/logout-all')->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_change_password_updates_hash_and_revokes_other_devices(): void
    {
        $user = $this->makeUser();
        $current = $user->createToken('phone');
        $user->createToken('laptop');

        $this->withToken($current->plainTextToken)->postJson('/api/v1/auth/change-password', [
            'current_password' => self::PASSWORD,
            'password' => 'NewSecret456',
            'password_confirmation' => 'NewSecret456',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewSecret456', $user->fresh()->password));
        $this->assertSame([$current->accessToken->id], $user->tokens()->pluck('id')->all());
    }

    public function test_change_password_rejects_wrong_current_password_with_422(): void
    {
        Sanctum::actingAs($user = $this->makeUser());

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'not-it',
            'password' => 'NewSecret456',
            'password_confirmation' => 'NewSecret456',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'The password is incorrect.');

        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
    }

    public function test_change_password_rejects_weak_password_with_422(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => self::PASSWORD,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_change_password_rejects_unconfirmed_password_with_422(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => self::PASSWORD,
            'password' => 'NewSecret456',
            'password_confirmation' => 'Different789',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'The password field confirmation does not match.');
    }

    public function test_expired_token_returns_401(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('phone', ['*'], now()->subMinute());

        $this->assertInstanceOf(PersonalAccessToken::class, $token->accessToken);
        $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
}
