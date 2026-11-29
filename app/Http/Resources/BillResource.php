<?php

namespace App\Http\Resources;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Bill
 */
class BillResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $outstanding = $this->status !== BillStatus::Void && $this->balance() > 0;

        return [
            'id' => $this->ulid,
            'bill_no' => $this->bill_no,
            'status' => $this->status->value,
            'currency' => $this->currency,
            'total' => (float) $this->total,
            'paid' => (float) $this->paid,
            'waived' => (float) $this->waived,
            'balance' => $this->balance(),
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'phone' => $this->patient->phone,
            ]),
            'visit' => $this->whenLoaded('visit', fn () => ['id' => $this->visit->ulid, 'visit_no' => $this->visit->visit_no, 'status' => $this->visit->status->value]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (BillItem $item) => [
                'id' => $item->ulid,
                'category' => $item->category->value,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'amount' => (float) $item->amount,
                'paid' => $item->paid_at !== null,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (Payment $payment) => [
                'id' => $payment->ulid,
                'method' => $payment->method->value,
                'status' => $payment->status->value,
                'amount' => (float) $payment->amount,
                'mpesa_receipt' => $payment->mpesa_receipt,
                'reference' => $payment->reference,
                'result_desc' => $payment->result_desc,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'created_at' => $payment->created_at->toIso8601String(),
            ])->values()),
            'settled_at' => $this->settled_at?->toIso8601String(),
            'allowed_actions' => $viewer && $outstanding ? array_values(array_filter([
                $viewer->can('payments.collect') ? 'pay_mpesa' : null,
                $viewer->can('payments.collect') ? 'pay_cash' : null,
                $viewer->can('payments.waive') ? 'waive' : null,
            ])) : [],
        ];
    }
}
