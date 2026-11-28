<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin actions that must leave a dedicated, explainable audit entry.
 */
class AuditTrailOfAdminActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspension_logs_status_change_with_reason_and_no_generic_update(): void
    {
        $admin = $this->actingAsRole('hospital_admin');
        $user = User::factory()->create();

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'suspended', 'reason' => 'Contract ended'])->assertOk();

        $log = AuditLog::query()->where('event', 'status_changed')->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame(['status' => 'active'], $log->old_values);
        $this->assertSame(['status' => 'suspended', 'reason' => 'Contract ended'], $log->new_values);
        $this->assertSame(0, AuditLog::query()->where('event', 'updated')->where('auditable_id', $user->ulid)->count());
    }

    public function test_role_assignment_logs_previous_and_new_roles(): void
    {
        $this->actingAsRole('hospital_admin');
        $user = User::factory()->create()->assignRole('nurse');

        $this->putJson("/api/v1/users/{$user->ulid}/roles", ['roles' => ['receptionist', 'doctor']])->assertOk();

        $log = AuditLog::query()->where('event', 'roles_changed')->sole();
        $this->assertSame(['roles' => ['nurse']], $log->old_values);
        $this->assertSame(['roles' => ['doctor', 'receptionist']], $log->new_values);
        $this->assertSame(['security', 'rbac'], $log->tags);
    }

    public function test_creating_user_logs_creation_and_initial_roles(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/users', [
            'name' => 'New Nurse', 'email' => 'new.nurse@gurunanak.test',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'roles' => ['nurse'],
        ])->assertCreated();

        $user = User::query()->where('email', 'new.nurse@gurunanak.test')->firstOrFail();
        $events = AuditLog::query()->where('auditable_id', $user->ulid)->orderBy('id')->pluck('event')->map->value->all();
        $this->assertSame(['created', 'roles_changed'], $events);
    }

    public function test_role_permission_change_logs_role_as_subject(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/roles/lab_technician/permissions', ['permissions' => ['patients.view']])->assertOk();

        $log = AuditLog::query()->where('event', 'permissions_changed')->sole();
        $this->assertSame('role', $log->auditable_type);
        $this->assertSame('lab_technician', $log->auditable_id);
        $this->assertSame(['lab_orders.record_results', 'lab_orders.update', 'lab_orders.view', 'patients.view', 'tags.scan'], $log->old_values['permissions']);
        $this->assertSame(['patients.view'], $log->new_values['permissions']);
    }

    public function test_refused_action_writes_no_audit_entry(): void
    {
        $this->actingAsRole('doctor');
        $user = User::factory()->create();
        $before = AuditLog::count();

        $this->patchJson("/api/v1/users/{$user->ulid}/status", ['status' => 'suspended'])->assertForbidden();

        $this->assertSame($before, AuditLog::count());
    }
}
