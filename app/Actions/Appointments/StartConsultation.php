<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AppointmentStateMachine;
use App\Services\Consultations\ConsultationSessions;
use App\Services\Settings;

class StartConsultation
{
    public function __construct(private AppointmentStateMachine $stateMachine, private Settings $settings, private ConsultationSessions $sessions) {}

    public function handle(Appointment $appointment, User $actor): Appointment
    {
        if ($this->settings->get('triage.require_before_consultation') && ! self::isTriaged($appointment)) {
            throw AppointmentException::rule('The patient has not been triaged yet. A nurse must record vitals and set the priority first.');
        }

        $this->stateMachine->transition($appointment, AppointmentStatus::InProgress, AppointmentEvent::Started, $actor, ActorType::Staff, null, [
            'started_at' => now(),
        ]);

        $this->sessions->open($appointment, $actor);

        return $appointment;
    }

    public static function isTriaged(Appointment $appointment): bool
    {
        return (bool) Visit::query()->active()->where('patient_id', $appointment->patient_id)->first()?->isTriaged();
    }
}
