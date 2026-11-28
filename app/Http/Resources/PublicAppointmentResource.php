<?php

namespace App\Http\Resources;

use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Services\PatientBookingRules;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a guest may see about their own booking: no internal ids or staff notes.
 *
 * @mixin Appointment
 */
class PublicAppointmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rules = app(PatientBookingRules::class);

        return [
            'reference' => $this->reference,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'start_at' => $this->start_at->toIso8601String(),
            'end_at' => $this->end_at->toIso8601String(),
            'visit_type' => ['value' => $this->visit_type->value, 'label' => $this->visit_type->label()],
            'reason' => $this->reason,
            'department' => $this->department->name,
            'practitioner' => $this->practitioner->displayName(),
            'patient' => [
                'first_name' => $this->patient->first_name,
                'phone' => PhoneNumber::mask($this->patient->phone),
            ],
            'fee' => [
                'amount' => (float) $this->fee_amount,
                'currency' => $this->currency,
                'payment_status' => $this->payment_status->value,
                'payment_due_at' => $this->payment_due_at?->toIso8601String(),
            ],
            'rejection_reason' => $this->rejection_reason,
            'cancellation_reason' => $this->cancellation_reason,
            'can_cancel' => $this->passes(fn () => $rules->assertCanCancel($this->resource)),
            'can_reschedule' => $this->passes(fn () => $rules->assertCanReschedule($this->resource)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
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
