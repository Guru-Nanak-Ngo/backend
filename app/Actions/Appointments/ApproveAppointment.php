<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentStateMachine;
use App\Services\Payments\AppointmentPayments;

class ApproveAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine, private AppointmentPayments $payments) {}

    public function handle(Appointment $appointment, User $actor, ?string $note = null): Appointment
    {
        if ($appointment->status !== AppointmentStatus::Pending) {
            throw AppointmentException::rule('Only appointments awaiting approval can be approved.');
        }

        $this->stateMachine->transition($appointment, AppointmentStatus::Approved, AppointmentEvent::Approved, $actor, ActorType::Staff, $note, [
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);

        $this->payments->requestIfDue($appointment, 'approval', $actor, ActorType::Staff);

        return $appointment;
    }
}
