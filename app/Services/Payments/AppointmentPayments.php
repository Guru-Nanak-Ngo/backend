<?php

namespace App\Services\Payments;

use App\Actions\Appointments\BookAppointment;
use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Payment;
use App\Models\User;
use App\Services\AppointmentStateMachine;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\MpesaException;
use App\Services\Settings;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Collecting appointment fees: M-Pesa STK push, callbacks, cash and waivers.
 * Callbacks for visit-bill payments are routed to BillPayments.
 */
class AppointmentPayments
{
    /**
     * Minimum seconds between two STK prompts for the same appointment.
     */
    public const RETRY_COOLDOWN_SECONDS = 60;

    public function __construct(
        private DarajaClient $daraja,
        private AppointmentStateMachine $stateMachine,
        private Settings $settings,
    ) {}

    /**
     * Send the STK push automatically when the admin's payment timing says it is due.
     * Never throws: a failed prompt is recorded on the timeline and can be retried.
     *
     * @param  'booking'|'approval'  $moment
     */
    public function requestIfDue(Appointment $appointment, string $moment, ?User $actor = null, ActorType $actorType = ActorType::System): ?Payment
    {
        if ($appointment->payment_status->isSettled() || ! $this->daraja->isEnabled()) {
            return null;
        }

        $timing = $this->settings->get('billing.payment_timing');

        $isDue = match ($moment) {
            'booking' => $appointment->status === AppointmentStatus::PendingPayment
                || ($timing === 'on_approval' && $appointment->status === AppointmentStatus::Approved && $appointment->channel->isSelfService()),
            'approval' => $timing === 'on_approval',
            default => false,
        };

        if (! $isDue) {
            return null;
        }

        try {
            return $this->requestMpesa($appointment, null, $actor, $actorType);
        } catch (AppointmentException) {
            return null;
        }
    }

    /**
     * Send an STK push for the outstanding fee.
     */
    public function requestMpesa(Appointment $appointment, ?string $phone, ?User $actor, ActorType $actorType): Payment
    {
        $this->assertOutstanding($appointment);

        $recent = $appointment->payments()
            ->where('method', PaymentMethod::Mpesa)
            ->where('status', TransactionStatus::Pending)
            ->where('created_at', '>', now()->subSeconds(self::RETRY_COOLDOWN_SECONDS))
            ->exists();

        if ($recent) {
            throw AppointmentException::conflict('A payment request was just sent. Please check your phone or try again in a minute.');
        }

        $phone = PhoneNumber::normalize($phone ?? $appointment->patient->phone);

        if ($phone === null) {
            throw AppointmentException::rule('Enter a valid Safaricom number to pay with M-Pesa.');
        }

        try {
            $result = $this->daraja->stkPush(
                $phone,
                (float) $appointment->fee_amount,
                $this->settings->get('mpesa.account_reference_prefix').Str::after($appointment->reference, 'APT-'),
                'Appointment',
                $this->settings->mpesaCallbackUrl(),
            );
        } catch (MpesaException $exception) {
            $this->stateMachine->record($appointment, AppointmentEvent::PaymentFailed, $appointment->status, $actor, $actorType, $exception->getMessage());

            throw AppointmentException::rule($exception->getMessage());
        }

        return DB::transaction(function () use ($appointment, $phone, $result, $actor, $actorType): Payment {
            $payment = $appointment->payments()->create([
                'patient_id' => $appointment->patient_id,
                'method' => PaymentMethod::Mpesa,
                'status' => TransactionStatus::Pending,
                'amount' => $appointment->fee_amount,
                'currency' => $appointment->currency,
                'phone' => $phone,
                'merchant_request_id' => $result['merchant_request_id'],
                'checkout_request_id' => $result['checkout_request_id'],
                'environment' => $this->daraja->environment(),
                'initiated_by' => $actor?->id,
            ]);

            Appointment::withoutAuditing(fn () => $appointment->update(['payment_status' => PaymentStatus::Pending]));
            $this->stateMachine->record($appointment, AppointmentEvent::PaymentRequested, $appointment->status, $actor, $actorType, null, [
                'amount' => (float) $appointment->fee_amount,
                'phone' => PhoneNumber::mask($phone),
                'method' => 'mpesa',
            ]);

            return $payment;
        });
    }

