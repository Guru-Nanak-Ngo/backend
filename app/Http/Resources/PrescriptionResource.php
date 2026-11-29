<?php

namespace App\Http\Resources;

use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Api\V1\DrugController;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Services\Pharmacy\PrescriptionWorkflow;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Prescription
 */
class PrescriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $workflow = app(PrescriptionWorkflow::class);
        $settings = app(Settings::class);
        $billingEnabled = (bool) $settings->get('pharmacy.billing_enabled');
        $due = $this->relationLoaded('items') ? $workflow->amountDue($this->resource) : 0.0;
        $isOpen = $this->status->isOpen();

        return [
            'id' => $this->ulid,
            'prescription_no' => $this->prescription_no,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'gender' => $this->patient->gender?->value,
                'age' => $this->patient->date_of_birth?->age,
                'phone' => $this->patient->phone,
            ]),
            'visit' => $this->whenLoaded('visit', fn () => ['id' => $this->visit->ulid, 'visit_no' => $this->visit->visit_no]),
            'prescribed_by' => $this->whenLoaded('prescribedBy', fn () => $this->prescribedBy?->name),
            'prescribed_at' => $this->prescribed_at->toIso8601String(),
            'charged_at' => $this->charged_at?->toIso8601String(),
            'dispensed_at' => $this->dispensed_at?->toIso8601String(),
            'dispensed_by' => $this->whenLoaded('dispensedBy', fn () => $this->dispensedBy?->name),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (PrescriptionItem $item) => [
                'id' => $item->ulid,
                'drug_name' => $item->drug_name,
                'drug' => $item->drug ? DrugController::present($item->drug) : null,
                'in_catalogue' => $item->drug_id !== null,
                'dose' => $item->dose,
                'dose_units' => (float) $item->dose_units,
                'route' => $item->route,
                'frequency' => $item->frequency,
                'duration_days' => $item->duration_days,
                'quantity' => $item->quantity,
                'instructions' => $item->instructions,
                'status' => $item->status->value,
                'substitute' => $item->substitutedDrug ? DrugController::present($item->substitutedDrug) : null,
                'charged_quantity' => $item->charged_quantity,
                'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,
                'quantity_dispensed' => $item->quantity_dispensed,
                'pharmacist_note' => $item->pharmacist_note,
            ])->values()),
            'billing' => [
                'enabled' => $billingEnabled,
                'payment_timing' => $billingEnabled ? $settings->get('pharmacy.payment_timing') : null,
                'amount_due' => $due,
            ],
            'dispense_blocked_reason' => $isOpen && $this->relationLoaded('items') ? $workflow->dispenseBlocker($this->resource) : null,
            'allowed_actions' => $viewer && $isOpen && $this->relationLoaded('items') ? array_values(array_filter([
                $billingEnabled && $viewer->can('prescriptions.dispense') && ($this->charged_at === null || $due > 0) ? 'charge' : null,
                $this->status === PrescriptionStatus::AwaitingPayment && $due > 0 && $viewer->can('payments.collect') ? 'collect_payment' : null,
                $viewer->can('prescriptions.dispense') && $workflow->dispenseBlocker($this->resource) === null ? 'dispense' : null,
                $viewer->can('prescriptions.update') ? 'cancel' : null,
            ])) : [],
        ];
    }
}
