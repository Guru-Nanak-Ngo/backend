<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TriageControllerTest extends TestCase
{
    use RefreshDatabase;

    private const NORMAL = [
        'temperature_c' => 36.8, 'pulse_bpm' => 76, 'respiratory_rate' => 16, 'systolic_bp' => 122, 'diastolic_bp' => 78,
        'spo2' => 98, 'consciousness' => 'alert', 'weight_kg' => 70, 'height_cm' => 175,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
    }

    private function checkedIn(array $patient = []): array
    {
        $patient = Patient::factory()->create(['date_of_birth' => '1985-06-01', ...$patient]);
        $appointment = Appointment::factory()->for(Practitioner::factory())->for($patient)
            ->status(AppointmentStatus::CheckedIn)->at('2026-11-30 09:00')->create(['checked_in_at' => now(), 'queue_number' => 1]);
        $visit = Visit::factory()->for($patient)->create(['appointment_id' => $appointment->id]);

        return [$appointment, $visit];
    }

    public function test_nurse_records_normal_vitals_with_bmi_and_standard_suggestion(): void
    {
        $nurse = $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", [...self::NORMAL, 'chief_complaint' => 'Headache for 3 days'])
            ->assertCreated()
            ->assertJsonPath('message', 'Vitals recorded.')
            ->assertJsonPath('data.bmi', 22.9)
            ->assertJsonPath('data.blood_pressure.display', '122/78')
            ->assertJsonPath('data.early_warning_score', 0)
            ->assertJsonPath('data.warning_level', 'low')
            ->assertJsonPath('data.suggested_priority', 'standard')
            ->assertJsonPath('data.recorded_by', $nurse->name);

        $this->assertSame('Headache for 3 days', $visit->fresh()->chief_complaint);
        $this->assertSame('standard', $visit->fresh()->suggested_priority->value);
    }

    public function test_abnormal_vitals_are_flagged_and_suggest_emergency(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", [...self::NORMAL, 'spo2' => 88, 'pulse_bpm' => 125, 'respiratory_rate' => 26])
            ->assertCreated()
            ->assertJsonPath('message', 'Vitals recorded. 3 abnormal value(s) flagged.')
            ->assertJsonPath('data.warning_level', 'high')
            ->assertJsonPath('data.suggested_priority', 'emergency')
            ->assertJsonPath('data.flags.0.severity', 'critical');
    }

    public function test_implausible_values_return_422(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", ['temperature_c' => 370, 'systolic_bp' => 80, 'diastolic_bp' => 95])
            ->assertUnprocessable()
            ->assertJsonPath('errors.temperature_c.0', 'Temperature must be between 30 and 45 °C. Check for a typo.')
            ->assertJsonPath('errors.diastolic_bp.0', 'Diastolic pressure must be lower than systolic.');
    }

    public function test_empty_vitals_return_422(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", ['notes' => 'nothing'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Record at least one measurement.');
    }

    public function test_vitals_on_checked_out_visit_return_422(): void
    {
        $this->actingAsRole('nurse');
        $visit = Visit::factory()->checkedOut()->create();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", self::NORMAL)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Vitals can only be recorded for an active visit.');
    }

    public function test_triage_queue_lists_untriaged_active_visits_oldest_first(): void
    {
        $this->actingAsRole('nurse');
        $first = Visit::factory()->create(['opened_at' => now()->subMinutes(30)]);
        $second = Visit::factory()->create(['opened_at' => now()->subMinutes(5)]);
        Visit::factory()->create(['triage_status' => 'done', 'triage_priority' => 'standard']);
        Visit::factory()->checkedOut()->create();

        $this->getJson('/api/v1/triage/queue')
            ->assertOk()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('data.0.id', $first->ulid)
            ->assertJsonPath('data.1.id', $second->ulid)
            ->assertJsonPath('data.0.triage.status', 'pending');
    }

    public function test_completing_triage_with_suggested_priority(): void
    {
        $nurse = $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();
        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", self::NORMAL)->assertCreated();

        $this->postJson("/api/v1/visits/{$visit->ulid}/triage", ['priority' => 'standard'])
            ->assertOk()
            ->assertJsonPath('message', "Triage completed. The patient is now in the doctor's queue.")
            ->assertJsonPath('data.triage.status', 'done')
            ->assertJsonPath('data.triage.priority', 'standard')
            ->assertJsonPath('data.latest_vitals.spo2', 98);

        $this->assertSame($nurse->id, $visit->fresh()->triaged_by);
        $this->assertSame('standard', AuditLog::query()->where('event', 'triage_completed')->sole()->new_values['priority']);
    }

    public function test_overriding_the_suggestion_requires_a_reason(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();
        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", self::NORMAL)->assertCreated();

        $this->postJson("/api/v1/visits/{$visit->ulid}/triage", ['priority' => 'urgent'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The suggested priority is standard. Give a reason to choose urgent instead.');

        $this->postJson("/api/v1/visits/{$visit->ulid}/triage", ['priority' => 'urgent', 'override_reason' => 'Severe abdominal pain, guarding'])
            ->assertOk()
            ->assertJsonPath('data.triage.priority', 'urgent')
            ->assertJsonPath('data.triage.suggested_priority', 'standard')
            ->assertJsonPath('data.triage.override_reason', 'Severe abdominal pain, guarding');
    }

    public function test_triage_without_vitals_returns_422(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/triage", ['priority' => 'standard'])
            ->assertUnprocessable()
            ->assertJsonPath('message', "Record the patient's vitals before completing triage.");
    }

    public function test_doctor_cannot_start_before_triage_then_can_after(): void
    {
        [$appointment, $visit] = $this->checkedIn();
        $this->actingAsRole('doctor');

        $this->getJson("/api/v1/appointments/{$appointment->ulid}")->assertJsonPath('data.allowed_actions', ['record_vitals']);
        $this->postJson("/api/v1/appointments/{$appointment->ulid}/start")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The patient has not been triaged yet. A nurse must record vitals and set the priority first.');

        VitalSign::factory()->for($visit)->create();
        $visit->update(['triage_status' => 'done', 'triage_priority' => 'standard']);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/start")->assertOk();
    }

    public function test_consultation_gate_can_be_turned_off(): void
    {
        app(Settings::class)->set('triage', ['require_before_consultation' => false]);
        [$appointment] = $this->checkedIn();
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/start")->assertOk();
    }

    public function test_doctor_queue_orders_by_priority_then_arrival(): void
    {
        $this->actingAsRole('doctor');
        [$standardEarly, $v1] = $this->checkedIn();
        [$emergency, $v2] = $this->checkedIn();
        [$waiting] = $this->checkedIn();
        [$standardLate, $v4] = $this->checkedIn();
        $standardEarly->update(['checked_in_at' => now()->subMinutes(40)]);
        $standardLate->update(['checked_in_at' => now()->subMinutes(5)]);
        $emergency->update(['checked_in_at' => now()->subMinutes(1)]);
        foreach ([[$v1, 'standard'], [$v2, 'emergency'], [$v4, 'standard']] as [$visit, $priority]) {
            VitalSign::factory()->for($visit)->create();
            $visit->update(['triage_status' => 'done', 'triage_priority' => $priority]);
        }

        $response = $this->getJson('/api/v1/appointments/doctor-queue')->assertOk();

        $this->assertSame([$emergency->ulid, $standardEarly->ulid, $standardLate->ulid], collect($response->json('data.queue'))->pluck('appointment.id')->all());
        $this->assertSame([$waiting->ulid], collect($response->json('data.awaiting_triage'))->pluck('appointment.id')->all());
        $response->assertJsonPath('data.queue.0.triage.priority', 'emergency');
    }

    public function test_vitals_history_for_visit_and_patient(): void
    {
        $this->actingAsRole('doctor');
        [, $visit] = $this->checkedIn();
        VitalSign::factory()->for($visit)->count(2)->create();
        VitalSign::factory()->for(Visit::factory()->checkedOut()->for($visit->patient))->create();

        $this->getJson("/api/v1/visits/{$visit->ulid}/vitals")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/patients/{$visit->patient->ulid}/vitals")->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_vitals_are_audited(): void
    {
        $this->actingAsRole('nurse');
        [, $visit] = $this->checkedIn();

        $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", self::NORMAL)->assertCreated();

        $this->assertSame(1, AuditLog::query()->where('event', 'created')->where('auditable_type', 'vital_sign')->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'receptionist records vitals' => ['receptionist', 'vitals'],
            'doctor completes triage' => ['doctor', 'triage'],
            'accountant views queue' => ['accountant', 'queue'],
            'patient records vitals' => ['patient', 'vitals'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_triage_permissions_get_403(string $role, string $action): void
    {
        $this->actingAsRole($role);
        [, $visit] = $this->checkedIn();

        match ($action) {
            'vitals' => $this->postJson("/api/v1/visits/{$visit->ulid}/vitals", self::NORMAL)->assertForbidden(),
            'triage' => $this->postJson("/api/v1/visits/{$visit->ulid}/triage", ['priority' => 'standard'])->assertForbidden(),
            'queue' => $this->getJson('/api/v1/triage/queue')->assertForbidden(),
        };
    }
}
