<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Actions\Appointments\CompleteAppointment;
use App\Enums\AppointmentStatus;
use App\Enums\BillCategory;
use App\Enums\LabPriority;
use App\Models\Appointment;
use App\Models\Drug;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Billing\VisitBilling;
use App\Services\Lab\LabWorkflow;
use App\Services\Pharmacy\PrescriptionWorkflow;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Database\Seeders\LabCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackToDoctorAndCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
        $this->seed(LabCatalogSeeder::class);
        $this->doctor = $this->userWithRole('doctor');
    }

    /**
     * @return array{Appointment, Visit}
     */
    private function patientWithDoctor(AppointmentStatus $status = AppointmentStatus::CheckedIn, int $checkedInMinutesAgo = 30): array
    {
        $patient = Patient::factory()->create();
        $appointment = Appointment::factory()->for(Practitioner::factory())->for($patient)->status($status)->at('2026-11-30 09:00')
            ->create(['checked_in_at' => now()->subMinutes($checkedInMinutesAgo), 'queue_number' => 1]);
        $visit = Visit::factory()->for($patient)->create(['appointment_id' => $appointment->id]);
        VitalSign::factory()->for($visit)->create();
        $visit->update(['triage_status' => 'done', 'triage_priority' => 'standard']);

        return [$appointment, $visit];
    }

    private function labOrder(Visit $visit, array $results = []): LabOrder
    {
        $lab = app(LabWorkflow::class);
        $order = $lab->place($visit, ['RBS'], LabPriority::Routine, $this->doctor);

        if ($results !== []) {
            $tech = $this->userWithRole('lab_technician');
            $lab->collect($order, $tech);
            $lab->recordResults($order->items()->sole(), $results, $tech);
        }

        return $order;
    }

    private function billing(bool $blockCheckout = true): void
    {
        app(Settings::class)->set('pharmacy', ['billing_enabled' => true, 'payment_timing' => 'at_checkout', 'block_checkout_with_balance' => $blockCheckout]);
    }

    private function unpaidBill(Visit $visit, float $amount = 225): void
    {
        $billing = app(VisitBilling::class);
        $billing->replaceLines($billing->billFor($visit), BillCategory::Pharmacy, [], [['description' => 'Drugs', 'quantity' => 1, 'unit_price' => $amount]], null);
    }

    public function test_doctor_queue_flags_patients_back_from_the_lab(): void
    {
        [$waiting] = $this->patientWithDoctor(checkedInMinutesAgo: 60);
        [$atLab, $atLabVisit] = $this->patientWithDoctor(AppointmentStatus::InProgress);
        [$back, $backVisit] = $this->patientWithDoctor(AppointmentStatus::InProgress);
        $this->labOrder($atLabVisit);
        $this->labOrder($backVisit, ['GLU' => '2.1']);
        $this->actingAs($this->doctor, 'sanctum');

        $response = $this->getJson('/api/v1/appointments/doctor-queue')->assertOk();

        $this->assertSame([$back->ulid, $atLab->ulid, $waiting->ulid], collect($response->json('data.queue'))->pluck('appointment.id')->all());
        $response->assertJsonPath('data.queue.0.lab', [
            'open' => 0, 'ready' => 1, 'results_ready' => true, 'critical' => true, 'latest_completed_at' => '2026-11-30T08:00:00+03:00',
        ]);
        $response->assertJsonPath('data.queue.1.lab.open', 1);
        $response->assertJsonPath('data.queue.1.lab.results_ready', false);
        $response->assertJsonPath('data.queue.2.lab', null);
    }

    public function test_unpaid_bill_blocks_checkout(): void
    {
        $this->billing();
        [, $visit] = $this->patientWithDoctor();
        $this->unpaidBill($visit, 1250);
        $this->actingAsRole('receptionist');

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout.');
        $this->assertTrue($visit->fresh()->isActive());
    }

    public function test_checkout_allowed_once_the_bill_is_paid(): void
    {
        $this->billing();
        [, $visit] = $this->patientWithDoctor();
        $this->unpaidBill($visit);
        $this->actingAsRole('receptionist');
        $bill = $this->getJson("/api/v1/visits/{$visit->ulid}/bill")->json('data.id');
        $this->postJson("/api/v1/bills/{$bill}/payments/cash")->assertOk();

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")->assertOk();
    }

    public function test_checkout_guard_can_be_turned_off(): void
    {
        $this->billing(blockCheckout: false);
        [, $visit] = $this->patientWithDoctor();
        $this->unpaidBill($visit);
        $this->actingAsRole('receptionist');

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")->assertOk();
    }

    public function test_no_guard_when_pharmacy_billing_is_off(): void
    {
        [, $visit] = $this->patientWithDoctor();
        $this->unpaidBill($visit);
        $this->actingAsRole('receptionist');

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")->assertOk();
    }

    public function test_auto_checkout_waits_while_patient_still_has_to_visit_the_pharmacy(): void
    {
        app(Settings::class)->set('visits', ['auto_checkout_on_completion' => true]);
        [$appointment, $visit] = $this->patientWithDoctor(AppointmentStatus::InProgress);
        $drug = Drug::factory()->create(['code' => 'PARA500']);
        app(PrescriptionWorkflow::class)->prescribe($visit, [['drug' => $drug->code, 'quantity' => 10]], $this->doctor);

        app(CompleteAppointment::class)->handle($appointment, $this->doctor);

        $this->assertSame('completed', $appointment->fresh()->status->value);
        $this->assertTrue($visit->fresh()->isActive());
    }

    public function test_auto_checkout_waits_for_open_lab_orders(): void
    {
        app(Settings::class)->set('visits', ['auto_checkout_on_completion' => true]);
        [$appointment, $visit] = $this->patientWithDoctor(AppointmentStatus::InProgress);
        $this->labOrder($visit);

        app(CompleteAppointment::class)->handle($appointment, $this->doctor);

        $this->assertTrue($visit->fresh()->isActive());
    }

    public function test_auto_checkout_still_happens_when_nothing_is_pending(): void
    {
        app(Settings::class)->set('visits', ['auto_checkout_on_completion' => true]);
        [$appointment, $visit] = $this->patientWithDoctor(AppointmentStatus::InProgress);

        app(CompleteAppointment::class)->handle($appointment, $this->doctor);

        $this->assertFalse($visit->fresh()->isActive());
    }
}
