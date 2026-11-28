<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\AppointmentStateMachine;
use App\Services\Availability\AvailabilityService;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RescheduleAppointment
{
    public function __construct(
        private AvailabilityService $availability,
        private AppointmentStateMachine $stateMachine,
        private Settings $settings,
    ) {}

    public function handle(Appointment $appointment, CarbonImmutable $start, ?Practitioner $practitioner, ?User $actor, ActorType $actorType, ?string $reason = null): Appointment
    {
        if (! $appointment->status->isUpcoming()) {
            throw AppointmentException::rule('Only upcoming appointments can be rescheduled.');
        }

        $practitioner ??= $appointment->practitioner;
        $forPatients = $actorType === ActorType::Patient;

        if ($forPatients && $practitioner->department_id !== $appointment->department_id) {
            throw AppointmentException::rule('Please book a new appointment to see another department.');
        }

        if ($practitioner->id === $appointment->practitioner_id && $start->equalTo($appointment->start_at)) {
            throw AppointmentException::rule('Choose a different time to reschedule.');
        }

        return DB::transaction(function () use ($appointment, $start, $practitioner, $actor, $actorType, $reason, $forPatients): Appointment {
            Practitioner::query()->whereKey($practitioner->id)->lockForUpdate()->first();

            $slot = $this->availability->findOpenSlot($practitioner->loadMissing('department'), $start, $forPatients, $appointment->id);

            if ($slot === null) {
                throw AppointmentException::conflict('This time slot is no longer available. Please choose another time.');
            }

            $clash = Appointment::query()->holdingCapacity()
                ->where('patient_id', $appointment->patient_id)
                ->whereKeyNot($appointment->id)
                ->where('start_at', '<', $slot->end)
                ->where('end_at', '>', $slot->start)
                ->exists();

            if ($clash) {
                throw AppointmentException::conflict('The patient already has an appointment at this time.');
            }

            $needsReapproval = $forPatients
                && $appointment->status === AppointmentStatus::Approved
                && $this->settings->get('appointments.require_approval_on_patient_reschedule');

            $meta = [
                'from_start' => $appointment->start_at->toIso8601String(),
                'to_start' => $slot->start->toIso8601String(),
                'from_practitioner' => $appointment->practitioner?->ulid,
                'to_practitioner' => $practitioner->ulid,
            ];

            return $this->stateMachine->transition(
                $appointment,
                $needsReapproval ? AppointmentStatus::Pending : $appointment->status,
                AppointmentEvent::Rescheduled,
                $actor,
                $actorType,
                $reason,
                [
                    'start_at' => $slot->start,
                    'end_at' => $slot->end,
                    'practitioner_id' => $practitioner->id,
                    'department_id' => $practitioner->department_id,
                    'reschedule_count' => $appointment->reschedule_count + 1,
                    'approved_at' => $needsReapproval ? null : $appointment->approved_at,
                    'approved_by' => $needsReapproval ? null : $appointment->approved_by,
                ],
                $meta,
            );
        });
    }
}
