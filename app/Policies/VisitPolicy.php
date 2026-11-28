<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Visit;

class VisitPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('visits.view');
    }

    public function view(User $actor, Visit $visit): bool
    {
        return $actor->can('visits.view');
    }

    public function create(User $actor): bool
    {
        return $actor->can('visits.open');
    }

    public function update(User $actor, Visit $visit): bool
    {
        return $actor->can('visits.update') && $visit->isActive();
    }

    public function checkout(User $actor, Visit $visit): bool
    {
        return $actor->can('visits.checkout');
    }
}
