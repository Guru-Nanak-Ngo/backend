<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Consultation;
use App\Models\Drug;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Visit;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrescriptionControllerTest extends TestCase
{
    use RefreshDatabase;

    private Visit $visit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->visit = Visit::factory()->for(Patient::factory()->create(['phone' => '254712345678']))->create();
        Drug::factory()->create(['code' => 'AMOX500', 'name' => 'Amoxicillin', 'strength' => '500mg', 'form' => 'capsule', 'unit' => 'capsule', 'unit_price' => 15, 'stock_quantity' => 100]);
        Drug::factory()->create(['code' => 'PARA500', 'name' => 'Paracetamol', 'strength' => '500mg', 'form' => 'tablet', 'unit' => 'tablet', 'unit_price' => 2, 'stock_quantity' => 1000]);
        Drug::factory()->create(['code' => 'AMOXSYR', 'name' => 'Amoxicillin', 'strength' => '125mg/5ml', 'form' => 'suspension', 'unit' => 'bottle', 'unit_price' => 180, 'stock_quantity' => 3]);
    }

    private function billing(bool $enabled, string $timing = 'before_dispense', bool $blockCheckout = true): void
    {
        app(Settings::class)->set('pharmacy', ['billing_enabled' => $enabled, 'payment_timing' => $timing, 'block_checkout_with_balance' => $blockCheckout]);
    }

    private function prescribe(array $items = [['drug' => 'AMOX500', 'dose' => '500mg', 'frequency' => 'tds', 'duration_days' => 5]]): Prescription
    {
        $this->actingAsRole('doctor');
        $id = $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", ['items' => $items])->assertCreated()->json('data.id');
        $this->actingAsRole('pharmacist');

        return Prescription::query()->where('ulid', $id)->sole();
    }

    private function dispense(Prescription $prescription, array $body = []): TestResponse
    {
        return $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/dispense", $body);
    }

    private function stock(string $code): int
    {
        return Drug::query()->where('code', $code)->sole()->stock_quantity;
    }

    public function test_doctor_prescribes_and_quantity_is_worked_out(): void
    {
        $doctor = $this->actingAsRole('doctor');

        $response = $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", [
            'items' => [
                ['drug' => 'amox500', 'dose' => '500mg', 'frequency' => 'three times a day', 'duration_days' => 5, 'instructions' => 'Complete the course'],
                ['drug' => 'PARA500', 'dose' => '1g', 'dose_units' => 2, 'frequency' => 'QID', 'duration_days' => 3],
                ['drug' => 'AMOXSYR', 'frequency' => 'tds', 'duration_days' => 5],
            ],
            'notes' => 'Tonsillitis',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.prescribed_by', $doctor->name)
            ->assertJsonPath('data.items.0.drug_name', 'Amoxicillin 500mg capsule')
            ->assertJsonPath('data.items.0.frequency', 'tds')
            ->assertJsonPath('data.items.0.quantity', 15)
            ->assertJsonPath('data.items.1.quantity', 24)
            ->assertJsonPath('data.items.2.quantity', 1)
            ->assertJsonPath('data.items.0.drug.in_stock', true);

        $this->assertMatchesRegularExpression('/^RX-\d{6}$/', $response->json('data.prescription_no'));
        $this->assertSame("Prescription {$response->json('data.prescription_no')} sent to the pharmacy.", $response->json('message'));
        $this->assertCount(3, AuditLog::query()->where('event', 'prescription_created')->sole()->new_values['items']);
    }

    public function test_quantity_is_required_when_it_cannot_be_worked_out(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", ['items' => [['drug' => 'PARA500', 'frequency' => 'prn']]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['items.0.quantity' => ['Enter the quantity to dispense for Paracetamol 500mg tablet.']]);
    }

    public function test_unknown_drug_returns_422(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", ['items' => [['drug' => 'NOPE', 'quantity' => 1]]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['items.0.drug' => ['Unknown or inactive drug: NOPE.']]);
    }

    public function test_item_needs_a_catalogue_drug_or_a_name(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", ['items' => [['quantity' => 1]]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['items.0.drug_name' => ['Pick a drug from the catalogue or type its name.']]);
    }

    public function test_cannot_prescribe_for_checked_out_visit(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson('/api/v1/visits/'.Visit::factory()->checkedOut()->create()->ulid.'/prescriptions', ['items' => [['drug' => 'PARA500', 'quantity' => 10]]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Prescriptions can only be written for a patient with an active visit.');
    }

    public function test_billing_off_pharmacist_dispenses_and_stock_drops(): void
    {
        $this->billing(false);
        $prescription = $this->prescribe();

        $this->getJson('/api/v1/prescriptions')
            ->assertOk()
            ->assertJsonPath('data.0.id', $prescription->ulid)
            ->assertJsonPath('data.0.billing.enabled', false)
            ->assertJsonPath('data.0.allowed_actions', ['dispense']);

        $this->dispense($prescription)
            ->assertOk()
            ->assertJsonPath('message', 'Drugs dispensed.')
            ->assertJsonPath('data.status', 'dispensed')
            ->assertJsonPath('data.items.0.quantity_dispensed', 15);

        $this->assertSame(85, $this->stock('AMOX500'));
        $this->assertSame($prescription->prescription_no, Drug::query()->where('code', 'AMOX500')->sole()->movements()->sole()->reference);
        $this->assertSame(0, Bill::count());
        $this->getJson('/api/v1/prescriptions')->assertJsonCount(0, 'data');
    }

    public function test_pharmacist_can_substitute_and_change_quantity(): void
    {
        $prescription = $this->prescribe();
        $item = $prescription->items()->sole();

        $this->dispense($prescription, ['items' => [['id' => $item->ulid, 'drug' => 'AMOXSYR', 'quantity' => 1, 'note' => 'Patient cannot swallow capsules']]])
            ->assertOk()
            ->assertJsonPath('data.items.0.substitute.code', 'AMOXSYR')
            ->assertJsonPath('data.items.0.quantity_dispensed', 1)
            ->assertJsonPath('data.items.0.pharmacist_note', 'Patient cannot swallow capsules');

        $this->assertSame([100, 2], [$this->stock('AMOX500'), $this->stock('AMOXSYR')]);
    }

    public function test_drug_not_stocked_is_marked_buy_outside(): void
    {
        $prescription = $this->prescribe([
            ['drug' => 'PARA500', 'quantity' => 10],
            ['drug_name' => 'Esomeprazole 40mg', 'frequency' => 'od', 'duration_days' => 14],
        ]);

        $this->dispense($prescription)
            ->assertOk()
            ->assertJsonPath('message', 'Dispensed. Some items were not given; the patient has been told where to get them.')
            ->assertJsonPath('data.status', 'partially_dispensed')
            ->assertJsonPath('data.items.1.in_catalogue', false)
            ->assertJsonPath('data.items.1.status', 'not_dispensed')
            ->assertJsonPath('data.items.1.pharmacist_note', 'Not stocked by the hospital pharmacy. Buy outside.');
    }

    public function test_quantity_zero_skips_an_item(): void
    {
        $prescription = $this->prescribe([['drug' => 'PARA500', 'quantity' => 10], ['drug' => 'AMOX500', 'quantity' => 15]]);
        $amox = $prescription->items()->get()[1];

        $this->dispense($prescription, ['items' => [['id' => $amox->ulid, 'quantity' => 0, 'note' => 'Patient has some at home']]])
            ->assertOk()
            ->assertJsonPath('data.items.1.status', 'not_dispensed');
        $this->assertSame(100, $this->stock('AMOX500'));
    }

    public function test_cannot_dispense_more_than_in_stock(): void
    {
        $prescription = $this->prescribe([['drug' => 'AMOXSYR', 'quantity' => 5]]);

        $this->dispense($prescription)
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['items.0.quantity' => ['Only 3 bottles of Amoxicillin 125mg/5ml suspension in stock. Dispense fewer or mark it not dispensed (quantity 0).']]);
        $this->assertSame(3, $this->stock('AMOXSYR'));
    }

    public function test_cannot_dispense_twice(): void
    {
        $prescription = $this->prescribe();
        $this->dispense($prescription)->assertOk();

        $this->dispense($prescription)->assertUnprocessable()->assertJsonPath('message', 'This prescription is dispensed.');
        $this->assertSame(85, $this->stock('AMOX500'));
    }

    public function test_unknown_item_in_plan_returns_422(): void
    {
        $prescription = $this->prescribe();

        $this->dispense($prescription, ['items' => [['id' => 'nope', 'quantity' => 1]]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.items.0', 'Item nope is not on this prescription.');
    }

    public function test_pay_before_dispense_flow_with_cash(): void
    {
        $this->billing(true, 'before_dispense');
        $prescription = $this->prescribe([['drug' => 'AMOX500', 'quantity' => 15], ['drug' => 'PARA500', 'quantity' => 10]]);

        $this->getJson("/api/v1/prescriptions/{$prescription->ulid}")
            ->assertJsonPath('data.allowed_actions', ['charge'])
            ->assertJsonPath('data.dispense_blocked_reason', 'Confirm the items and charge the bill before dispensing.');
        $this->dispense($prescription)->assertUnprocessable()->assertJsonPath('message', 'Confirm the items and charge the bill before dispensing.');

        $billId = $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")
            ->assertOk()
            ->assertJsonPath('message', 'KES 245 added to the bill. Collect payment, then dispense.')
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.billing.amount_due', 245)
            ->assertJsonPath('data.allowed_actions', ['charge', 'collect_payment'])
            ->json('data.bill_id');

        $this->dispense($prescription)->assertUnprocessable()->assertJsonPath('message', 'Payment of KES 245 is required before dispensing.');

        $this->postJson("/api/v1/bills/{$billId}/payments/cash")->assertOk()->assertJsonPath('data.bill.status', 'settled');

        $this->getJson("/api/v1/prescriptions/{$prescription->ulid}")->assertJsonPath('data.allowed_actions', ['dispense']);
        $this->dispense($prescription)->assertOk()->assertJsonPath('data.status', 'dispensed');
        $this->assertSame([85, 990], [$this->stock('AMOX500'), $this->stock('PARA500')]);
    }

    public function test_charge_records_substitution_and_dispense_uses_charged_plan(): void
    {
        $this->billing(true, 'before_dispense');
        $prescription = $this->prescribe();
        $item = $prescription->items()->sole();

        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge", ['items' => [['id' => $item->ulid, 'drug' => 'AMOXSYR', 'quantity' => 1]]])
            ->assertOk()
            ->assertJsonPath('data.billing.amount_due', 180);
        $bill = Bill::query()->sole();
        $this->assertSame('Amoxicillin 125mg/5ml suspension', $bill->items()->sole()->description);

        $this->postJson("/api/v1/bills/{$bill->ulid}/payments/cash")->assertOk();
        $this->dispense($prescription, ['items' => [['id' => $item->ulid, 'quantity' => 50]]])->assertOk()->assertJsonPath('data.items.0.quantity_dispensed', 1);

        $this->assertSame([100, 2], [$this->stock('AMOX500'), $this->stock('AMOXSYR')]);
    }

    public function test_recharging_before_payment_replaces_the_lines(): void
    {
        $this->billing(true, 'before_dispense');
        $prescription = $this->prescribe();
        $item = $prescription->items()->sole();
        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")->assertOk();

        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge", ['items' => [['id' => $item->ulid, 'quantity' => 10]]])
            ->assertOk()->assertJsonPath('data.billing.amount_due', 150);

        $this->assertSame(150.0, (float) Bill::query()->sole()->total);
    }

    public function test_mpesa_payment_unlocks_dispensing(): void
    {
        $this->billing(true, 'before_dispense');
        $this->enableMpesaPayments();
        $prescription = $this->prescribe();
        $billId = $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")->json('data.bill_id');

        $this->postJson("/api/v1/bills/{$billId}/payments/mpesa")->assertOk();
        $this->postJson('/api/v1/payments/mpesa/callback/'.app(Settings::class)->mpesaCallbackToken(), $this->mpesaCallback(Payment::query()->sole()->checkout_request_id, amount: 225))->assertOk();

        $this->dispense($prescription)->assertOk()->assertJsonPath('data.status', 'dispensed');
    }

    public function test_waived_bill_unlocks_dispensing(): void
    {
        $this->billing(true, 'before_dispense');
        $prescription = $this->prescribe();
        $billId = $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")->json('data.bill_id');
        $this->actingAsRole('hospital_admin');
        $this->postJson("/api/v1/bills/{$billId}/payments/waive", ['reason' => 'Staff'])->assertOk();
        $this->actingAsRole('pharmacist');

        $this->dispense($prescription)->assertOk();
    }

    public function test_bill_to_visit_dispenses_now_and_bills_what_was_given(): void
    {
        $this->billing(true, 'at_checkout');
        $prescription = $this->prescribe([['drug' => 'AMOX500', 'quantity' => 15], ['drug_name' => 'Esomeprazole 40mg', 'quantity' => 14]]);

        $this->getJson("/api/v1/prescriptions/{$prescription->ulid}")->assertJsonPath('data.allowed_actions', ['charge', 'dispense']);
        $this->dispense($prescription)->assertOk()->assertJsonPath('data.status', 'partially_dispensed');

        $bill = Bill::query()->sole();
        $this->assertSame(['open', 225.0], [$bill->status->value, $bill->balance()]);
        $this->assertSame(1, $bill->items()->count());
    }

    public function test_charge_is_refused_when_billing_is_off(): void
    {
        $this->billing(false);
        $prescription = $this->prescribe();

        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Pharmacy billing is turned off. Dispense directly.');
    }

    public function test_doctor_cancels_and_unpaid_charges_are_removed(): void
    {
        $this->billing(true);
        $prescription = $this->prescribe();
        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")->assertOk();
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/cancel", ['reason' => 'Wrong patient'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.items.0.status', 'cancelled');

        $this->assertSame(0.0, (float) Bill::query()->sole()->total);
    }

    public function test_paid_prescription_cannot_be_cancelled(): void
    {
        $this->billing(true);
        $prescription = $this->prescribe();
        $billId = $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/charge")->json('data.bill_id');
        $this->postJson("/api/v1/bills/{$billId}/payments/cash")->assertOk();
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/cancel", ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'These items are already paid and can no longer be changed.');
    }

    public function test_doctor_sees_prescriptions_for_visit_and_patient(): void
    {
        $this->prescribe();
        $this->actingAsRole('doctor');

        $this->getJson("/api/v1/visits/{$this->visit->ulid}/prescriptions")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/patients/{$this->visit->patient->ulid}/prescriptions")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_patient_sees_only_own_prescriptions(): void
    {
        $this->prescribe();
        $other = Visit::factory()->create();
        $this->actingAsRole('doctor');
        $this->postJson("/api/v1/visits/{$other->ulid}/prescriptions", ['items' => [['drug' => 'PARA500', 'quantity' => 10]]])->assertCreated();
        $user = $this->actingAsRole('patient');
        $this->visit->patient->update(['user_id' => $user->id]);

        $this->getJson('/api/v1/me/prescriptions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.allowed_actions', []);
    }

    public function test_prescription_draft_from_consultation_notes(): void
    {
        $consultation = Consultation::factory()->create(['final_notes' => ['medications' => [
            ['name' => 'Amoxicillin', 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'three times a day', 'duration' => '5 days'],
            ['name' => 'Zinc', 'dose' => '20mg', 'route' => 'oral', 'frequency' => 'once daily', 'duration' => '2 weeks'],
        ]]]);
        $this->actingAsRole('doctor');

        $this->getJson("/api/v1/consultations/{$consultation->ulid}/prescription-draft")
            ->assertOk()
            ->assertJsonPath('message', 'Review each drug, dose and quantity before sending to the pharmacy.')
            ->assertJsonPath('data.items.0.drug.code', 'AMOX500')
            ->assertJsonPath('data.items.0.frequency', 'tds')
            ->assertJsonPath('data.items.0.duration_days', 5)
            ->assertJsonPath('data.items.0.quantity', 15)
            ->assertJsonPath('data.items.1.drug', null)
            ->assertJsonPath('data.items.1.drug_name', 'Zinc')
            ->assertJsonPath('data.items.1.duration_days', 14);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'pharmacist prescribes' => ['pharmacist', 'prescribe'],
            'doctor dispenses' => ['doctor', 'dispense'],
            'nurse dispenses' => ['nurse', 'dispense'],
            'receptionist views queue' => ['receptionist', 'queue'],
            'pharmacist cancels' => ['pharmacist', 'cancel'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_are_enforced(string $role, string $action): void
    {
        $prescription = $this->prescribe();
        $this->actingAsRole($role);

        match ($action) {
            'prescribe' => $this->postJson("/api/v1/visits/{$this->visit->ulid}/prescriptions", ['items' => [['drug' => 'PARA500', 'quantity' => 1]]])->assertForbidden(),
            'dispense' => $this->dispense($prescription)->assertForbidden(),
            'queue' => $this->getJson('/api/v1/prescriptions')->assertForbidden(),
            'cancel' => $this->postJson("/api/v1/prescriptions/{$prescription->ulid}/cancel", ['reason' => 'x'])->assertForbidden(),
        };
    }
}
