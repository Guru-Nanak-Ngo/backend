<?php

namespace App\Policies;

use App\Models\Practitioner;
use App\Models\User;

class PractitionerPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('departments.view');
    }

    public function view(User $actor, Practitioner $practitioner): bool
    {
        return $actor->can('departments.view');
    }

    public function create(User $actor): bool
    {
        return $actor->can('departments.manage');
    }

    public function update(User $actor, Practitioner $practitioner): bool
    {
        return $actor->can('departments.manage');
    }

    /**
     * Weekly hours and leave: schedule managers for everyone, clinicians for themselves.
     */
    public function manageSchedule(User $actor, Practitioner $practitioner): bool
    {
        return $actor->can('schedules.manage')
            || ($actor->can('schedules.manage_own') && $practitioner->user_id === $actor->id);
    }
}
