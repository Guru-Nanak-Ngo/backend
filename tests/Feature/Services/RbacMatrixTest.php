<?php

namespace Tests\Feature\Services;

use App\Services\RbacMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RbacMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'rbac.modules' => [
                'patients' => ['view', 'create', 'view_own'],
                'billing' => ['view', 'refund'],
            ],
            'rbac.roles' => [
                'super_admin' => ['label' => 'Super', 'description' => '', 'permissions' => ['*']],
                'clerk' => ['label' => 'Clerk', 'description' => '', 'permissions' => ['*.view']],
                'cashier' => ['label' => 'Cashier', 'description' => '', 'permissions' => ['billing.*', 'patients.view']],
            ],
        ]);
    }

    public function test_star_expands_to_every_permission(): void
    {
        $this->assertSame(
            ['billing.refund', 'billing.view', 'patients.create', 'patients.view', 'patients.view_own'],
            app(RbacMatrix::class)->permissionsFor('super_admin'),
        );
    }

    public function test_action_wildcard_matches_exact_action_only(): void
    {
        $this->assertSame(['billing.view', 'patients.view'], app(RbacMatrix::class)->permissionsFor('clerk'));
    }

    public function test_module_wildcard_combines_with_exact_names_without_duplicates(): void
    {
        $this->assertSame(
            ['billing.refund', 'billing.view', 'patients.view'],
            app(RbacMatrix::class)->expand(['billing.*', 'patients.view', 'billing.view']),
        );
    }

    public function test_pattern_matching_nothing_throws_to_catch_typos(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RBAC pattern [patient.view] matches no permission');

        app(RbacMatrix::class)->expand(['patient.view']);
    }

    public function test_sync_creates_roles_and_assigns_expanded_permissions(): void
    {
        $result = app(RbacMatrix::class)->sync();

        $this->assertSame(['permissions_created' => 5, 'permissions_deleted' => 0, 'roles_synced' => 3], $result);
        $this->assertSame(
            ['billing.refund', 'billing.view', 'patients.view'],
            Role::findByName('cashier')->permissions->pluck('name')->sort()->values()->all(),
        );
    }

    public function test_sync_is_idempotent(): void
    {
        app(RbacMatrix::class)->sync();
        $second = app(RbacMatrix::class)->sync();

        $this->assertSame(0, $second['permissions_created']);
        $this->assertSame(5, Permission::count());
        $this->assertSame(3, Role::count());
    }

    public function test_sync_removes_permissions_no_longer_in_config(): void
    {
        app(RbacMatrix::class)->sync();
        config(['rbac.modules.billing' => ['view']]);

        $result = app(RbacMatrix::class)->sync();

        $this->assertSame(1, $result['permissions_deleted']);
        $this->assertDatabaseMissing('permissions', ['name' => 'billing.refund']);
    }

    public function test_sync_restores_system_role_permissions_edited_at_runtime(): void
    {
        app(RbacMatrix::class)->sync();
        Role::findByName('clerk')->syncPermissions(['billing.refund']);

        app(RbacMatrix::class)->sync();

        $this->assertSame(['billing.view', 'patients.view'], Role::findByName('clerk')->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_sync_keeps_custom_roles_not_in_config(): void
    {
        app(RbacMatrix::class)->sync();
        Role::create(['name' => 'volunteer', 'guard_name' => 'web']);

        app(RbacMatrix::class)->sync();

        $this->assertDatabaseHas('roles', ['name' => 'volunteer']);
    }

    public function test_artisan_command_syncs_matrix(): void
    {
        $this->artisan('rbac:sync')
            ->expectsOutputToContain('RBAC synced: 3 roles, 5 permissions created, 0 stale permissions removed.')
            ->assertSuccessful();
    }
}
