<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

/**
 * Staff use the module-wide permissions; patient users only reach their own record.
 */
class PatientPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('patients.view');
    }

    public function view(User $actor, Patient $patient): bool
    {
        return $actor->can('patients.view')
            || ($actor->can('patients.view_own') && $patient->isOwnedBy($actor));
    }

    public function create(User $actor): bool
    {
        return $actor->can('patients.create');
    }

    public function update(User $actor, Patient $patient): bool
    {
        return $actor->can('patients.update');
    }

    public function updateOwn(User $actor, Patient $patient): bool
    {
        return $actor->can('patients.update_own') && $patient->isOwnedBy($actor);
    }

    public function delete(User $actor, Patient $patient): bool
    {
        return $actor->can('patients.delete');
    }
}
