<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountant_lists_ledger_with_collected_total(): void
    {
        $this->actingAsRole('accountant');
        Payment::factory()->create(['status' => 'success', 'amount' => 1000, 'mpesa_receipt' => 'TKR1']);
        Payment::factory()->create(['status' => 'success', 'method' => 'cash', 'amount' => 500, 'checkout_request_id' => null]);
        Payment::factory()->create(['status' => 'success', 'method' => 'waiver', 'amount' => 800, 'checkout_request_id' => null]);
        Payment::factory()->create(['status' => 'failed', 'amount' => 700]);

        $this->getJson('/api/v1/payments')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.totals.collected', 1500)
            ->assertJsonMissingPath('data.0.raw_callback');
    }

    public function test_ledger_filters_by_status_method_and_receipt(): void
    {
        $this->actingAsRole('accountant');
        $match = Payment::factory()->create(['status' => 'success', 'mpesa_receipt' => 'TKRFIND01']);
        Payment::factory()->create(['status' => 'failed']);

        $this->getJson('/api/v1/payments?status=success&method=mpesa')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/payments?q=tkrfind01')->assertOk()->assertJsonPath('data.0.id', $match->ulid);
    }

    public function test_ledger_date_range_uses_nairobi_days(): void
    {
        $this->actingAsRole('accountant');
        $this->travelTo(CarbonImmutable::parse('2026-11-28 23:30'));
        Payment::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2026-11-29 08:00'));
        Payment::factory()->create();

        $this->getJson('/api/v1/payments?from=2026-11-29&to=2026-11-29')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_doctor_cannot_view_ledger_403(): void
    {
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/payments')->assertForbidden();
    }

    public function test_query_updates_pending_payment(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('receptionist');
        $appointment = Appointment::factory()->create(['fee_amount' => 1000, 'payment_status' => PaymentStatus::Pending]);
        $payment = Payment::factory()->for($appointment)->create();
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.'])]);

        $this->postJson("/api/v1/payments/{$payment->ulid}/query")
            ->assertOk()
            ->assertJsonPath('message', 'Payment status updated.')
            ->assertJsonPath('data.status', 'success');

        $this->assertSame(PaymentStatus::Paid, $appointment->fresh()->payment_status);
    }

    public function test_query_without_final_result_says_so(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('receptionist');
        $payment = Payment::factory()->create();
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], 500)]);

        $this->postJson("/api/v1/payments/{$payment->ulid}/query")
            ->assertOk()
            ->assertJsonPath('message', 'M-Pesa has not completed this payment yet.')
            ->assertJsonPath('data.status', 'pending');
    }
}
