<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyAppointmentControllerTest extends TestCase
{
    use RefreshDatabase;

    private Practitioner $practitioner;

    private User $user;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $this->practitioner = Practitioner::factory()->for(Department::factory()->create(['slug' => 'dental']))->workingDays([1, 2], '08:00', '10:00')->create();
        $this->user = $this->actingAsRole('patient');
        $this->patient = Patient::factory()->forUser($this->user)->create();
    }

    private function own(array $attributes = [], string $at = '2026-11-30 09:00'): Appointment
    {
        return Appointment::factory()->for($this->practitioner)->for($this->patient)->at($at)->create($attributes);
    }

    public function test_patient_requests_an_appointment_that_awaits_approval(): void
    {
        $this->postJson('/api/v1/me/appointments', ['department' => 'dental', 'start_at' => '2026-11-30T09:00:00+03:00', 'reason' => 'Toothache'])
            ->assertCreated()
            ->assertJsonPath('message', 'Appointment requested.')
            ->assertJsonPath('data.status.value', 'pending')
            ->assertJsonPath('data.channel', 'patient_app')
            ->assertJsonMissingPath('data.staff_notes');
    }

    public function test_patient_without_linked_record_gets_403(): void
    {
        $this->patient->forceDelete();

        $this->postJson('/api/v1/me/appointments', ['department' => 'dental', 'start_at' => '2026-11-30T09:00:00+03:00'])
            ->assertForbidden()
            ->assertJsonPath('message', 'No patient record is linked to this account.');
    }

    public function test_index_lists_only_own_appointments(): void
    {
        $mine = $this->own();
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 08:00')->create();

        $this->getJson('/api/v1/me/appointments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->ulid)
            ->assertJsonPath('data.0.allowed_actions', ['cancel', 'reschedule']);
    }

    public function test_patient_cancels_own_appointment(): void
    {
        $appointment = $this->own();

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/cancel", ['reason' => 'Feeling better'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled');

        $this->assertSame('patient', $appointment->statusChanges()->sole()->actor_type->value);
    }

    public function test_cancel_inside_cutoff_returns_422(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:30'));
        $appointment = $this->own();

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/cancel")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Appointments cannot be cancelled online less than 2 hours before the start time. Please call the hospital.');
    }

    public function test_cancel_disabled_by_admin_returns_422(): void
    {
        app(Settings::class)->set('appointments', ['allow_patient_cancel' => false]);
        $appointment = $this->own();

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/cancel")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Online cancellation is disabled. Please call the hospital.');
    }

    public function test_cannot_cancel_someone_elses_appointment_403(): void
    {
        $other = Appointment::factory()->for($this->practitioner)->create();

        $this->postJson("/api/v1/me/appointments/{$other->ulid}/cancel")->assertForbidden();
    }

    public function test_patient_reschedule_of_confirmed_appointment_needs_reapproval(): void
    {
        $appointment = $this->own(['status' => AppointmentStatus::Approved]);

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T09:00:00+03:00'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'pending')
            ->assertJsonPath('data.reschedule_count', 1);

        $this->assertNull($appointment->fresh()->approved_at);
    }

    public function test_patient_reschedule_keeps_confirmation_when_reapproval_disabled(): void
    {
        app(Settings::class)->set('appointments', ['require_approval_on_patient_reschedule' => false]);
        $appointment = $this->own(['status' => AppointmentStatus::Approved]);

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T09:00:00+03:00'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'approved');
    }

    public function test_reschedule_limit_returns_422(): void
    {
        $appointment = $this->own(['reschedule_count' => 2]);

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T09:00:00+03:00'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This appointment has already been rescheduled 2 times. Please call the hospital.');
    }

    public function test_patient_cannot_reschedule_into_another_department_422(): void
    {
        $appointment = $this->own();
        $elsewhere = Practitioner::factory()->workingDays([2], '08:00', '10:00')->create();

        $this->postJson("/api/v1/me/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T09:00:00+03:00', 'practitioner' => $elsewhere->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Please book a new appointment to see another department.');
    }

    public function test_patient_cannot_book_inside_minimum_notice_409(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:30'));

        $this->postJson('/api/v1/me/appointments', ['department' => 'dental', 'start_at' => '2026-11-30T09:00:00+03:00'])
            ->assertStatus(409);
    }
}
