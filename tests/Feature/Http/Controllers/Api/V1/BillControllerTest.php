<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\BillCategory;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Drug;
use App\Models\Payment;
use App\Models\Visit;
use App\Services\Billing\VisitBilling;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BillControllerTest extends TestCase
{
    use RefreshDatabase;

    private Visit $visit;

    private Bill $bill;

    protected function setUp(): void
    {
        parent::setUp();

        $this->visit = Visit::factory()->create();
        $this->bill = $this->charge([['description' => 'Amoxicillin 500mg capsule', 'quantity' => 15, 'unit_price' => 15]]);
    }

    private function charge(array $lines): Bill
    {
        $billing = app(VisitBilling::class);

        return $billing->replaceLines($billing->billFor($this->visit), BillCategory::Pharmacy, [], $lines, null);
    }

    private function callbackUrl(): string
    {
        return '/api/v1/payments/mpesa/callback/'.app(Settings::class)->mpesaCallbackToken();
    }

    public function test_visit_bill_shows_lines_totals_and_actions(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson("/api/v1/visits/{$this->visit->ulid}/bill")
            ->assertOk()
            ->assertJsonPath('data.bill_no', $this->bill->bill_no)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.total', 225)
            ->assertJsonPath('data.balance', 225)
            ->assertJsonPath('data.items.0.amount', 225)
            ->assertJsonPath('data.items.0.paid', false)
            ->assertJsonPath('data.allowed_actions', ['pay_mpesa', 'pay_cash']);
        $this->assertMatchesRegularExpression('/^BILL-\d{6}$/', $this->bill->bill_no);
    }

    public function test_visit_without_charges_returns_404(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/visits/'.Visit::factory()->create()->ulid.'/bill')
            ->assertNotFound()
            ->assertJsonPath('message', 'This visit has no charges yet.');
    }

    public function test_cash_payment_settles_the_bill(): void
    {
        $this->actingAsRole('pharmacist');

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash", ['reference' => 'RCPT-77'])
            ->assertOk()
            ->assertJsonPath('message', 'Cash payment recorded.')
            ->assertJsonPath('data.payment.amount', 225)
            ->assertJsonPath('data.bill.status', 'settled')
            ->assertJsonPath('data.bill.balance', 0)
            ->assertJsonPath('data.bill.items.0.paid', true)
            ->assertJsonPath('data.bill.allowed_actions', []);

        $this->assertEquals(['method' => 'cash', 'amount' => 225, 'reference' => 'RCPT-77'], AuditLog::query()->where('event', 'bill_payment_received')->sole()->new_values);
    }

    public function test_paying_a_settled_bill_returns_422(): void
    {
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")->assertOk();

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This bill has nothing outstanding.');
    }

    public function test_new_charges_after_payment_reopen_the_bill_for_the_difference(): void
    {
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")->assertOk();

        $this->charge([['description' => 'Paracetamol 500mg tablet', 'quantity' => 10, 'unit_price' => 2]]);

        $this->getJson("/api/v1/bills/{$this->bill->ulid}")
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.total', 245)
            ->assertJsonPath('data.paid', 225)
            ->assertJsonPath('data.balance', 20);
    }

    public function test_paid_lines_cannot_be_replaced(): void
    {
        $drug = Drug::factory()->create();
        $billing = app(VisitBilling::class);
        $billing->replaceLines($this->bill, BillCategory::Pharmacy, [$drug], [['description' => 'x', 'quantity' => 1, 'unit_price' => 5, 'source' => $drug]], null);
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")->assertOk();

        $this->expectExceptionMessage('These items are already paid and can no longer be changed.');
        $billing->replaceLines($this->bill->fresh(), BillCategory::Pharmacy, [$drug], [], null);
    }

    public function test_mpesa_prompt_and_callback_settle_the_bill(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('pharmacist');

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/mpesa", ['phone' => '0712 345 678'])
            ->assertOk()
            ->assertJsonPath('message', "M-Pesa prompt sent to the patient's phone.")
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.bill.status', 'open');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpush') && $request['Amount'] === 225 && $request['TransactionDesc'] === 'Hospital bill');

        $payment = Payment::query()->sole();
        $this->postJson($this->callbackUrl(), $this->mpesaCallback($payment->checkout_request_id, amount: 225))->assertOk();

        $this->assertSame('settled', $this->bill->fresh()->status->value);
        $this->assertSame('success', $payment->fresh()->status->value);
        $this->assertNull($payment->fresh()->appointment_id);
    }

    public function test_failed_mpesa_callback_leaves_the_bill_open(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/mpesa")->assertOk();

        $this->postJson($this->callbackUrl(), $this->mpesaCallback(Payment::query()->sole()->checkout_request_id, resultCode: 1032))->assertOk();

        $this->assertSame('open', $this->bill->fresh()->status->value);
        $this->assertSame(225.0, $this->bill->fresh()->balance());
    }

    public function test_pending_mpesa_prompt_blocks_cash_and_bill_changes(): void
    {
        $this->enableMpesaPayments();
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/mpesa")->assertOk();

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")
            ->assertConflict()
            ->assertJsonPath('message', 'An M-Pesa payment for this bill is in progress. Wait for it to complete before changing the bill.');
    }

    public function test_admin_waives_the_balance(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/waive", ['reason' => 'Charity case'])
            ->assertOk()
            ->assertJsonPath('data.bill.status', 'settled')
            ->assertJsonPath('data.bill.waived', 225)
            ->assertJsonPath('data.bill.paid', 0);

        $this->assertSame('Charity case', AuditLog::query()->where('event', 'bill_waived')->sole()->new_values['reason']);
    }

    public function test_waivers_can_be_disabled(): void
    {
        app(Settings::class)->set('billing', ['allow_waivers' => false]);
        $this->actingAsRole('hospital_admin');

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/waive", ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Fee waivers are disabled in the billing settings.');
    }

    public function test_pharmacist_cannot_waive(): void
    {
        $this->actingAsRole('pharmacist');

        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/waive", ['reason' => 'x'])->assertForbidden();
    }

    public function test_doctor_cannot_see_bills(): void
    {
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/bills')->assertForbidden();
    }

    public function test_payments_ledger_shows_bill_payments(): void
    {
        $this->actingAsRole('pharmacist');
        $this->postJson("/api/v1/bills/{$this->bill->ulid}/payments/cash")->assertOk();
        $this->actingAsRole('accountant');

        $this->getJson('/api/v1/payments')
            ->assertOk()
            ->assertJsonPath('data.0.bill.bill_no', $this->bill->bill_no)
            ->assertJsonPath('data.0.appointment', null);
    }

    public function test_bill_list_filters_open_bills(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/bills?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/bills?status=settled')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_patient_sees_own_bills_only(): void
    {
        $user = $this->actingAsRole('patient');
        $this->visit->patient->update(['user_id' => $user->id]);
        $other = Visit::factory()->create();
        app(VisitBilling::class)->billFor($other);

        $this->getJson('/api/v1/me/bills')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.bill_no', $this->bill->bill_no);
    }
}
