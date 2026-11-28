<?php

namespace Tests\Feature\Concerns;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditableTest extends TestCase
{
    use RefreshDatabase;

    private function lastLogFor(User $user, string $event): AuditLog
    {
        return AuditLog::query()
            ->where('auditable_type', 'user')
            ->where('auditable_id', $user->ulid)
            ->where('event', $event)
            ->latest('id')
            ->firstOrFail();
    }

    public function test_creating_a_model_logs_attributes_with_password_redacted(): void
    {
        $user = User::factory()->create(['name' => 'Asha Kaur', 'email' => 'asha@gurunanak.test']);

        $log = $this->lastLogFor($user, 'created');

        $this->assertSame('Asha Kaur', $log->new_values['name']);
        $this->assertSame('[redacted]', $log->new_values['password']);
        $this->assertSame('[redacted]', $log->new_values['remember_token']);
        $this->assertArrayNotHasKey('id', $log->new_values);
        $this->assertArrayNotHasKey('created_at', $log->new_values);
        $this->assertNull($log->old_values);
    }

    public function test_updating_logs_only_changed_fields_with_old_and_new_values(): void
    {
        $user = User::factory()->create(['name' => 'Old Name', 'phone' => '+911111111111']);

        $user->update(['name' => 'New Name']);

        $log = $this->lastLogFor($user, 'updated');
        $this->assertSame(['name' => 'Old Name'], $log->old_values);
        $this->assertSame(['name' => 'New Name'], $log->new_values);
    }

    public function test_password_change_is_visible_but_hash_is_never_stored(): void
    {
        $user = User::factory()->create();
        $oldHash = $user->password;

        $user->update(['password' => 'Another123']);

        $log = $this->lastLogFor($user, 'updated');
        $this->assertSame(['password' => '[redacted]'], $log->old_values);
        $this->assertSame(['password' => '[redacted]'], $log->new_values);
        $this->assertStringNotContainsString($oldHash, json_encode($log->getAttributes()));
    }

    public function test_touching_timestamps_only_writes_no_log(): void
    {
        $user = User::factory()->create();
        $this->travel(5)->minutes();

        $user->touch();

        $this->assertSame(0, AuditLog::query()->where('event', 'updated')->count());
    }

    public function test_excluded_attributes_do_not_produce_a_log(): void
    {
        $user = User::factory()->create();

        $user->update(['last_login_at' => now(), 'last_login_ip' => '10.0.0.1']);

        $this->assertSame(0, AuditLog::query()->where('event', 'updated')->count());
    }

    public function test_soft_delete_restore_and_force_delete_are_distinct_events(): void
    {
        $user = User::factory()->create();

        $user->delete();
        $user->restore();
        $user->forceDelete();

        $events = AuditLog::query()->where('auditable_id', $user->ulid)->orderBy('id')->pluck('event')->map->value->all();
        $this->assertSame(['created', 'deleted', 'restored', 'force_deleted'], $events);
    }

    public function test_without_auditing_suppresses_model_logs(): void
    {
        User::withoutAuditing(fn () => User::factory()->count(2)->create());

        $this->assertSame(0, AuditLog::count());
    }

    public function test_without_auditing_restores_logging_after_an_exception(): void
    {
        try {
            User::withoutAuditing(fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        User::factory()->create();

        $this->assertSame(1, AuditLog::count());
    }

    public function test_console_changes_are_tagged_and_have_no_request_data(): void
    {
        $user = User::factory()->create();

        $log = $this->lastLogFor($user, 'created');

        $this->assertSame(['console'], $log->tags);
        $this->assertNull($log->user_id);
        $this->assertNull($log->ip_address);
        $this->assertNull($log->url);
    }

    public function test_api_changes_record_actor_request_id_ip_and_url(): void
    {
        $admin = $this->actingAsRole('hospital_admin', ['name' => 'Admin Kaur']);
        $user = User::factory()->create();

        $response = $this->putJson("/api/v1/users/{$user->ulid}", ['name' => 'Changed'], [
            'X-Request-Id' => 'trace-abc-123',
            'User-Agent' => 'GuruNanakMobile/1.0',
        ])->assertOk();

        $log = $this->lastLogFor($user, 'updated');
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('Admin Kaur', $log->user_name);
        $this->assertSame(['hospital_admin'], $log->user_roles);
        $this->assertSame('trace-abc-123', $log->request_id);
        $this->assertSame($response->headers->get('X-Request-Id'), $log->request_id);
        $this->assertSame('PUT', $log->method);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame('GuruNanakMobile/1.0', $log->user_agent);
        $this->assertStringEndsWith("/api/v1/users/{$user->ulid}", $log->url);
        $this->assertNull($log->tags);
    }
}
