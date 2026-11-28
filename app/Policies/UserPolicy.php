<?php

namespace App\Policies;

use App\Models\User;
use App\Services\RbacMatrix;

/**
 * Staff account management. Super admins bypass this policy via Gate::before.
 * Nobody else may modify a super admin account or hand out the super admin role.
 */
class UserPolicy
{
    public function __construct(private RbacMatrix $matrix) {}

    public function viewAny(User $actor): bool
    {
        return $actor->can('users.view');
    }

    public function view(User $actor, User $target): bool
    {
        return $actor->can('users.view');
    }

    public function create(User $actor): bool
    {
        return $actor->can('users.create');
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->can('users.update') && ! $this->isSuperAdmin($target);
    }

    public function delete(User $actor, User $target): bool
    {
        return $actor->can('users.delete') && ! $this->isSuperAdmin($target);
    }

    public function updateStatus(User $actor, User $target): bool
    {
        return $actor->can('users.suspend') && ! $this->isSuperAdmin($target);
    }

    /**
     * @param  list<string>  $roles  role names that would be assigned
     */
    public function assignRoles(User $actor, ?User $target = null, array $roles = []): bool
    {
        return $actor->can('users.assign_roles')
            && ($target === null || ! $this->isSuperAdmin($target))
            && ! in_array($this->matrix->superAdminRole(), $roles, true);
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->hasRole($this->matrix->superAdminRole());
    }
}
