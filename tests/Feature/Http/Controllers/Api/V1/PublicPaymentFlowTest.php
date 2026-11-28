<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Payment;
use App\Models\Practitioner;
use App\Services\BookingManageToken;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Patient books on the public page, receives an STK push, pays, and the booking moves on.
 */
class PublicPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $department = Department::factory()->create(['slug' => 'dental']);
        Practitioner::factory()->for($department)->workingDays([1], '08:00', '10:00')->create();
        AppointmentFee::factory()->create(['department_id' => $department->id, 'amount' => 1500]);
        $this->enableMpesaPayments();
    }

    private function book(): array
    {
        $response = $this->postJson('/api/v1/public/appointments', [
            'first_name' => 'Amina', 'last_name' => 'Odhiambo', 'date_of_birth' => '1994-07-21', 'phone' => '0712345678',
            'department' => 'dental', 'start_at' => '2026-11-30T09:00:00+03:00', 'consent' => true,
        ])->assertCreated();

        return [$response->json('data.appointment.reference'), $response->json('data.manage_token'), $response];
    }

    public function test_pay_at_booking_sends_stk_push_immediately(): void
    {
        [, , $response] = $this->book();

        $response->assertJsonPath('data.appointment.status.value', 'pending_payment')
            ->assertJsonPath('data.appointment.fee.amount', 1500)
            ->assertJsonPath('data.appointment.fee.payment_status', 'pending')
            ->assertJsonPath('data.appointment.fee.payment_due_at', '2026-11-29T12:15:00+03:00');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'stkpush')
            && $request['PhoneNumber'] === '254712345678'
            && $request['Amount'] === 1500
            && str_starts_with($request['AccountReference'], 'GNH'));
    }

    public function test_booking_still_succeeds_when_stk_push_fails(): void
    {
        Http::swap(new Factory);
        $this->enableMpesaPayments(stkResponse: ['errorMessage' => 'Service unavailable']);

        [, , $response] = $this->book();

        $response->assertJsonPath('data.appointment.status.value', 'pending_payment')
            ->assertJsonPath('data.appointment.fee.payment_status', 'unpaid');
    }

    public function test_payment_status_reflects_successful_callback(): void
    {
        [$reference, $token] = $this->book();
        $payment = Payment::query()->sole();
        $this->postJson('/api/v1/payments/mpesa/callback/'.app(Settings::class)->mpesaCallbackToken(), $this->mpesaCallback($payment->checkout_request_id, receipt: 'TKRPAID001'));

        $this->getJson("/api/v1/public/appointments/{$reference}/payment-status", [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('data.appointment.status.value', 'pending')
            ->assertJsonPath('data.appointment.fee.payment_status', 'paid')
            ->assertJsonPath('data.payment.status', 'success')
            ->assertJsonPath('data.payment.receipt', 'TKRPAID001')
            ->assertJsonPath('data.payment.phone', '2547•••••678');
    }

    public function test_payment_status_queries_daraja_when_callback_is_late(): void
    {
        [$reference, $token] = $this->book();
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'])]);
        $this->travel(45)->seconds();

        $this->getJson("/api/v1/public/appointments/{$reference}/payment-status", [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'cancelled')
            ->assertJsonPath('data.payment.message', 'Request cancelled by user')
            ->assertJsonPath('data.appointment.fee.payment_status', 'failed');
    }

    public function test_patient_retries_payment_with_another_number(): void
    {
        [$reference, $token] = $this->book();
        $this->travel(2)->minutes();

        $this->postJson("/api/v1/public/appointments/{$reference}/pay", ['phone' => '0799 888 777'], [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('message', 'Check your phone and enter your M-Pesa PIN to complete the payment.')
            ->assertJsonPath('data.payment.phone', '2547•••••777');

        $this->assertSame(2, Payment::count());
    }

    public function test_retry_inside_cooldown_returns_409(): void
    {
        [$reference, $token] = $this->book();

        $this->postJson("/api/v1/public/appointments/{$reference}/pay", [], [BookingManageToken::HEADER => $token])
            ->assertStatus(409);
    }

    public function test_pay_requires_manage_token_401(): void
    {
        [$reference] = $this->book();

        $this->postJson("/api/v1/public/appointments/{$reference}/pay")->assertUnauthorized();
    }

    public function test_reservation_is_not_expired_while_patient_enters_pin(): void
    {
        [$reference, $token] = $this->book();
        $this->travel(16)->minutes();
        Payment::query()->update(['created_at' => now()->subSeconds(30)]);
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['errorMessage' => 'The transaction is being processed'], 500)]);

        $this->getJson("/api/v1/public/appointments/{$reference}/payment-status", [BookingManageToken::HEADER => $token])
            ->assertJsonPath('data.appointment.status.value', 'pending_payment');
    }

    public function test_unpaid_reservation_expires_after_window(): void
    {
        [$reference, $token] = $this->book();
        $this->travel(20)->minutes();
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['errorMessage' => 'still processing'], 500)]);

        $this->getJson("/api/v1/public/appointments/{$reference}/payment-status", [BookingManageToken::HEADER => $token])
            ->assertJsonPath('data.appointment.status.value', 'expired');

        $this->assertSame(AppointmentStatus::Expired, Appointment::query()->sole()->status);
    }
}
