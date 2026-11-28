<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

/**
 * Permission per lifecycle action. Patient users only ever reach their own appointments.
 */
class AppointmentPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('appointments.view');
    }

    public function view(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.view') || $this->ownsAs($actor, $appointment, 'appointments.view_own');
    }

    public function create(User $actor): bool
    {
        return $actor->can('appointments.create');
    }

    public function update(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.update');
    }

    public function approve(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.approve');
    }

    public function reject(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.approve');
    }

    public function cancel(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.cancel');
    }

    public function reschedule(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.reschedule');
    }

    public function checkIn(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.check_in');
    }

    public function start(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.start');
    }

    public function complete(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.complete');
    }

    public function markNoShow(User $actor, Appointment $appointment): bool
    {
        return $actor->can('appointments.mark_no_show');
    }

    public function cancelOwn(User $actor, Appointment $appointment): bool
    {
        return $this->ownsAs($actor, $appointment, 'appointments.cancel_own');
    }

    public function rescheduleOwn(User $actor, Appointment $appointment): bool
    {
        return $this->ownsAs($actor, $appointment, 'appointments.reschedule_own');
    }

    private function ownsAs(User $actor, Appointment $appointment, string $permission): bool
    {
        return $actor->can($permission) && $appointment->patient?->user_id === $actor->id;
    }
}
