<?php

namespace App\Actions\Appointments;

use App\Actions\Visits\OpenVisit;
use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\HospitalVisitType;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\AppointmentStateMachine;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Marks arrival at reception, assigns the practitioner's next queue number for the day
 * and opens the patient's hospital visit (tags are paired to the visit).
 */
class CheckInAppointment
{
    public function __construct(private AppointmentStateMachine $stateMachine, private OpenVisit $openVisit, private Settings $settings) {}

    public function handle(Appointment $appointment, User $actor): Appointment
    {
        if ($appointment->status === AppointmentStatus::Approved && ! $appointment->start_at->isToday()) {
            throw AppointmentException::rule('Check-in is only possible on the day of the appointment.');
        }

        if ($this->settings->get('registration.require_before_check_in') && ! $appointment->patient->isRegistered()) {
            throw AppointmentException::rule("Complete the patient's registration before check-in.");
        }

        if (! $appointment->payment_status->isSettled()) {
            throw AppointmentException::rule('The appointment fee must be paid or waived before check-in.');
        }

        return DB::transaction(function () use ($appointment, $actor): Appointment {
            Practitioner::query()->whereKey($appointment->practitioner_id)->lockForUpdate()->first();

            $queueNumber = (int) Appointment::query()
                ->where('practitioner_id', $appointment->practitioner_id)
                ->whereDate('start_at', $appointment->start_at->toDateString())
                ->max('queue_number') + 1;

            $this->stateMachine->transition($appointment, AppointmentStatus::CheckedIn, AppointmentEvent::CheckedIn, $actor, ActorType::Staff, null, [
                'checked_in_at' => now(),
                'queue_number' => $queueNumber,
            ], ['queue_number' => $queueNumber]);

            $this->openVisit->handle($appointment->patient, HospitalVisitType::Outpatient, $actor, $appointment);

            return $appointment;
        });
    }
}
