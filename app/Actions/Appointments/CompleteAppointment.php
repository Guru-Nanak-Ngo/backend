<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentStateMachine;

class CompleteAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine) {}

    public function handle(Appointment $appointment, User $actor, ?string $note = null): Appointment
    {
        return $this->stateMachine->transition($appointment, AppointmentStatus::Completed, AppointmentEvent::Completed, $actor, ActorType::Staff, $note, [
            'completed_at' => now(),
        ]);
    }
}
