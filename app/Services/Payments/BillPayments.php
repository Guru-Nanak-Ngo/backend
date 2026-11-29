<?php

namespace App\Services\Payments;

use App\Enums\AuditEvent;
use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Exceptions\AppointmentException;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\VisitBilling;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\MpesaException;
use App\Services\Settings;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settling a visit bill's outstanding balance: M-Pesa STK push, cash and waivers.
 * Daraja callbacks arrive through AppointmentPayments::handleCallback and are routed here.
 */
class BillPayments
{
    public function __construct(
        private DarajaClient $daraja,
        private VisitBilling $billing,
        private Settings $settings,
        private AuditLogger $audit,
    ) {}

    public function requestMpesa(Bill $bill, ?string $phone, User $actor): Payment
    {
        $balance = $this->assertOutstanding($bill);
        $this->billing->assertNoPaymentInProgress($bill);

        $phone = PhoneNumber::normalize($phone ?? $bill->patient->phone);

        if ($phone === null) {
            throw AppointmentException::rule('Enter a valid Safaricom number to pay with M-Pesa.');
        }

        try {
            $result = $this->daraja->stkPush(
                $phone,
                $balance,
                $this->settings->get('mpesa.account_reference_prefix').'B'.Str::after($bill->bill_no, 'BILL-'),
                'Hospital bill',
                $this->settings->mpesaCallbackUrl(),
            );
        } catch (MpesaException $exception) {
            throw AppointmentException::rule($exception->getMessage());
        }

        return $bill->payments()->create([
            'patient_id' => $bill->patient_id,
            'method' => PaymentMethod::Mpesa,
            'status' => TransactionStatus::Pending,
            'amount' => $balance,
            'currency' => $bill->currency,
            'phone' => $phone,
            'merchant_request_id' => $result['merchant_request_id'],
            'checkout_request_id' => $result['checkout_request_id'],
            'environment' => $this->daraja->environment(),
            'initiated_by' => $actor->id,
        ]);
    }

    public function recordCash(Bill $bill, User $actor, ?string $reference = null): Payment
    {
        return $this->settleNow($bill, $actor, PaymentMethod::Cash, ['reference' => $reference]);
    }

    public function waive(Bill $bill, User $actor, string $reason): Payment
    {
        if (! $this->settings->get('billing.allow_waivers')) {
            throw AppointmentException::rule('Fee waivers are disabled in the billing settings.');
        }

        return $this->settleNow($bill, $actor, PaymentMethod::Waiver, ['result_desc' => $reason]);
    }

    /**
     * Called (inside the callback/query transaction) once an M-Pesa payment for a bill reaches a final status.
     */
    public function applyResult(Payment $payment): void
    {
        if ($payment->status !== TransactionStatus::Success) {
            return;
        }

        $bill = Bill::query()->whereKey($payment->bill_id)->lockForUpdate()->firstOrFail();
        $this->billing->applyPayment($bill, $payment);

        $this->audit->log(AuditEvent::BillPaymentReceived, $bill, null, [
            'method' => 'mpesa',
            'amount' => (float) $payment->amount,
            'receipt' => $payment->mpesa_receipt,
        ], ['billing', 'payments']);
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function settleNow(Bill $bill, User $actor, PaymentMethod $method, array $attributes): Payment
    {
        return DB::transaction(function () use ($bill, $actor, $method, $attributes): Payment {
            $locked = Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $balance = $this->assertOutstanding($locked);
            $this->billing->assertNoPaymentInProgress($locked);

            $payment = $locked->payments()->create([
                'patient_id' => $locked->patient_id,
                'method' => $method,
                'status' => TransactionStatus::Success,
                'amount' => $balance,
                'currency' => $locked->currency,
                'initiated_by' => $actor->id,
                'paid_at' => now(),
                ...$attributes,
            ]);

            $this->billing->applyPayment($locked, $payment);
            $bill->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log(
                $method === PaymentMethod::Waiver ? AuditEvent::BillWaived : AuditEvent::BillPaymentReceived,
                $locked,
                null,
                array_filter(['method' => $method->value, 'amount' => $balance, 'reference' => $attributes['reference'] ?? null, 'reason' => $attributes['result_desc'] ?? null]),
                ['billing', 'payments'],
                $actor,
            );

            return $payment;
        });
    }

    private function assertOutstanding(Bill $bill): float
    {
        $balance = $bill->balance();

        if ($balance <= 0) {
            throw AppointmentException::rule('This bill has nothing outstanding.');
        }

        return $balance;
    }
}
