<?php

namespace App\Policies;

use App\Models\Consultation;
use App\Models\User;

/**
 * Only the doctor running the consultation can record, edit or sign it.
 */
class ConsultationPolicy
{
    public function view(User $actor, Consultation $consultation): bool
    {
        return $actor->can('consultations.view');
    }

    public function conduct(User $actor, Consultation $consultation): bool
    {
        return $actor->can('consultations.conduct') && $consultation->isConductedBy($actor);
    }

    public function sign(User $actor, Consultation $consultation): bool
    {
        return $actor->can('consultations.sign') && $consultation->isConductedBy($actor);
    }
}
