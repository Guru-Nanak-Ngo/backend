<?php

namespace Tests\Feature\Listeners;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RecordAuthenticationEventsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create(['email' => 'nurse@gurunanak.test', 'password' => Hash::make('Secret123')]);
    }

    public function test_successful_login_is_logged_with_the_user_as_actor(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nurse@gurunanak.test', 'password' => 'Secret123', 'device_name' => 'web',
        ])->assertOk();

        $log = AuditLog::query()->where('event', 'login')->sole();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($user->ulid, $log->auditable_id);
        $this->assertSame(['auth'], $log->tags);
    }

    public function test_failed_login_logs_attempted_email_but_never_the_password(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nurse@gurunanak.test', 'password' => 'Guessed-Pass-9', 'device_name' => 'web',
        ])->assertUnprocessable();

        $log = AuditLog::query()->where('event', 'login_failed')->sole();
        $this->assertSame(['email' => 'nurse@gurunanak.test'], $log->new_values);
        $this->assertSame($user->ulid, $log->auditable_id);
        $this->assertSame(['auth', 'security'], $log->tags);
        $this->assertStringNotContainsString('Guessed-Pass-9', json_encode($log->getAttributes()));
    }

    public function test_failed_login_for_unknown_email_is_logged_without_subject(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'intruder@example.com', 'password' => 'whatever', 'device_name' => 'web',
        ])->assertUnprocessable();

        $log = AuditLog::query()->where('event', 'login_failed')->sole();
        $this->assertNull($log->auditable_id);
        $this->assertNull($log->user_id);
        $this->assertSame(['email' => 'intruder@example.com'], $log->new_values);
    }

    public function test_login_does_not_log_last_login_bookkeeping_as_an_update(): void
    {
        $this->makeUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nurse@gurunanak.test', 'password' => 'Secret123', 'device_name' => 'web',
        ])->assertOk();

        $this->assertSame(0, AuditLog::query()->where('event', 'updated')->count());
    }

    public function test_logout_is_logged(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('web')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame($user->id, AuditLog::query()->where('event', 'logout')->sole()->user_id);
    }

    public function test_password_change_logs_single_security_event_without_values(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('web')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/change-password', [
            'current_password' => 'Secret123',
            'password' => 'NewSecret456',
            'password_confirmation' => 'NewSecret456',
        ])->assertOk();

        $log = AuditLog::query()->where('event', 'password_changed')->sole();
        $this->assertNull($log->new_values);
        $this->assertSame(['auth', 'security'], $log->tags);
        $this->assertSame(0, AuditLog::query()->where('event', 'updated')->count());
    }
}
