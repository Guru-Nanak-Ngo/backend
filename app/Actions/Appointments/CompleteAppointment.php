<?php

namespace App\Actions\Appointments;

use App\Actions\Visits\CheckOutVisit;
use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\HospitalVisitType;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\User;
use App\Models\Visit;
use App\Services\AppointmentStateMachine;
use App\Services\Consultations\ConsultationNotes;
use App\Services\Settings;

class CompleteAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine, private CheckOutVisit $checkOut, private Settings $settings) {}

    public function handle(Appointment $appointment, User $actor, ?string $note = null): Appointment
    {
        $this->stateMachine->transition($appointment, AppointmentStatus::Completed, AppointmentEvent::Completed, $actor, ActorType::Staff, $note, [
            'completed_at' => now(),
        ]);

        $consultation = Consultation::query()->where('appointment_id', $appointment->id)->first();

        if ($consultation?->status->isLive()) {
            app(ConsultationNotes::class)->stop($consultation, $actor);
        }

        if ($this->settings->get('visits.auto_checkout_on_completion')) {
            $visit = Visit::query()->active()
                ->where('appointment_id', $appointment->id)
                ->where('type', HospitalVisitType::Outpatient)
                ->first();

            if ($visit && $this->checkOut->canAutoCheckOut($visit)) {
                $this->checkOut->handle($visit, $actor, 'Consultation completed');
            }
        }

        return $appointment;
    }
}
