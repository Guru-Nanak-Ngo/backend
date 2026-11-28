<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_system_roles_with_metadata(): void
    {
        $this->actingAsRole('hospital_admin');

        $response = $this->getJson('/api/v1/roles')->assertOk()->assertJsonCount(10, 'data');

        $doctor = collect($response->json('data'))->firstWhere('name', 'doctor');
        $this->assertSame('Doctor', $doctor['label']);
        $this->assertTrue($doctor['is_system']);
        $this->assertContains('prescriptions.create', $doctor['permissions']);
    }

    public function test_index_returns_403_for_doctor(): void
    {
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/roles')->assertForbidden();
    }

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/roles')->assertUnauthorized();
    }

    public function test_show_returns_role_by_name_with_user_count(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/roles/hospital_admin')
            ->assertOk()
            ->assertJsonPath('data.name', 'hospital_admin')
            ->assertJsonPath('data.users_count', 1);
    }

    public function test_show_unknown_role_returns_404(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/roles/wizard')->assertNotFound();
    }

    public function test_matrix_returns_modules_and_role_permissions(): void
    {
        $this->actingAsRole('hospital_admin');

        $response = $this->getJson('/api/v1/roles/matrix')->assertOk();

        $this->assertContains('dispense', $response->json('data.modules.prescriptions'));
        $pharmacist = collect($response->json('data.roles'))->firstWhere('name', 'pharmacist');
        $this->assertSame('Pharmacist', $pharmacist['label']);
        $this->assertContains('prescriptions.dispense', $pharmacist['permissions']);
    }

    public function test_permissions_endpoint_groups_by_module(): void
    {
        $this->actingAsRole('hospital_admin');

        $response = $this->getJson('/api/v1/permissions')->assertOk();

        $audit = collect($response->json('data'))->firstWhere('module', 'audit_logs');
        $this->assertSame(['audit_logs.view'], $audit['permissions']);
    }

    public function test_update_permissions_replaces_role_permissions(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/roles/nurse/permissions', ['permissions' => ['patients.view', 'appointments.view']])
            ->assertOk()
            ->assertJsonPath('data.permissions', ['appointments.view', 'patients.view']);

        $this->assertSame(['appointments.view', 'patients.view'], Role::findByName('nurse', 'web')->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_update_permissions_rejects_unknown_permission_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/roles/nurse/permissions', ['permissions' => ['patients.fly']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['permissions.0']);
    }

    public function test_hospital_admin_cannot_edit_super_admin_role_403(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/roles/super_admin/permissions', ['permissions' => []])->assertForbidden();

        $this->assertTrue(Role::findByName('super_admin', 'web')->permissions()->exists());
    }

    public function test_hospital_admin_cannot_grant_permission_they_do_not_hold_403(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/roles/receptionist/permissions', ['permissions' => ['prescriptions.create']])
            ->assertForbidden();

        $this->assertFalse(Role::findByName('receptionist', 'web')->hasPermissionTo('prescriptions.create'));
    }

    public function test_super_admin_can_grant_any_permission(): void
    {
        $this->actingAsRole('super_admin');

        $this->putJson('/api/v1/roles/receptionist/permissions', ['permissions' => ['prescriptions.create']])->assertOk();
    }

    public function test_doctor_cannot_update_role_permissions_403(): void
    {
        $this->actingAsRole('doctor');

        $this->putJson('/api/v1/roles/nurse/permissions', ['permissions' => ['patients.view']])->assertForbidden();
    }
}
