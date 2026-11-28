<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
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
     * Writes the permission tables in bulk (one cache flush at the end) instead of
     * going through spatie's per-role sync, which rebuilds its cache every time.
     *
     * @return array{permissions_created: int, permissions_deleted: int, roles_synced: int}
     */
    public function sync(): array
    {
        $guard = $this->guard();
        $defined = $this->permissions();
        $tables = config('permission.table_names');
        $now = now();

        $result = DB::transaction(function () use ($guard, $defined, $tables, $now): array {
            $existing = DB::table($tables['permissions'])->where('guard_name', $guard)->pluck('id', 'name');

            $toCreate = array_values(array_diff($defined, $existing->keys()->all()));
            DB::table($tables['permissions'])->insert(array_map(fn (string $name) => [
                'name' => $name, 'guard_name' => $guard, 'created_at' => $now, 'updated_at' => $now,
            ], $toCreate));

            $stale = $existing->except($defined);
            if ($stale->isNotEmpty()) {
                DB::table($tables['role_has_permissions'])->whereIn('permission_id', $stale->values())->delete();
                DB::table($tables['model_has_permissions'])->whereIn('permission_id', $stale->values())->delete();
                DB::table($tables['permissions'])->whereIn('id', $stale->values())->delete();
            }

            $permissionIds = DB::table($tables['permissions'])->where('guard_name', $guard)->pluck('id', 'name');

            $roleNames = array_keys($this->roles());
            $existingRoles = DB::table($tables['roles'])->where('guard_name', $guard)->whereIn('name', $roleNames)->pluck('id', 'name');
            DB::table($tables['roles'])->insert(array_map(fn (string $name) => [
                'name' => $name, 'guard_name' => $guard, 'created_at' => $now, 'updated_at' => $now,
            ], array_values(array_diff($roleNames, $existingRoles->keys()->all()))));
            $roleIds = DB::table($tables['roles'])->where('guard_name', $guard)->whereIn('name', $roleNames)->pluck('id', 'name');

            DB::table($tables['role_has_permissions'])->whereIn('role_id', $roleIds->values())->delete();

            $pivot = [];
            foreach ($this->roles() as $name => $definition) {
                foreach ($this->expand($definition['permissions']) as $permission) {
                    $pivot[] = ['role_id' => $roleIds[$name], 'permission_id' => $permissionIds[$permission]];
                }
            }

            foreach (array_chunk($pivot, 500) as $chunk) {
                DB::table($tables['role_has_permissions'])->insert($chunk);
            }

            return [
                'permissions_created' => count($toCreate),
                'permissions_deleted' => $stale->count(),
                'roles_synced' => count($roleNames),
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
