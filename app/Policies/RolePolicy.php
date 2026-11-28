<?php

namespace App\Policies;

use App\Models\User;
use App\Services\RbacMatrix;
use Spatie\Permission\Models\Role;

/**
 * Role administration. Super admins bypass this policy via Gate::before.
 */
class RolePolicy
{
    public function __construct(private RbacMatrix $matrix) {}

    public function viewAny(User $actor): bool
    {
        return $actor->can('roles.view');
    }

    /**
     * A non-super admin may not edit the super admin role, nor grant
     * permissions they do not hold themselves (no privilege escalation).
     *
     * @param  list<string>  $permissions
     */
    public function update(User $actor, Role $role, array $permissions = []): bool
    {
        if (! $actor->can('roles.update') || $role->name === $this->matrix->superAdminRole()) {
            return false;
        }

        $held = $actor->getAllPermissions()->pluck('name')->all();

        return array_diff($permissions, $held) === [];
    }
}
