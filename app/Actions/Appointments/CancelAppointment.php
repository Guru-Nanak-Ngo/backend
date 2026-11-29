<?php

namespace App\Actions\Appointments;

use App\Actions\Visits\CheckOutVisit;
use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\User;
use App\Models\Visit;
use App\Services\AppointmentStateMachine;
use App\Services\Consultations\ConsultationSessions;

class CancelAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine, private CheckOutVisit $checkOut) {}

    public function handle(Appointment $appointment, ?User $actor, ActorType $actorType, ?string $reason = null): Appointment
    {
        $wasCheckedIn = $appointment->status === AppointmentStatus::CheckedIn;

        $this->stateMachine->transition($appointment, AppointmentStatus::Cancelled, AppointmentEvent::Cancelled, $actor, $actorType, $reason, [
            'cancelled_by' => $actor?->id,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);

        if ($consultation = Consultation::query()->where('appointment_id', $appointment->id)->first()) {
            app(ConsultationSessions::class)->cancel($consultation, $actor);
        }

        if ($wasCheckedIn) {
            $visit = Visit::query()->active()->where('appointment_id', $appointment->id)->first();

            if ($visit && $this->checkOut->canAutoCheckOut($visit)) {
                $this->checkOut->handle($visit, $actor, 'Appointment cancelled after check-in');
            }
        }

        return $appointment;
    }
}
