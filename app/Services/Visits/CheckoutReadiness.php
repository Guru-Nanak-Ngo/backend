<?php

namespace App\Services\Visits;

use App\Enums\AppointmentStatus;
use App\Enums\BillStatus;
use App\Enums\LabOrderStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Bill;
use App\Models\LabOrder;
use App\Models\Prescription;
use App\Models\Visit;
use App\Services\Billing\VisitBilling;
use App\Services\Settings;

/**
 * What a patient still has open before they leave: unpaid bill (blocks checkout when the
 * pharmacy billing settings say so), prescriptions not collected, lab orders in progress,
 * and a consultation the doctor has not completed (warnings).
 */
class CheckoutReadiness
{
    public function __construct(private Settings $settings) {}

    /**
     * @return array{
     *     can_checkout: bool,
     *     blockers: list<array{code: string, message: string, bill_id?: string, amount?: float}>,
     *     warnings: list<array{code: string, message: string, reference?: string}>,
     *     checklist: array<string, mixed>
     * }
     */
    public function assess(Visit $visit): array
    {
        $bill = Bill::query()->where('visit_id', $visit->id)->where('status', '!=', BillStatus::Void)->first();
        $prescriptions = Prescription::query()->where('visit_id', $visit->id)->whereIn('status', PrescriptionStatus::open())->orderBy('id')->get();
        $labOrders = LabOrder::query()->where('visit_id', $visit->id)->whereIn('status', self::openLabStatuses())->orderBy('id')->get();
        $appointment = $visit->appointment;
        $consultationOpen = $appointment !== null && in_array($appointment->status, [AppointmentStatus::CheckedIn, AppointmentStatus::InProgress], true);

        $blockers = [];
        $warnings = [];

        if ($message = $this->unpaidBillBlocker($visit, $bill)) {
            $blockers[] = ['code' => 'unpaid_bill', 'message' => $message, 'bill_id' => $bill->ulid, 'amount' => $bill->balance()];
        }

        foreach ($prescriptions as $prescription) {
            $warnings[] = ['code' => 'open_prescription', 'message' => "Prescription {$prescription->prescription_no} not yet collected from the pharmacy.", 'reference' => $prescription->prescription_no];
        }

        foreach ($labOrders as $order) {
            $warnings[] = ['code' => 'open_lab_order', 'message' => "Lab order {$order->order_no} is still in progress.", 'reference' => $order->order_no];
        }

        if ($consultationOpen) {
            $warnings[] = ['code' => 'consultation_open', 'message' => 'The doctor has not completed the consultation.', 'reference' => $appointment->reference];
        }

        return [
            'can_checkout' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'checklist' => [
                'bill' => $bill ? [
                    'id' => $bill->ulid,
                    'bill_no' => $bill->bill_no,
                    'total' => (float) $bill->total,
                    'balance' => $bill->balance(),
                    'status' => $bill->status->value,
                ] : null,
                'open_prescriptions' => $prescriptions->pluck('prescription_no')->all(),
                'open_lab_orders' => $labOrders->pluck('order_no')->all(),
                'consultation_completed' => ! $consultationOpen,
            ],
        ];
    }

    /**
     * The checkout guard: an unpaid bill blocks checkout when pharmacy billing and the guard are on.
     */
    public function unpaidBillBlocker(Visit $visit, ?Bill $bill = null): ?string
    {
        if (! $this->settings->get('pharmacy.billing_enabled') || ! $this->settings->get('pharmacy.block_checkout_with_balance')) {
            return null;
        }

        $bill ??= Bill::query()->where('visit_id', $visit->id)->where('status', '!=', BillStatus::Void)->first();
        $balance = $bill?->balance() ?? 0.0;

        return $balance > 0 ? 'This visit has an unpaid bill of '.VisitBilling::money($balance).'. Collect payment or waive it before checkout.' : null;
    }

    /**
     * Automatic checkout waits while the patient still has pharmacy, lab or billing business here.
     */
    public function canAutoCheckOut(Visit $visit): bool
    {
        $assessment = $this->assess($visit);

        return $assessment['can_checkout']
            && collect($assessment['warnings'])->whereIn('code', ['open_prescription', 'open_lab_order'])->isEmpty();
    }

    /**
     * @return list<LabOrderStatus>
     */
    public static function openLabStatuses(): array
    {
        return [LabOrderStatus::Ordered, LabOrderStatus::SampleCollected, LabOrderStatus::InProgress];
    }
}
