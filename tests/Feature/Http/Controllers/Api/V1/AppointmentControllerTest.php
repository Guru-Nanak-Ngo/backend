<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentControllerTest extends TestCase
{
    use RefreshDatabase;

    private Practitioner $practitioner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $department = Department::factory()->create(['slug' => 'general-opd', 'name' => 'General OPD']);
        $this->practitioner = Practitioner::factory()->for($department)->workingDays([1, 2], '08:00', '10:00')->create();
    }

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/appointments')->assertUnauthorized();
    }

    public function test_patient_role_cannot_list_all_appointments_403(): void
    {
        $this->actingAsRole('patient');

        $this->getJson('/api/v1/appointments')->assertForbidden();
    }

    public function test_receptionist_books_for_existing_patient(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $patient = Patient::factory()->create();

        $response = $this->postJson('/api/v1/appointments', [
            'patient_id' => $patient->ulid,
            'practitioner' => $this->practitioner->ulid,
            'start_at' => '2026-11-30T09:00:00+03:00',
            'visit_type' => 'follow_up',
            'reason' => 'BP review',
        ])->assertCreated()
            ->assertJsonPath('message', 'Appointment booked.')
            ->assertJsonPath('data.status.value', 'approved')
            ->assertJsonPath('data.visit_type.value', 'follow_up')
            ->assertJsonPath('data.patient.id', $patient->ulid)
            ->assertJsonPath('data.department.slug', 'general-opd')
            ->assertJsonPath('data.start_at', '2026-11-30T09:00:00+03:00')
            ->assertJsonPath('data.fee.payment_status', 'not_required');

        $appointment = Appointment::query()->where('ulid', $response->json('data.id'))->sole();
        $this->assertSame($receptionist->id, $appointment->booked_by);
        $this->assertSame('staff', $appointment->channel->value);
    }

    public function test_start_time_in_utc_is_converted_to_local_slot(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/appointments', [
            'patient_id' => Patient::factory()->create()->ulid,
            'practitioner' => $this->practitioner->ulid,
            'start_at' => '2026-11-30T06:00:00Z',
        ])->assertCreated()->assertJsonPath('data.start_at', '2026-11-30T09:00:00+03:00');
    }

    public function test_booking_with_inline_new_walk_in_patient(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/appointments', [
            'patient' => ['first_name' => 'Juma', 'last_name' => 'Hassan', 'phone' => '0722 111 222', 'date_of_birth' => '1985-02-01'],
            'department' => 'general-opd',
            'start_at' => '2026-11-30T08:00:00+03:00',
            'walk_in' => true,
        ])->assertCreated()
            ->assertJsonPath('data.channel', 'walk_in')
            ->assertJsonPath('data.patient.full_name', 'Juma Hassan')
            ->assertJsonPath('data.patient.phone', '254722111222');

        $this->assertSame('walk_in', Patient::query()->sole()->source->value);
    }

    public function test_inline_patient_matching_existing_record_is_reused(): void
    {
        $this->actingAsRole('receptionist');
        $existing = Patient::factory()->create(['first_name' => 'Juma', 'phone' => '254722111222', 'date_of_birth' => '1985-02-01']);

        $this->postJson('/api/v1/appointments', [
            'patient' => ['first_name' => 'juma', 'last_name' => 'Hassan', 'phone' => '0722111222', 'date_of_birth' => '1985-02-01'],
            'department' => 'general-opd',
            'start_at' => '2026-11-30T08:00:00+03:00',
        ])->assertCreated()->assertJsonPath('data.patient.id', $existing->ulid);

        $this->assertSame(1, Patient::count());
    }

    public function test_booking_without_patient_or_slot_target_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/appointments', ['start_at' => '2026-11-30T08:00:00+03:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['patient', 'practitioner', 'department']);
    }

    public function test_booking_taken_slot_returns_409(): void
    {
        $this->actingAsRole('receptionist');
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 09:00')->create();

        $this->postJson('/api/v1/appointments', [
            'patient_id' => Patient::factory()->create()->ulid,
            'practitioner' => $this->practitioner->ulid,
            'start_at' => '2026-11-30T09:00:00+03:00',
        ])->assertStatus(409)->assertJsonPath('message', 'This time slot is no longer available. Please choose another time.');
    }

    public function test_nurse_cannot_book_403(): void
    {
        $this->actingAsRole('nurse');

        $this->postJson('/api/v1/appointments', [
            'patient_id' => Patient::factory()->create()->ulid,
            'practitioner' => $this->practitioner->ulid,
            'start_at' => '2026-11-30T09:00:00+03:00',
        ])->assertForbidden();
    }

    public function test_index_filters_by_status_date_and_search(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->create(['first_name' => 'Zawadi']);
        $match = Appointment::factory()->for($this->practitioner)->for($patient)->pending()->at('2026-11-30 08:00')->create();
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 08:30')->create();
        Appointment::factory()->for($this->practitioner)->pending()->at('2026-12-01 08:00')->create();

        $this->getJson('/api/v1/appointments?status=pending&date=2026-11-30')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->ulid);

        $this->getJson('/api/v1/appointments?q=zawadi')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/appointments?q='.strtolower(str_replace('-', '', $match->reference)))
            ->assertOk()->assertJsonPath('data.0.reference', $match->reference);
    }

    public function test_index_mine_returns_only_the_doctors_own_list(): void
    {
        $doctor = $this->actingAsRole('doctor');
        $own = Practitioner::factory()->workingDays([1])->create(['user_id' => $doctor->id]);
        Appointment::factory()->for($own)->create();
        Appointment::factory()->for($this->practitioner)->create();

        $this->getJson('/api/v1/appointments?mine=1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_index_rejects_unknown_status_with_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/appointments?status=lost')->assertUnprocessable()->assertJsonValidationErrors(['status.0']);
    }

    public function test_show_includes_timeline_and_allowed_actions(): void
    {
        $this->actingAsRole('receptionist');
        $booked = $this->postJson('/api/v1/appointments', [
            'patient_id' => Patient::factory()->create()->ulid,
            'practitioner' => $this->practitioner->ulid,
            'start_at' => '2026-11-30T09:00:00+03:00',
        ])->json('data.id');

        $this->getJson("/api/v1/appointments/{$booked}")
            ->assertOk()
            ->assertJsonPath('data.timeline.0.event', 'booked')
            ->assertJsonPath('data.timeline.0.actor_type', 'staff')
            ->assertJsonPath('data.allowed_actions', ['reschedule', 'cancel']);
    }

    public function test_update_changes_notes_but_not_time_or_status(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = Appointment::factory()->for($this->practitioner)->at('2026-11-30 09:00')->create();

        $this->patchJson("/api/v1/appointments/{$appointment->ulid}", [
            'staff_notes' => 'Bring previous lab results', 'status' => 'completed', 'start_at' => '2026-12-01 08:00',
        ])->assertOk()->assertJsonPath('data.staff_notes', 'Bring previous lab results');

        $fresh = $appointment->fresh();
        $this->assertSame(AppointmentStatus::Approved, $fresh->status);
        $this->assertSame('2026-11-30 09:00', $fresh->start_at->format('Y-m-d H:i'));
    }

    public function test_board_groups_the_day_by_practitioner_with_queue(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:10'));
        $this->actingAsRole('receptionist');
        $waiting = Appointment::factory()->for($this->practitioner)->status(AppointmentStatus::CheckedIn)->at('2026-11-30 08:30')->create(['queue_number' => 1]);
        Appointment::factory()->for($this->practitioner)->status(AppointmentStatus::InProgress)->at('2026-11-30 08:00')->create(['queue_number' => 2]);
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 09:00')->create();
        Appointment::factory()->for($this->practitioner)->status(AppointmentStatus::Rejected)->at('2026-11-30 09:30')->create();

        $this->getJson('/api/v1/appointments/board?date=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.totals.approved', 1)
            ->assertJsonPath('data.totals.checked_in', 1)
            ->assertJsonPath('data.totals.rejected', 0)
            ->assertJsonPath('data.practitioners.0.queue.0.id', $waiting->ulid)
            ->assertJsonPath('data.practitioners.0.now_serving.queue_number', 2)
            ->assertJsonCount(3, 'data.practitioners.0.appointments');
    }

    public function test_stats_count_by_status_and_channel(): void
    {
        $this->actingAsRole('hospital_admin');
        Appointment::factory()->for($this->practitioner)->pending()->fromPublic()->at('2026-11-30 08:00')->create();
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 08:30')->create();

        $this->getJson('/api/v1/appointments/stats?from=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.by_status.pending', 1)
            ->assertJsonPath('data.by_channel.public_web', 1)
            ->assertJsonPath('data.awaiting_approval', 1);
    }
}
