<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\LabPriority;
use App\Enums\TagStatus;
use App\Models\AuditLog;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\TagAssignment;
use App\Models\User;
use App\Models\Visit;
use App\Services\Lab\LabWorkflow;
use App\Services\Settings;
use Database\Seeders\LabCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LabScanTest extends TestCase
{
    use RefreshDatabase;

    private LabOrder $order;

    private PatientTag $tag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(LabCatalogSeeder::class);
        $visit = Visit::factory()->for(Patient::factory()->create(['first_name' => 'Amina', 'other_names' => null, 'last_name' => 'Odhiambo']))->create();
        $doctor = $this->userWithRole('doctor');
        $this->order = app(LabWorkflow::class)->place($visit, ['FBC', 'MAL-RDT'], LabPriority::Urgent, $doctor);
        $this->tag = $this->wristband($visit, '04A1B2C3D4');
        $this->actingAsRole('lab_technician');
    }

    private function wristband(Visit $visit, ?string $rfid = null): PatientTag
    {
        $tag = PatientTag::factory()->create(['status' => TagStatus::Assigned, 'rfid_uid' => $rfid])->refresh();
        $assignment = TagAssignment::query()->create(['patient_tag_id' => $tag->id, 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id, 'assigned_at' => now()]);
        $tag->update(['current_assignment_id' => $assignment->id]);

        return $tag;
    }

    public function test_scanning_the_right_wristband_confirms_the_order(): void
    {
        $this->postJson('/api/v1/lab/scan', ['value' => '04:a1:b2:c3:d4', 'lab_order_id' => $this->order->ulid])
            ->assertOk()
            ->assertJsonPath('message', "Patient confirmed for {$this->order->order_no}.")
            ->assertJsonPath('data.match', true)
            ->assertJsonPath('data.patient.full_name', 'Amina Odhiambo')
            ->assertJsonPath('data.alerts', []);

        $this->assertSame('match', AuditLog::query()->where('event', 'lab_patient_verified')->sole()->new_values['result']);
    }

    public function test_scanning_another_patients_wristband_is_flagged_as_wrong_patient(): void
    {
        $other = $this->wristband(Visit::factory()->for(Patient::factory()->create(['first_name' => 'Brian', 'other_names' => null, 'last_name' => 'Mwangi']))->create());

        $response = $this->postJson('/api/v1/lab/scan', ['value' => $other->code, 'lab_order_id' => $this->order->ulid])
            ->assertOk()
            ->assertJsonPath('message', 'WRONG PATIENT. Do not collect or report.')
            ->assertJsonPath('data.match', false)
            ->assertJsonPath('data.patient.full_name', 'Brian Mwangi')
            ->assertJsonPath('data.alerts.0.level', 'danger');

        $this->assertStringContainsString("{$this->order->order_no} is for Amina Odhiambo", $response->json('data.alerts.0.message'));
        $log = AuditLog::query()->where('event', 'lab_patient_verified')->sole();
        $this->assertSame('mismatch', $log->new_values['result']);
        $this->assertContains('security', $log->tags);
    }

    public function test_scan_without_order_lists_the_patients_open_lab_orders(): void
    {
        $this->postJson('/api/v1/lab/scan', ['value' => $this->tag->code])
            ->assertOk()
            ->assertJsonPath('message', 'Patient identified.')
            ->assertJsonPath('data.match', null)
            ->assertJsonCount(1, 'data.open_orders')
            ->assertJsonPath('data.open_orders.0.order_no', $this->order->order_no)
            ->assertJsonPath('data.open_orders.0.tests.0.code', 'FBC');
    }

    public function test_patient_without_open_orders_gets_a_warning(): void
    {
        app(LabWorkflow::class)->cancel($this->order, User::factory()->create(), 'x');

        $this->postJson('/api/v1/lab/scan', ['value' => $this->tag->code])
            ->assertOk()
            ->assertJsonPath('data.alerts.0.message', 'This patient has no open lab orders. Check with the requesting doctor.');
    }

    public function test_unpaired_wristband_cannot_confirm_the_patient(): void
    {
        $loose = PatientTag::factory()->create()->refresh();

        $this->postJson('/api/v1/lab/scan', ['value' => $loose->code, 'lab_order_id' => $this->order->ulid])
            ->assertOk()
            ->assertJsonPath('data.match', false)
            ->assertJsonPath('data.patient', null)
            ->assertJsonPath('message', 'Patient could not be confirmed from this wristband.')
            ->assertJsonPath('data.alerts.0.message', 'This wristband is not paired to any patient. Confirm identity verbally before collecting samples.');
    }

    public function test_lost_wristband_is_not_trusted(): void
    {
        $this->tag->update(['status' => TagStatus::Lost]);

        $this->postJson('/api/v1/lab/scan', ['value' => $this->tag->code, 'lab_order_id' => $this->order->ulid])
            ->assertOk()
            ->assertJsonPath('data.match', false)
            ->assertJsonPath('data.alerts.0.level', 'danger');
    }

    public function test_unknown_tag_returns_404(): void
    {
        $this->postJson('/api/v1/lab/scan', ['value' => 'GNH-TAG-999999'])->assertNotFound()->assertJsonPath('message', 'This tag is not registered.');
    }

    public function test_collection_with_wrong_wristband_is_refused(): void
    {
        $other = $this->wristband(Visit::factory()->create());

        $this->postJson("/api/v1/lab-orders/{$this->order->ulid}/collect", ['scan_value' => $other->code])
            ->assertUnprocessable()
            ->assertJsonPath('message', "The scanned wristband does not belong to this lab order's patient. Samples were NOT collected.");

        $this->assertSame('ordered', $this->order->fresh()->status->value);
    }

    public function test_collection_with_matching_wristband_succeeds(): void
    {
        $this->postJson("/api/v1/lab-orders/{$this->order->ulid}/collect", ['scan_value' => $this->tag->rfid_uid])
            ->assertOk()
            ->assertJsonPath('data.status', 'sample_collected');
    }

    public function test_setting_can_require_a_wristband_scan_before_collection(): void
    {
        app(Settings::class)->set('lab', ['require_wristband_scan_for_collection' => true]);

        $this->postJson("/api/v1/lab-orders/{$this->order->ulid}/collect")
            ->assertUnprocessable()
            ->assertJsonPath('errors.scan_value.0', "Scan the patient's wristband before collecting samples.");
    }

    public function test_non_lab_staff_cannot_use_the_lab_scanner(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/lab/scan', ['value' => $this->tag->code])->assertForbidden();
    }
}
