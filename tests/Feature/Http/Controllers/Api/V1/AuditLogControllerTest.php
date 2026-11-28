<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditLogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutAuditAccess(): array
    {
        return [
            'doctor' => ['doctor'],
            'receptionist' => ['receptionist'],
            'accountant' => ['accountant'],
            'patient' => ['patient'],
        ];
    }

    #[DataProvider('rolesWithoutAuditAccess')]
    public function test_index_returns_403_for_roles_without_audit_logs_view(string $role): void
    {
        $this->actingAsRole($role);

        $this->getJson('/api/v1/audit-logs')->assertForbidden();
    }

    public function test_index_returns_newest_first_with_actor_and_subject(): void
    {
        User::withoutAuditing(fn () => $this->actingAsRole('hospital_admin'));
        $actor = User::withoutAuditing(fn () => User::factory()->create(['name' => 'Dr. Actor'])->assignRole('doctor'));
        $this->travelTo(now()->subDay());
        AuditLog::factory()->by($actor)->create(['event' => AuditEvent::Created]);
        $this->travelBack();
        $newest = AuditLog::factory()->by($actor)->create(['event' => AuditEvent::Updated, 'auditable_id' => 'SUBJECT1']);

        $this->getJson('/api/v1/audit-logs?event=created,updated')
            ->assertOk()
            ->assertJsonPath('data.0.id', $newest->ulid)
            ->assertJsonPath('data.0.actor.id', $actor->ulid)
            ->assertJsonPath('data.0.actor.name', 'Dr. Actor')
            ->assertJsonPath('data.0.actor.roles', ['doctor'])
            ->assertJsonPath('data.0.subject', ['type' => 'user', 'id' => 'SUBJECT1'])
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonMissingPath('data.0.user_id');
    }

    public function test_index_filters_by_actor_ulid(): void
    {
        $this->actingAsRole('hospital_admin');
        $actor = User::withoutAuditing(fn () => User::factory()->create());
        $mine = AuditLog::factory()->by($actor)->create();
        AuditLog::factory()->create();

        $this->getJson("/api/v1/audit-logs?user_id={$actor->ulid}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->ulid);
    }

    public function test_index_filter_by_unknown_actor_returns_nothing(): void
    {
        $this->actingAsRole('hospital_admin');
        AuditLog::factory()->create();

        $this->getJson('/api/v1/audit-logs?user_id=01JDQ5W8M3X1Y7Z2K9P4R6T0VB')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_index_filters_by_subject_for_a_record_history(): void
    {
        $this->actingAsRole('hospital_admin');
        $target = AuditLog::factory()->create(['auditable_type' => 'user', 'auditable_id' => 'PATIENT-ULID']);
        AuditLog::factory()->create(['auditable_type' => 'user', 'auditable_id' => 'OTHER']);

        $this->getJson('/api/v1/audit-logs?subject_type=user&subject_id=PATIENT-ULID')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->ulid);
    }

    public function test_index_filters_by_tag_request_id_and_date_range(): void
    {
        $this->actingAsRole('hospital_admin');
        $this->travelTo('2026-11-01 10:00:00');
        AuditLog::factory()->create(['tags' => ['security'], 'request_id' => 'REQ-OLD']);
        $this->travelTo('2026-11-20 10:00:00');
        $match = AuditLog::factory()->create(['tags' => ['security'], 'request_id' => 'REQ-NEW']);
        AuditLog::factory()->create(['tags' => ['rbac'], 'request_id' => 'REQ-NEW']);

        $this->getJson('/api/v1/audit-logs?tag=security&from=2026-11-15&to=2026-11-20')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->ulid);

        $this->getJson('/api/v1/audit-logs?request_id=REQ-NEW')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_index_rejects_unknown_event_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/audit-logs?event=hacked')
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['event.0' => ['The selected event.0 is invalid.']]);
    }

    public function test_index_rejects_subject_type_outside_morph_map_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/audit-logs?subject_type=App%5CModels%5CUser&subject_id=1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subject_type']);
    }

    public function test_index_rejects_to_before_from_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/audit-logs?from=2026-11-20&to=2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_show_returns_entry_by_ulid(): void
    {
        $this->actingAsRole('hospital_admin');
        $log = AuditLog::factory()->create(['new_values' => ['name' => 'Seen']]);

        $this->getJson("/api/v1/audit-logs/{$log->ulid}")
            ->assertOk()
            ->assertJsonPath('data.id', $log->ulid)
            ->assertJsonPath('data.new_values', ['name' => 'Seen']);
    }

    public function test_show_unknown_ulid_returns_404(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/audit-logs/01JDQ5W8M3X1Y7Z2K9P4R6T0VB')->assertNotFound();
    }

    public function test_show_returns_403_for_doctor(): void
    {
        $this->actingAsRole('doctor');
        $log = AuditLog::factory()->create();

        $this->getJson("/api/v1/audit-logs/{$log->ulid}")->assertForbidden();
    }

    public function test_audit_logs_cannot_be_deleted_or_edited_through_the_api(): void
    {
        $this->actingAsRole('super_admin');
        $log = AuditLog::factory()->create();

        $this->deleteJson("/api/v1/audit-logs/{$log->ulid}")->assertStatus(405);
        $this->putJson("/api/v1/audit-logs/{$log->ulid}", ['event' => 'login'])->assertStatus(405);
        $this->postJson('/api/v1/audit-logs', [])->assertStatus(405);

        $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
    }
}
