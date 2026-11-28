<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\Visit;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
    }

    private function appointmentToday(AppointmentStatus $status = AppointmentStatus::Approved): Appointment
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '12:00')->create();

        return Appointment::factory()->for($practitioner)->status($status)->at('2026-11-30 09:00')->create();
    }

    public function test_check_in_opens_an_outpatient_visit_linked_to_the_appointment(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $appointment = $this->appointmentToday();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();

        $visit = Visit::query()->sole();
        $this->assertSame(VisitStatus::Active, $visit->status);
        $this->assertSame('outpatient', $visit->type->value);
        $this->assertSame($appointment->id, $visit->appointment_id);
        $this->assertSame($appointment->practitioner_id, $visit->practitioner_id);
        $this->assertSame($receptionist->id, $visit->opened_by);
        $this->assertSame(sprintf('V-%06d', $visit->id), $visit->visit_no);
        $this->assertSame(1, AuditLog::query()->where('event', 'visit_opened')->count());
    }

    public function test_second_check_in_same_day_reuses_the_active_visit(): void
    {
        $this->actingAsRole('receptionist');
        $first = $this->appointmentToday();
        $second = Appointment::factory()->for($first->practitioner)->for($first->patient)->at('2026-11-30 11:00')->create();

        $this->postJson("/api/v1/appointments/{$first->ulid}/check-in")->assertOk();
        $this->postJson("/api/v1/appointments/{$second->ulid}/check-in")->assertOk();

        $this->assertSame(1, Visit::count());
    }

    public function test_admission_opens_inpatient_visit_with_location(): void
    {
        $this->actingAsRole('nurse');
        $patient = Patient::factory()->create();

        $this->postJson('/api/v1/visits', ['patient_id' => $patient->ulid, 'type' => 'inpatient', 'location' => 'Ward 3, Bed 12'])
            ->assertCreated()
            ->assertJsonPath('message', 'Visit opened.')
            ->assertJsonPath('data.type', 'inpatient')
            ->assertJsonPath('data.location', 'Ward 3, Bed 12')
            ->assertJsonPath('data.patient.id', $patient->ulid)
            ->assertJsonPath('data.allowed_actions', ['update', 'record_vitals', 'checkout']);
    }

    public function test_opening_when_already_active_returns_existing_visit(): void
    {
        $this->actingAsRole('nurse');
        $visit = Visit::factory()->create();

        $this->postJson('/api/v1/visits', ['patient_id' => $visit->patient->ulid, 'type' => 'emergency'])
            ->assertOk()
            ->assertJsonPath('message', 'This patient already has an active visit.')
            ->assertJsonPath('data.id', $visit->ulid);

        $this->assertSame(1, Visit::count());
    }

    public function test_open_visit_validates_type_422(): void
    {
        $this->actingAsRole('nurse');

        $this->postJson('/api/v1/visits', ['patient_id' => Patient::factory()->create()->ulid, 'type' => 'spa'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);
    }

    public function test_checkout_closes_the_visit(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $visit = Visit::factory()->create();

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout", ['reason' => 'Discharged home'])
            ->assertOk()
            ->assertJsonPath('message', 'Patient checked out.')
            ->assertJsonPath('data.status', 'checked_out')
            ->assertJsonPath('data.checkout_reason', 'Discharged home')
            ->assertJsonPath('data.allowed_actions', []);

        $this->assertSame($receptionist->id, $visit->fresh()->closed_by);
    }

    public function test_checking_out_twice_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $visit = Visit::factory()->checkedOut()->create();

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This visit is already checked out.');
    }

    public function test_nurse_moves_inpatient_to_another_bed(): void
    {
        $this->actingAsRole('nurse');
        $visit = Visit::factory()->inpatient()->create();

        $this->patchJson("/api/v1/visits/{$visit->ulid}", ['location' => 'Ward 1, Bed 4'])
            ->assertOk()
            ->assertJsonPath('data.location', 'Ward 1, Bed 4');
    }

    public function test_checked_out_visit_cannot_be_edited_422(): void
    {
        $this->actingAsRole('nurse');
        $visit = Visit::factory()->checkedOut()->create();

        $this->patchJson("/api/v1/visits/{$visit->ulid}", ['location' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A checked-out visit cannot be changed.');
    }

    public function test_cancelling_a_checked_in_appointment_checks_out_its_visit(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointmentToday();
        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/cancel", ['reason' => 'Patient left'])->assertOk();

        $visit = Visit::query()->sole();
        $this->assertSame(VisitStatus::CheckedOut, $visit->status);
        $this->assertSame('Appointment cancelled after check-in', $visit->checkout_reason);
    }

    public function test_completing_consultation_keeps_visit_open_by_default(): void
    {
        $this->actingAsRole('doctor');
        $appointment = $this->appointmentToday(AppointmentStatus::InProgress);
        Visit::factory()->for($appointment->patient)->create(['appointment_id' => $appointment->id]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/complete")->assertOk();

        $this->assertSame(VisitStatus::Active, Visit::query()->sole()->status);
    }

    public function test_completing_consultation_checks_out_when_setting_enabled(): void
    {
        app(Settings::class)->set('visits', ['auto_checkout_on_completion' => true]);
        $this->actingAsRole('doctor');
        $appointment = $this->appointmentToday(AppointmentStatus::InProgress);
        Visit::factory()->for($appointment->patient)->create(['appointment_id' => $appointment->id]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/complete")->assertOk();

        $this->assertSame('Consultation completed', Visit::query()->sole()->checkout_reason);
    }

    public function test_auto_checkout_never_closes_inpatient_stays(): void
    {
        app(Settings::class)->set('visits', ['auto_checkout_on_completion' => true]);
        $this->actingAsRole('doctor');
        $appointment = $this->appointmentToday(AppointmentStatus::InProgress);
        Visit::factory()->inpatient()->for($appointment->patient)->create(['appointment_id' => $appointment->id]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/complete")->assertOk();

        $this->assertSame(VisitStatus::Active, Visit::query()->sole()->status);
    }

    public function test_index_filters_active_and_stale_visits(): void
    {
        $this->actingAsRole('receptionist');
        $stale = Visit::factory()->create(['opened_at' => now()->subHours(20)]);
        Visit::factory()->create();
        Visit::factory()->inpatient()->create(['opened_at' => now()->subDays(3)]);
        Visit::factory()->checkedOut()->create();

        $this->getJson('/api/v1/visits?status=active')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/visits?stale=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $stale->ulid);
    }

    public function test_index_searches_by_patient_and_visit_number(): void
    {
        $this->actingAsRole('receptionist');
        $visit = Visit::factory()->for(Patient::factory()->create(['first_name' => 'Wairimu']))->create();
        Visit::factory()->create();

        $this->getJson('/api/v1/visits?q=wairimu')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/visits?q='.strtolower($visit->fresh()->visit_no))->assertOk()->assertJsonPath('data.0.id', $visit->ulid);
    }

    public function test_patient_visit_history(): void
    {
        $this->actingAsRole('nurse');
        $patient = Patient::factory()->create();
        Visit::factory()->for($patient)->checkedOut()->count(2)->create();
        Visit::factory()->create();

        $this->getJson("/api/v1/patients/{$patient->ulid}/visits")->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'doctor opens' => ['doctor', 'post', 'open'],
            'doctor checks out' => ['doctor', 'post', 'checkout'],
            'receptionist edits' => ['receptionist', 'patch', 'update'],
            'pharmacist lists' => ['pharmacist', 'get', 'index'],
            'patient lists' => ['patient', 'get', 'index'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_visit_permission_get_403(string $role, string $method, string $action): void
    {
        $this->actingAsRole($role);
        $visit = Visit::factory()->create();

        $url = match ($action) {
            'open', 'index' => '/api/v1/visits',
            'checkout' => "/api/v1/visits/{$visit->ulid}/checkout",
            'update' => "/api/v1/visits/{$visit->ulid}",
        };
        $payload = $action === 'open' ? ['patient_id' => Patient::factory()->create()->ulid, 'type' => 'outpatient'] : ['location' => 'x'];

        $this->{$method.'Json'}($url, $payload)->assertForbidden();
    }
}
