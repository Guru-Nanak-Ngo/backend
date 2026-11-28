<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentStateMachine;

class CancelAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine) {}

    public function handle(Appointment $appointment, ?User $actor, ActorType $actorType, ?string $reason = null): Appointment
    {
        return $this->stateMachine->transition($appointment, AppointmentStatus::Cancelled, AppointmentEvent::Cancelled, $actor, $actorType, $reason, [
            'cancelled_by' => $actor?->id,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);
    }
}
