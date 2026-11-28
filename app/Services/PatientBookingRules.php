<?php

namespace App\Services;

use App\Exceptions\AppointmentException;
use App\Models\Appointment;

/**
 * Self-service limits for patients (admin "appointments" settings). Staff are not bound by these.
 */
class PatientBookingRules
{
    public function __construct(private Settings $settings) {}

    public function assertCanCancel(Appointment $appointment): void
    {
        if (! $this->settings->get('appointments.allow_patient_cancel')) {
            throw AppointmentException::rule('Online cancellation is disabled. Please call the hospital.');
        }

        $this->assertUpcomingAndOutsideCutoff($appointment, 'cancelled');
    }

    public function assertCanReschedule(Appointment $appointment): void
    {
        if (! $this->settings->get('appointments.allow_patient_reschedule')) {
            throw AppointmentException::rule('Online rescheduling is disabled. Please call the hospital.');
        }

        $max = (int) $this->settings->get('appointments.max_reschedules');

        if ($appointment->reschedule_count >= $max) {
            throw AppointmentException::rule("This appointment has already been rescheduled {$appointment->reschedule_count} times. Please call the hospital.");
        }

        $this->assertUpcomingAndOutsideCutoff($appointment, 'rescheduled');
    }

    private function assertUpcomingAndOutsideCutoff(Appointment $appointment, string $pastParticiple): void
    {
        if (! $appointment->status->isUpcoming()) {
            throw AppointmentException::rule("This appointment can no longer be {$pastParticiple}.");
        }

        $cutoff = (int) $this->settings->get('appointments.cancel_cutoff_hours');

        if ($appointment->start_at->lt(now()->addHours($cutoff))) {
            throw AppointmentException::rule("Appointments cannot be {$pastParticiple} online less than {$cutoff} hours before the start time. Please call the hospital.");
        }
    }
}