    /**
     * Apply a Daraja STK callback. Idempotent: repeats and unknown requests are ignored.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): ?Payment
    {
        $callback = Arr::get($payload, 'Body.stkCallback', []);
        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;

        if (! $checkoutRequestId) {
            return null;
        }

        return DB::transaction(function () use ($callback, $checkoutRequestId, $payload): ?Payment {
            $payment = Payment::query()->where('checkout_request_id', $checkoutRequestId)->lockForUpdate()->first();

            if ($payment === null || $payment->status->isFinal()) {
                return $payment;
            }

            $metadata = collect(Arr::get($callback, 'CallbackMetadata.Item', []))->pluck('Value', 'Name');

            return $this->settle(
                $payment,
                TransactionStatus::fromMpesaResultCode($callback['ResultCode'] ?? 1),
                (string) ($callback['ResultCode'] ?? ''),
                $callback['ResultDesc'] ?? null,
                $metadata->get('MpesaReceiptNumber'),
                $payload,
            );
        });
    }

    /**
     * Ask Daraja for the result of a pending STK push (missed callback).
     */
    public function query(Payment $payment): Payment
    {
        if ($payment->method !== PaymentMethod::Mpesa || $payment->status->isFinal() || ! $payment->checkout_request_id) {
            return $payment;
        }

        try {
            $result = $this->daraja->stkQuery($payment->checkout_request_id);
        } catch (MpesaException) {
            return $payment;
        }

        if ($result['result_code'] === null) {
            return $payment;
        }

        return DB::transaction(function () use ($payment, $result): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();

            if ($locked->status->isFinal()) {
                return $locked;
            }

            return $this->settle($locked, TransactionStatus::fromMpesaResultCode($result['result_code']), $result['result_code'], $result['result_desc'], null, null);
        });
    }

    public function recordCash(Appointment $appointment, User $actor, ?string $reference = null): Payment
    {
        $this->assertOutstanding($appointment);

        return DB::transaction(function () use ($appointment, $actor, $reference): Payment {
            $payment = $appointment->payments()->create([
                'patient_id' => $appointment->patient_id,
                'method' => PaymentMethod::Cash,
                'status' => TransactionStatus::Success,
                'amount' => $appointment->fee_amount,
                'currency' => $appointment->currency,
                'reference' => $reference,
                'initiated_by' => $actor->id,
                'paid_at' => now(),
            ]);

            $this->markPaid($appointment, PaymentStatus::Paid, AppointmentEvent::PaymentReceived, $actor, ActorType::Staff, null, ['method' => 'cash', 'amount' => (float) $payment->amount, 'reference' => $reference]);

            return $payment;
        });
    }

    public function waive(Appointment $appointment, User $actor, string $reason): Payment
    {
        if (! $this->settings->get('billing.allow_waivers')) {
            throw AppointmentException::rule('Fee waivers are disabled in the billing settings.');
        }

        $this->assertOutstanding($appointment);

        return DB::transaction(function () use ($appointment, $actor, $reason): Payment {
            $payment = $appointment->payments()->create([
                'patient_id' => $appointment->patient_id,
                'method' => PaymentMethod::Waiver,
                'status' => TransactionStatus::Success,
                'amount' => $appointment->fee_amount,
                'currency' => $appointment->currency,
                'result_desc' => $reason,
                'initiated_by' => $actor->id,
                'paid_at' => now(),
            ]);

            $this->markPaid($appointment, PaymentStatus::Waived, AppointmentEvent::PaymentWaived, $actor, ActorType::Staff, $reason, ['amount' => (float) $payment->amount]);

            return $payment;
        });
    }

    private function settle(Payment $payment, TransactionStatus $status, string $resultCode, ?string $resultDesc, ?string $receipt, ?array $raw): Payment
    {
        $payment->update([
            'status' => $status,
            'result_code' => $resultCode,
            'result_desc' => $resultDesc,
            'mpesa_receipt' => $receipt,
            'raw_callback' => $raw,
            'paid_at' => $status === TransactionStatus::Success ? now() : null,
        ]);

        if ($payment->bill_id !== null) {
            app(BillPayments::class)->applyResult($payment);

            return $payment->refresh();
        }

        $appointment = $payment->appointment()->lockForUpdate()->first();

        if ($status === TransactionStatus::Success) {
            $this->markPaid($appointment, PaymentStatus::Paid, AppointmentEvent::PaymentReceived, null, ActorType::System, null, [
                'method' => 'mpesa',
                'amount' => (float) $payment->amount,
                'receipt' => $receipt,
            ]);
        } elseif (! $appointment->payment_status->isSettled()) {
            Appointment::withoutAuditing(fn () => $appointment->update(['payment_status' => PaymentStatus::Failed]));
            $this->stateMachine->record($appointment, AppointmentEvent::PaymentFailed, $appointment->status, null, ActorType::System, $resultDesc, ['result_code' => $resultCode]);
        }

        return $payment->refresh();
    }

    /**
     * Settle the fee and move a pay-at-booking reservation on to approval/confirmation.
     *
     * @param  array<string, mixed>  $meta
     */
    private function markPaid(Appointment $appointment, PaymentStatus $paymentStatus, AppointmentEvent $event, ?User $actor, ActorType $actorType, ?string $reason, array $meta): void
    {
        Appointment::withoutAuditing(fn () => $appointment->update(['payment_status' => $paymentStatus, 'payment_due_at' => null]));

        if ($appointment->status === AppointmentStatus::PendingPayment) {
            $next = app(BookAppointment::class)->initialStatus($appointment->channel);

            $this->stateMachine->transition($appointment, $next, $event, $actor, $actorType, $reason, [
                'approved_at' => $next === AppointmentStatus::Approved ? now() : null,
            ], $meta);

            return;
        }

        if ($appointment->status === AppointmentStatus::Expired) {
            $reason = 'Payment received after the reservation expired. Please contact the patient to rebook or refund.';
        }

        $this->stateMachine->record($appointment, $event, $appointment->status, $actor, $actorType, $reason, $meta);
    }

    private function assertOutstanding(Appointment $appointment): void
    {
        if ($appointment->payment_status->isSettled() || (float) $appointment->fee_amount <= 0) {
            throw AppointmentException::rule('This appointment has no outstanding fee.');
        }

        if ($appointment->status->isTerminal() && $appointment->status !== AppointmentStatus::Completed) {
            throw AppointmentException::rule('Payments cannot be taken for an appointment that is '.strtolower($appointment->status->label()).'.');
        }
    }
}
