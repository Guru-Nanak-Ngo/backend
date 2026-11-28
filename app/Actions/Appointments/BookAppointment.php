<?php

namespace App\Actions\Appointments;

use App\Enums\ActorType;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\VisitType;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\AppointmentStateMachine;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\Slot;
use App\Services\FeeResolver;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Books a slot for a patient. Safe against double booking: the practitioner rows
 * are locked while capacity is re-checked inside the transaction.
 */
class BookAppointment
{
    public function __construct(
        private AvailabilityService $availability,
        private AppointmentStateMachine $stateMachine,
        private Settings $settings,
        private FeeResolver $fees,
    ) {}

    public function handle(
        Patient $patient,
        ?Practitioner $practitioner,
        ?Department $department,
        CarbonImmutable $start,
        AppointmentChannel $channel,
        VisitType $visitType = VisitType::New,
        ?string $reason = null,
        ?User $actor = null,
        ?string $staffNotes = null,
    ): Appointment {
        $forPatients = $channel->isSelfService();
        $department ??= $practitioner?->department;

        if ($department === null) {
            throw AppointmentException::rule('Choose a department or a practitioner.');
        }

        if ($practitioner && $practitioner->department_id !== $department->id) {
            throw AppointmentException::rule('The practitioner does not work in this department.');
        }

        if ($forPatients) {
            $this->assertBookableOnline($department, $practitioner);
            $this->assertWithinActiveBookingLimit($patient);
        }

        return DB::transaction(function () use ($patient, $practitioner, $department, $start, $channel, $visitType, $reason, $actor, $staffNotes, $forPatients): Appointment {
            $candidates = $this->lockCandidates($practitioner, $department, $forPatients);

            [$chosen, $slot] = $this->chooseSlot($candidates, $start, $forPatients);

            $this->assertPatientIsFree($patient, $slot);

            $quote = $this->fees->quote($chosen->department, $practitioner ? $chosen : null, $visitType);
            $holdForPayment = $quote['required'] && $forPatients && $this->settings->get('billing.payment_timing') === 'at_booking';
            $status = $holdForPayment ? AppointmentStatus::PendingPayment : $this->initialStatus($channel);

            $appointment = Appointment::withoutAuditing(fn () => Appointment::query()->create([
                'reference' => Appointment::generateReference(),
                'patient_id' => $patient->id,
                'department_id' => $chosen->department_id,
                'practitioner_id' => $chosen->id,
                'start_at' => $slot->start,
                'end_at' => $slot->end,
                'visit_type' => $visitType,
                'reason' => $reason,
                'staff_notes' => $staffNotes,
                'channel' => $channel,
                'status' => $status,
                'booked_by' => $actor?->id,
                'approved_at' => $status === AppointmentStatus::Approved ? now() : null,
                'fee_amount' => $quote['amount'],
                'currency' => $quote['currency'],
                'payment_status' => $quote['required'] ? PaymentStatus::Unpaid : PaymentStatus::NotRequired,
                'payment_due_at' => $holdForPayment ? now()->addMinutes((int) $this->settings->get('billing.payment_window_minutes')) : null,
            ]));

            return $this->stateMachine->record(
                $appointment,
                AppointmentEvent::Booked,
                null,
                $actor,
                $forPatients ? ActorType::Patient : ActorType::Staff,
                meta: array_filter([
                    'channel' => $channel->value,
                    'start_at' => $slot->start->toIso8601String(),
                    'fee' => $quote['required'] ? $quote['amount'] : null,
                ]),
            );
        });
    }

    /**
     * Status once nothing blocks the booking (also used after a pay-at-booking payment).
     */
    public function initialStatus(AppointmentChannel $channel): AppointmentStatus
    {
        $requiresApproval = $channel->isSelfService()
            ? $this->settings->get('appointments.require_approval_public')
            : $this->settings->get('appointments.require_approval_staff');

        return $requiresApproval ? AppointmentStatus::Pending : AppointmentStatus::Approved;
    }

    private function assertBookableOnline(Department $department, ?Practitioner $practitioner): void
    {
        if (! $department->is_active || ! $department->is_public) {
            throw AppointmentException::rule('This department does not accept online bookings.');
        }

        if ($practitioner && (! $practitioner->is_active || ! $practitioner->accepts_online_booking)) {
            throw AppointmentException::rule('This practitioner does not accept online bookings.');
        }
    }

    private function assertWithinActiveBookingLimit(Patient $patient): void
    {
        $limit = (int) $this->settings->get('appointments.max_active_bookings_per_phone');

        $active = Appointment::query()
            ->upcoming()
            ->whereHas('patient', fn ($query) => $query->where('phone', $patient->phone))
            ->count();

        if ($active >= $limit) {
            throw AppointmentException::rule("You already have {$active} upcoming appointments. Please attend or cancel one before booking another.");
        }
    }

    /**
     * @return Collection<int, Practitioner>
     */
    private function lockCandidates(?Practitioner $practitioner, Department $department, bool $forPatients): Collection
    {
        $query = Practitioner::query()->with('department')->lockForUpdate();

        if ($practitioner) {
            return $query->whereKey($practitioner->id)->get();
        }

        return $query->where('department_id', $department->id)
            ->when($forPatients, fn ($inner) => $inner->bookableOnline(), fn ($inner) => $inner->where('is_active', true))
            ->orderBy('id')
            ->get();
    }

    /**
     * Pick the requested practitioner, or for "any doctor" the least busy one that day.
     *
     * @param  Collection<int, Practitioner>  $candidates
     * @return array{0: Practitioner, 1: Slot}
     */
    private function chooseSlot(Collection $candidates, CarbonImmutable $start, bool $forPatients): array
    {
        $open = $candidates
            ->map(fn (Practitioner $candidate) => [$candidate, $this->availability->findOpenSlot($candidate, $start, $forPatients)])
            ->filter(fn (array $pair) => $pair[1] !== null);

        if ($open->isEmpty()) {
            throw AppointmentException::conflict('This time slot is no longer available. Please choose another time.');
        }

        if ($open->count() === 1) {
            return $open->first();
        }

        $loads = Appointment::query()
            ->holdingCapacity()
            ->whereIn('practitioner_id', $open->map(fn (array $pair) => $pair[0]->id))
            ->whereDate('start_at', $start->toDateString())
            ->selectRaw('practitioner_id, count(*) as aggregate')
            ->groupBy('practitioner_id')
            ->pluck('aggregate', 'practitioner_id');

        return $open->sortBy(fn (array $pair) => [(int) ($loads[$pair[0]->id] ?? 0), $pair[0]->id])->first();
    }

    private function assertPatientIsFree(Patient $patient, Slot $slot, ?int $ignoreAppointmentId = null): void
    {
        $clash = Appointment::query()
            ->holdingCapacity()
            ->where('patient_id', $patient->id)
            ->when($ignoreAppointmentId, fn ($query) => $query->whereKeyNot($ignoreAppointmentId))
            ->where('start_at', '<', $slot->end)
            ->where('end_at', '>', $slot->start)
            ->exists();

        if ($clash) {
            throw AppointmentException::conflict('The patient already has an appointment at this time.');
        }
    }
}
