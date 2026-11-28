<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\Payment;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentPaymentControllerTest extends TestCase
{
    use RefreshDatabase;

    private function unpaid(array $attributes = []): Appointment
    {
        return Appointment::factory()->create(['fee_amount' => 1000, 'payment_status' => PaymentStatus::Unpaid, ...$attributes]);
    }

    public function test_receptionist_sends_stk_push_to_patient(): void
    {
        $this->enableMpesaPayments(['payment_timing' => 'at_reception']);
        $receptionist = $this->actingAsRole('receptionist');
        $appointment = $this->unpaid();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/payments/mpesa")
            ->assertOk()
            ->assertJsonPath('message', "M-Pesa prompt sent to the patient's phone.")
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.payment.initiated_by.name', $receptionist->name)
            ->assertJsonPath('data.appointment.fee.payment_status', 'pending');
    }

    public function test_invalid_phone_override_returns_422(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('receptionist');

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/mpesa", ['phone' => '12345'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_daraja_error_is_returned_as_422(): void
    {
        $this->enableMpesaPayments(stkResponse: ['errorMessage' => 'Bad Request - Invalid PhoneNumber']);
        $this->actingAsRole('receptionist');

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/mpesa")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Bad Request - Invalid PhoneNumber');
    }

    public function test_mpesa_disabled_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        Http::fake();

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/mpesa")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'M-Pesa payments are not enabled.');
    }

    public function test_cash_payment_settles_fee_and_unblocks_check_in(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
        $this->actingAsRole('receptionist');
        $appointment = $this->unpaid(['start_at' => CarbonImmutable::parse('2026-11-30 09:00'), 'end_at' => CarbonImmutable::parse('2026-11-30 09:30')]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/payments/cash", ['reference' => 'RCPT-0042'])
            ->assertOk()
            ->assertJsonPath('message', 'Cash payment recorded.')
            ->assertJsonPath('data.payment.method', 'cash')
            ->assertJsonPath('data.payment.reference', 'RCPT-0042')
            ->assertJsonPath('data.appointment.fee.payment_status', 'paid');

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();
    }

    public function test_paying_twice_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->unpaid(['payment_status' => PaymentStatus::Paid]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/payments/cash")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This appointment has no outstanding fee.');
    }

    public function test_accountant_waives_fee_with_reason(): void
    {
        $this->actingAsRole('accountant');
        $appointment = $this->unpaid();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/payments/waive", ['reason' => 'Hardship case'])
            ->assertOk()
            ->assertJsonPath('data.payment.method', 'waiver')
            ->assertJsonPath('data.appointment.fee.payment_status', 'waived');
    }

    public function test_waive_requires_reason_422(): void
    {
        $this->actingAsRole('accountant');

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/waive")
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'The reason field is required.');
    }

    public function test_waivers_disabled_returns_422(): void
    {
        app(Settings::class)->set('billing', ['allow_waivers' => false]);
        $this->actingAsRole('accountant');

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/waive", ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Fee waivers are disabled in the billing settings.');
    }

    public function test_waiving_a_pay_at_booking_reservation_moves_it_on(): void
    {
        $this->actingAsRole('hospital_admin');
        $appointment = $this->unpaid(['status' => AppointmentStatus::PendingPayment, 'channel' => 'public_web', 'payment_due_at' => now()->addMinutes(10)]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/payments/waive", ['reason' => 'Staff family'])->assertOk();

        $this->assertSame(AppointmentStatus::Pending, $appointment->fresh()->status);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'receptionist waives' => ['receptionist', 'waive'],
            'doctor takes cash' => ['doctor', 'cash'],
            'nurse sends stk' => ['nurse', 'mpesa'],
            'patient takes cash' => ['patient', 'cash'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_payment_permissions_get_403(string $role, string $action): void
    {
        $this->actingAsRole($role);

        $this->postJson("/api/v1/appointments/{$this->unpaid()->ulid}/payments/{$action}", ['reason' => 'x'])->assertForbidden();
    }

    public function test_appointment_shows_payment_history_and_collect_actions(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->unpaid();
        Payment::factory()->for($appointment)->create(['status' => 'failed', 'result_desc' => 'Request cancelled by user']);

        $this->getJson("/api/v1/appointments/{$appointment->ulid}")
            ->assertOk()
            ->assertJsonPath('data.payments.0.status', 'failed')
            ->assertJsonPath('data.payments.0.result_desc', 'Request cancelled by user')
            ->assertJsonFragment(['allowed_actions' => ['reschedule', 'cancel', 'collect_payment']]);
    }

    public function test_approval_sends_stk_push_in_on_approval_mode(): void
    {
        $this->enableMpesaPayments(['payment_timing' => 'on_approval']);
        $this->actingAsRole('receptionist');
        $appointment = $this->unpaid(['status' => AppointmentStatus::Pending, 'channel' => 'public_web']);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")
            ->assertOk()
            ->assertJsonPath('data.fee.payment_status', 'pending');

        $this->assertSame(1, Payment::count());
    }

    public function test_approval_does_not_charge_in_at_reception_mode(): void
    {
        $this->enableMpesaPayments(['payment_timing' => 'at_reception']);
        $this->actingAsRole('receptionist');
        $appointment = $this->unpaid(['status' => AppointmentStatus::Pending]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")->assertOk();

        $this->assertSame(0, Payment::count());
    }
}
