<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reads the role/permission matrix from config/rbac.php and syncs it to the database.
 */
class RbacMatrix
{
    public function guard(): string
    {
        return config('rbac.guard', 'web');
    }

    public function superAdminRole(): string
    {
        return config('rbac.super_admin_role', 'super_admin');
    }

    /**
     * @return array<string, list<string>>
     */
    public function modules(): array
    {
        return config('rbac.modules', []);
    }

    /**
     * Every permission name defined by the matrix, e.g. "patients.view".
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        $permissions = [];

        foreach ($this->modules() as $module => $actions) {
            foreach ($actions as $action) {
                $permissions[] = "{$module}.{$action}";
            }
        }

        return $permissions;
    }

    /**
     * @return array<string, array{label: string, description: string, permissions: list<string>}>
     */
    public function roles(): array
    {
        return config('rbac.roles', []);
    }

    public function isSystemRole(string $role): bool
    {
        return array_key_exists($role, $this->roles());
    }

    /**
     * Expand a role's permission patterns ("*", "module.*", "*.action") to concrete names.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public function expand(array $patterns): array
    {
        $all = $this->permissions();
        $expanded = [];

        foreach ($patterns as $pattern) {
            $matches = array_values(array_filter($all, fn (string $permission): bool => $this->matches($pattern, $permission)));

            if ($matches === []) {
                throw new InvalidArgumentException("RBAC pattern [{$pattern}] matches no permission defined in config/rbac.php.");
            }

            array_push($expanded, ...$matches);
        }

        $expanded = array_values(array_unique($expanded));
        sort($expanded);

        return $expanded;
    }

    /**
     * @return list<string>
     */
    public function permissionsFor(string $role): array
    {
        return $this->expand($this->roles()[$role]['permissions'] ?? []);
    }

    /**
     * Make the database match the config. Idempotent.
     *
     * @return array{permissions_created: int, permissions_deleted: int, roles_synced: int}
     */
    public function sync(): array
    {
        $guard = $this->guard();
        $defined = $this->permissions();

        $result = DB::transaction(function () use ($guard, $defined): array {
            $existing = Permission::query()->where('guard_name', $guard)->pluck('name')->all();

            $toCreate = array_diff($defined, $existing);
            foreach ($toCreate as $name) {
                Permission::query()->create(['name' => $name, 'guard_name' => $guard]);
            }

            $stale = array_diff($existing, $defined);
            if ($stale !== []) {
                Permission::query()->where('guard_name', $guard)->whereIn('name', $stale)->get()->each->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            foreach ($this->roles() as $name => $definition) {
                $role = Role::findOrCreate($name, $guard);
                $role->syncPermissions($this->expand($definition['permissions']));
            }

            return [
                'permissions_created' => count($toCreate),
                'permissions_deleted' => count($stale),
                'roles_synced' => count($this->roles()),
            ];
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $result;
    }

    private function matches(string $pattern, string $permission): bool
    {
        if ($pattern === '*') {
            return true;
        }

        [$patternModule, $patternAction] = array_pad(explode('.', $pattern, 2), 2, '');
        [$module, $action] = explode('.', $permission, 2);

        return ($patternModule === '*' || $patternModule === $module)
            && ($patternAction === '*' || $patternAction === $action);
    }
}
