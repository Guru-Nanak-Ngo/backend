<?php

namespace Tests\Feature\Services\Payments;

use App\Enums\ActorType;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Appointment;
use App\Models\Payment;
use App\Services\Payments\AppointmentPayments;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AppointmentPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private function service(): AppointmentPayments
    {
        return app(AppointmentPayments::class);
    }

    private function unpaid(AppointmentStatus $status = AppointmentStatus::PendingPayment, AppointmentChannel $channel = AppointmentChannel::PublicWeb): Appointment
    {
        return Appointment::factory()->status($status)->create([
            'channel' => $channel,
            'fee_amount' => 1000,
            'payment_status' => PaymentStatus::Unpaid,
            'payment_due_at' => $status === AppointmentStatus::PendingPayment ? now()->addMinutes(15) : null,
        ]);
    }

    private function requestAndGetPayment(Appointment $appointment): Payment
    {
        return $this->service()->requestMpesa($appointment, null, null, ActorType::Patient);
    }

    public function test_request_creates_pending_payment_and_timeline_entry(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();

        $payment = $this->requestAndGetPayment($appointment);

        $this->assertSame(TransactionStatus::Pending, $payment->status);
        $this->assertSame($appointment->patient->phone, $payment->phone);
        $this->assertSame('sandbox', $payment->environment);
        $this->assertSame(PaymentStatus::Pending, $appointment->fresh()->payment_status);
        $this->assertSame('payment_requested', $appointment->statusChanges()->get()->last()->event->value);
    }

    public function test_successful_callback_pays_and_moves_reservation_to_approval(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);

        $this->service()->handleCallback($this->mpesaCallback($payment->checkout_request_id, receipt: 'TKR1ABC2DE'));

        $payment->refresh();
        $this->assertSame(TransactionStatus::Success, $payment->status);
        $this->assertSame('TKR1ABC2DE', $payment->mpesa_receipt);
        $this->assertNotNull($payment->paid_at);
        $fresh = $appointment->fresh();
        $this->assertSame(AppointmentStatus::Pending, $fresh->status);
        $this->assertSame(PaymentStatus::Paid, $fresh->payment_status);
        $this->assertNull($fresh->payment_due_at);
    }

    public function test_paid_reservation_is_confirmed_when_public_approval_is_off(): void
    {
        $this->enableMpesaPayments();
        app(Settings::class)->set('appointments', ['require_approval_public' => false]);
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);

        $this->service()->handleCallback($this->mpesaCallback($payment->checkout_request_id));

        $this->assertSame(AppointmentStatus::Approved, $appointment->fresh()->status);
        $this->assertNotNull($appointment->fresh()->approved_at);
    }

    public function test_duplicate_callback_is_ignored(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);
        $callback = $this->mpesaCallback($payment->checkout_request_id);

        $this->service()->handleCallback($callback);
        $this->service()->handleCallback($callback);

        $this->assertSame(1, $appointment->statusChanges()->where('event', 'payment_received')->count());
    }

    /**
     * @return array<string, array{int, TransactionStatus}>
     */
    public static function failures(): array
    {
        return [
            'cancelled by user' => [1032, TransactionStatus::Cancelled],
            'timeout' => [1037, TransactionStatus::Timeout],
            'insufficient funds' => [1, TransactionStatus::Failed],
        ];
    }

    #[DataProvider('failures')]
    public function test_failed_callback_marks_payment_and_allows_retry(int $code, TransactionStatus $expected): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);

        $this->service()->handleCallback($this->mpesaCallback($payment->checkout_request_id, $code));

        $this->assertSame($expected, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::Failed, $appointment->fresh()->payment_status);
        $this->assertSame(AppointmentStatus::PendingPayment, $appointment->fresh()->status);

        $this->travel(2)->minutes();
        $this->assertSame(TransactionStatus::Pending, $this->requestAndGetPayment($appointment->fresh())->status);
    }

    public function test_unknown_checkout_request_is_ignored(): void
    {
        $this->assertNull($this->service()->handleCallback($this->mpesaCallback('ws_CO_unknown')));
        $this->assertNull($this->service()->handleCallback(['nonsense' => true]));
    }

    public function test_second_prompt_within_cooldown_returns_409(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $this->requestAndGetPayment($appointment);

        try {
            $this->requestAndGetPayment($appointment->fresh());
            $this->fail('Expected 409');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame('A payment request was just sent. Please check your phone or try again in a minute.', $exception->getMessage());
        }
    }

    public function test_payment_after_expiry_is_recorded_and_flagged(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);
        $appointment->update(['status' => AppointmentStatus::Expired]);

        $this->service()->handleCallback($this->mpesaCallback($payment->checkout_request_id));

        $change = $appointment->statusChanges()->get()->last();
        $this->assertSame('payment_received', $change->event->value);
        $this->assertSame('Payment received after the reservation expired. Please contact the patient to rebook or refund.', $change->reason);
        $this->assertSame(AppointmentStatus::Expired, $appointment->fresh()->status);
    }

    public function test_query_settles_a_payment_whose_callback_was_missed(): void
    {
        $this->enableMpesaPayments();
        $appointment = $this->unpaid();
        $payment = $this->requestAndGetPayment($appointment);
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.'])]);

        $this->service()->query($payment);

        $this->assertSame(TransactionStatus::Success, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $appointment->fresh()->payment_status);
    }

    public function test_settled_appointment_cannot_be_charged_again(): void
    {
        $this->enableMpesaPayments();
        $appointment = Appointment::factory()->create(['fee_amount' => 1000, 'payment_status' => PaymentStatus::Paid]);

        $this->expectExceptionMessage('This appointment has no outstanding fee.');

        $this->requestAndGetPayment($appointment);
    }

    public function test_request_if_due_sends_prompt_for_pay_at_booking_reservations_only(): void
    {
        $this->enableMpesaPayments();

        $this->assertNotNull($this->service()->requestIfDue($this->unpaid(), 'booking'));
        $this->assertNull($this->service()->requestIfDue($this->unpaid(AppointmentStatus::Approved, AppointmentChannel::Staff), 'booking'));
        $this->assertNull($this->service()->requestIfDue($this->unpaid(AppointmentStatus::Approved), 'approval'));
    }

    public function test_request_if_due_on_approval_mode(): void
    {
        $this->enableMpesaPayments(['payment_timing' => 'on_approval']);

        $this->assertNotNull($this->service()->requestIfDue($this->unpaid(AppointmentStatus::Approved), 'approval'));
    }

    public function test_request_if_due_swallows_daraja_errors_and_records_failure(): void
    {
        $this->enableMpesaPayments(stkResponse: ['errorMessage' => 'Bad Request - Invalid PhoneNumber']);
        $appointment = $this->unpaid();

        $this->assertNull($this->service()->requestIfDue($appointment, 'booking'));

        $change = $appointment->statusChanges()->get()->last();
        $this->assertSame('payment_failed', $change->event->value);
        $this->assertSame('Bad Request - Invalid PhoneNumber', $change->reason);
    }

    public function test_request_if_due_does_nothing_when_mpesa_is_disabled(): void
    {
        $this->enableMpesaPayments();
        app(Settings::class)->set('mpesa', ['enabled' => false]);

        $this->assertNull($this->service()->requestIfDue($this->unpaid(), 'booking'));
        Http::assertNothingSent();
    }
}
