<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'method' => $this->method->value,
            'status' => $this->status->value,
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'phone' => $this->phone,
            'mpesa_receipt' => $this->mpesa_receipt,
            'reference' => $this->reference,
            'result_code' => $this->result_code,
            'result_desc' => $this->result_desc,
            'environment' => $this->environment,
            'initiated_by' => $this->whenLoaded('initiator', fn () => $this->initiator ? ['name' => $this->initiator->name] : null),
            'appointment' => $this->whenLoaded('appointment', fn () => $this->appointment ? [
                'id' => $this->appointment->ulid,
                'reference' => $this->appointment->reference,
                'start_at' => $this->appointment->start_at->toIso8601String(),
            ] : null),
            'bill' => $this->whenLoaded('bill', fn () => $this->bill ? ['id' => $this->bill->ulid, 'bill_no' => $this->bill->bill_no] : null),
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
            ]),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
