<?php

namespace App\Http\Resources;

use App\Actions\Appointments\StartConsultation;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\User;
use App\Services\PatientBookingRules;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Appointment
 */
class AppointmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $request->user();
        $isStaff = $viewer?->can('appointments.view') ?? false;

        return [
            'id' => $this->ulid,
            'reference' => $this->reference,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'start_at' => $this->start_at->toIso8601String(),
            'end_at' => $this->end_at->toIso8601String(),
            'visit_type' => ['value' => $this->visit_type->value, 'label' => $this->visit_type->label()],
            'reason' => $this->reason,
            'staff_notes' => $this->when($isStaff, $this->staff_notes),
            'channel' => $this->channel->value,
            'queue_number' => $this->queue_number,
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'phone' => $this->patient->phone,
                'gender' => $this->patient->gender?->value,
                'age' => $this->patient->date_of_birth?->age,
                'registration_status' => $this->patient->registration_status->value,
            ]),
            'department' => $this->whenLoaded('department', fn () => [
                'slug' => $this->department->slug,
                'name' => $this->department->name,
            ]),
            'practitioner' => $this->whenLoaded('practitioner', fn () => [
                'id' => $this->practitioner->ulid,
                'name' => $this->practitioner->displayName(),
            ]),
            'fee' => [
                'amount' => (float) $this->fee_amount,
                'currency' => $this->currency,
                'payment_status' => $this->payment_status->value,
                'payment_due_at' => $this->payment_due_at?->toIso8601String(),
            ],
            'reschedule_count' => $this->reschedule_count,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'rejection_reason' => $this->rejection_reason,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'allowed_actions' => $viewer ? $this->allowedActions($viewer, $isStaff) : [],
            'payments' => $this->when($isStaff, fn () => PaymentResource::collection($this->whenLoaded('payments'))),
            'timeline' => $this->whenLoaded('statusChanges', fn () => $this->statusChanges->map(fn (AppointmentStatusChange $change) => [
                'event' => $change->event->value,
                'from' => $change->from_status?->value,
                'to' => $change->to_status->value,
                'actor' => $change->actor ? ['name' => $change->actor->name] : null,
                'actor_type' => $change->actor_type->value,
                'reason' => $change->reason,
                'meta' => $change->meta,
                'at' => $change->created_at->toIso8601String(),
            ])),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Buttons the client may show for this viewer (server still enforces each action).
     *
     * @return list<string>
     */
    private function allowedActions(User $viewer, bool $isStaff): array
    {
        $appointment = $this->resource;

        if (! $isStaff) {
            $rules = app(PatientBookingRules::class);

            return array_values(array_filter([
                $viewer->can('cancelOwn', $appointment) && $this->passes(fn () => $rules->assertCanCancel($appointment)) ? 'cancel' : null,
                $viewer->can('rescheduleOwn', $appointment) && $this->passes(fn () => $rules->assertCanReschedule($appointment)) ? 'reschedule' : null,
            ]));
        }

        $status = $appointment->status;
        $needsRegistration = ! $appointment->patient->isRegistered();
        $registrationGate = $needsRegistration && app(Settings::class)->get('registration.require_before_check_in');

        $candidates = [
            'register' => $needsRegistration && $status->isUpcoming() && $viewer->can('patients.register'),
            'approve' => $status === AppointmentStatus::Pending && $viewer->can('approve', $appointment),
            'reject' => $status === AppointmentStatus::Pending && $viewer->can('reject', $appointment),
            'reschedule' => $status->isUpcoming() && $viewer->can('reschedule', $appointment),
            'check_in' => $status === AppointmentStatus::Approved && $appointment->start_at->isToday() && ! $registrationGate && $viewer->can('checkIn', $appointment),
            'record_vitals' => $status === AppointmentStatus::CheckedIn && $viewer->can('vitals.record') && ! StartConsultation::isTriaged($appointment),
            'start' => $status === AppointmentStatus::CheckedIn && $viewer->can('start', $appointment)
                && (! app(Settings::class)->get('triage.require_before_consultation') || StartConsultation::isTriaged($appointment)),
            'complete' => $status === AppointmentStatus::InProgress && $viewer->can('complete', $appointment),
            'no_show' => $status === AppointmentStatus::Approved && $appointment->start_at->isPast() && $viewer->can('markNoShow', $appointment),
            'cancel' => $status->canTransitionTo(AppointmentStatus::Cancelled) && $viewer->can('cancel', $appointment),
            'collect_payment' => $this->hasOutstandingFee() && $viewer->can('payments.collect'),
            'waive_fee' => $this->hasOutstandingFee() && $viewer->can('payments.waive'),
        ];

        return array_keys(array_filter($candidates));
    }

    private function hasOutstandingFee(): bool
    {
        return ! $this->payment_status->isSettled()
            && (float) $this->fee_amount > 0
            && (! $this->status->isTerminal() || $this->status === AppointmentStatus::Completed);
    }

    private function passes(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (AppointmentException) {
            return false;
        }
    }
}
