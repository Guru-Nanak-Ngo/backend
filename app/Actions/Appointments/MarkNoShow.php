<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentStateMachine;

class MarkNoShow
{
    public function __construct(private AppointmentStateMachine $stateMachine) {}

    public function handle(Appointment $appointment, User $actor, ?string $note = null): Appointment
    {
        if ($appointment->status === AppointmentStatus::Approved && $appointment->start_at->isFuture()) {
            throw AppointmentException::rule('Cannot mark as no-show before the appointment time.');
        }

        return $this->stateMachine->transition($appointment, AppointmentStatus::NoShow, AppointmentEvent::NoShow, $actor, ActorType::Staff, $note, [
            'no_show_at' => now(),
        ]);
    }
}
