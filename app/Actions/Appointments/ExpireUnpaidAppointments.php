<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\AppointmentStateMachine;

/**
 * Expires "pay at booking" reservations whose payment window passed.
 * Runs lazily from the API (no scheduler needed) and via `appointments:expire-unpaid`.
 */
class ExpireUnpaidAppointments
{
    public function __construct(private AppointmentStateMachine $stateMachine) {}

    public function handle(?Appointment $only = null): int
    {
        $overdue = Appointment::query()
            ->where('status', AppointmentStatus::PendingPayment)
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<=', now())
            ->when($only, fn ($query) => $query->whereKey($only->id))
            ->get();

        foreach ($overdue as $appointment) {
            $this->stateMachine->transition(
                $appointment,
                AppointmentStatus::Expired,
                AppointmentEvent::Expired,
                null,
                ActorType::System,
                'Payment was not received in time.',
            );
        }

        $only?->refresh();

        return $overdue->count();
    }
}
