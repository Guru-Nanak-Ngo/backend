<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\BillCategory;
use App\Enums\LabPriority;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Drug;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\TagAssignment;
use App\Models\User;
use App\Models\Visit;
use App\Services\Billing\VisitBilling;
use App\Services\Lab\LabWorkflow;
use App\Services\Pharmacy\PrescriptionWorkflow;
use App\Services\Settings;
use App\Services\Tags\TagManager;
use Database\Seeders\LabCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitCheckoutScanTest extends TestCase
{
    use RefreshDatabase;

    private Visit $visit;

    private PatientTag $card;

    private User $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->doctor = $this->userWithRole('doctor');
        $this->visit = Visit::factory()->for(Patient::factory()->create(['first_name' => 'Amina', 'other_names' => null, 'last_name' => 'Odhiambo']))->create();
        $this->card = $this->pair($this->visit, PatientTag::factory()->withRfid('04A1B2C3D4')->create()->refresh());
        $this->actingAsRole('receptionist');
    }

    private function pair(Visit $visit, PatientTag $tag): PatientTag
    {
        app(TagManager::class)->pair($tag, $visit->patient, $visit, $this->doctor);

        return $tag->refresh();
    }

    private function scan(string $value, bool $confirm = false): TestResponse
    {
        return $this->postJson('/api/v1/visits/checkout/scan', ['value' => $value, 'confirm' => $confirm]);
    }

    private function unpaidBill(float $amount = 1250): string
    {
        app(Settings::class)->set('pharmacy', ['billing_enabled' => true, 'payment_timing' => 'at_checkout', 'block_checkout_with_balance' => true]);
        $billing = app(VisitBilling::class);

        return $billing->replaceLines($billing->billFor($this->visit), BillCategory::Pharmacy, [], [['description' => 'Drugs', 'quantity' => 1, 'unit_price' => $amount]], null)->ulid;
    }

    public function test_scanning_the_qr_previews_checkout_without_changing_anything(): void
    {
        $this->scan(strtolower($this->card->code))
            ->assertOk()
            ->assertJsonPath('message', 'Ready to check out.')
            ->assertJsonPath('data.patient.full_name', 'Amina Odhiambo')
            ->assertJsonPath('data.visit.id', $this->visit->ulid)
            ->assertJsonPath('data.cards', [['code' => $this->card->code, 'status' => 'assigned', 'has_rfid' => true]])
            ->assertJsonPath('data.can_checkout', true)
            ->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.warnings', [])
            ->assertJsonPath('data.checklist', ['bill' => null, 'open_prescriptions' => [], 'open_lab_orders' => [], 'consultation_completed' => true]);

        $this->assertTrue($this->visit->fresh()->isActive());
        $this->assertSame('assigned', $this->card->fresh()->status->value);
        $this->assertSame('checkout_scan', AuditLog::query()->where('event', 'viewed')->sole()->new_values['via']);
    }

    public function test_confirming_checks_out_and_unpairs_the_card(): void
    {
        $this->scan('04:a1:b2:c3:d4', confirm: true)
            ->assertOk()
            ->assertJsonPath('message', "Patient checked out. Card {$this->card->code} is free to reuse.")
            ->assertJsonPath('data.checked_out', true)
            ->assertJsonPath('data.visit.status', 'checked_out')
            ->assertJsonPath('data.released_cards.0.status', 'available');

        $this->assertFalse($this->visit->fresh()->isActive());
        $this->assertSame('Checked out at reception (card scan)', $this->visit->fresh()->checkout_reason);
        $this->assertNull($this->card->fresh()->current_assignment_id);
        $assignment = TagAssignment::query()->sole();
        $this->assertSame('checkout', $assignment->release_reason->value);
        $this->assertNotNull($assignment->released_at);
        $this->assertSame('card_scan', AuditLog::query()->where('event', 'visit_checked_out')->sole()->new_values['via']);
    }

    public function test_released_card_can_be_given_to_the_next_patient(): void
    {
        $this->scan($this->card->code, confirm: true)->assertOk();
        $next = Visit::factory()->create();

        $this->pair($next, $this->card->fresh());

        $this->assertSame('assigned', $this->card->fresh()->status->value);
        $this->assertSame($next->id, $this->card->fresh()->currentAssignment->visit_id);
    }

    public function test_unpaid_bill_blocks_checkout_and_keeps_the_card_paired(): void
    {
        $billId = $this->unpaidBill();

        $this->scan($this->card->code)
            ->assertOk()
            ->assertJsonPath('message', 'Cannot check out yet.')
            ->assertJsonPath('data.can_checkout', false)
            ->assertJsonPath('data.blockers.0.code', 'unpaid_bill')
            ->assertJsonPath('data.blockers.0.bill_id', $billId)
            ->assertJsonPath('data.blockers.0.amount', 1250)
            ->assertJsonPath('data.checklist.bill.balance', 1250);

        $this->scan($this->card->code, confirm: true)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout.');
        $this->assertSame('assigned', $this->card->fresh()->status->value);

        $this->postJson("/api/v1/bills/{$billId}/payments/cash")->assertOk();
        $this->scan($this->card->code, confirm: true)->assertOk();
    }

    public function test_open_items_are_warnings_that_do_not_block(): void
    {
        $this->seed(LabCatalogSeeder::class);
        $appointment = Appointment::factory()->for($this->visit->patient)->status(AppointmentStatus::InProgress)->create();
        $this->visit->update(['appointment_id' => $appointment->id]);
        $drug = Drug::factory()->create();
        $rx = app(PrescriptionWorkflow::class)->prescribe($this->visit, [['drug' => $drug->code, 'quantity' => 5]], $this->doctor);
        $lab = app(LabWorkflow::class)->place($this->visit, ['RBS'], LabPriority::Routine, $this->doctor);

        $this->scan($this->card->code)
            ->assertOk()
            ->assertJsonPath('data.can_checkout', true)
            ->assertJsonPath('data.warnings', [
                ['code' => 'open_prescription', 'message' => "Prescription {$rx->prescription_no} not yet collected from the pharmacy.", 'reference' => $rx->prescription_no],
                ['code' => 'open_lab_order', 'message' => "Lab order {$lab->order_no} is still in progress.", 'reference' => $lab->order_no],
                ['code' => 'consultation_open', 'message' => 'The doctor has not completed the consultation.', 'reference' => $appointment->reference],
            ])
            ->assertJsonPath('data.checklist.consultation_completed', false);

        $this->scan($this->card->code, confirm: true)->assertOk()->assertJsonCount(3, 'data.warnings');

        $this->assertCount(3, AuditLog::query()->where('event', 'visit_checked_out')->sole()->new_values['warnings']);
    }

    public function test_custom_reason_is_kept(): void
    {
        $this->postJson('/api/v1/visits/checkout/scan', ['value' => $this->card->code, 'confirm' => true, 'reason' => 'Referred to KNH'])->assertOk();

        $this->assertSame('Referred to KNH', $this->visit->fresh()->checkout_reason);
    }

    public function test_second_scan_after_checkout_returns_422(): void
    {
        $this->scan($this->card->code, confirm: true)->assertOk();

        $this->scan($this->card->code, confirm: true)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This card is not paired to a patient with an active visit.');
    }

    public function test_unpaired_card_returns_422(): void
    {
        $this->scan(PatientTag::factory()->create()->refresh()->code)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This card is not paired to a patient with an active visit.');
    }

    public function test_lost_card_returns_422(): void
    {
        $lost = PatientTag::factory()->lost()->create()->refresh();

        $this->scan($lost->code)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This card was reported lost. Find the patient by name to check them out.');
    }

    public function test_unknown_card_returns_404(): void
    {
        $this->scan('GNH-TAG-999999')->assertNotFound()->assertJsonPath('message', 'This tag is not registered.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonReception(): array
    {
        return ['doctor' => ['doctor'], 'pharmacist' => ['pharmacist'], 'lab technician' => ['lab_technician']];
    }

    #[DataProvider('nonReception')]
    public function test_only_staff_who_check_patients_out_can_use_it(string $role): void
    {
        $this->actingAsRole($role);

        $this->scan($this->card->code, confirm: true)->assertForbidden();
        $this->assertTrue($this->visit->fresh()->isActive());
    }

    public function test_nurse_can_check_out_by_scan(): void
    {
        $this->actingAsRole('nurse');

        $this->scan($this->card->code, confirm: true)->assertOk();
    }
}
