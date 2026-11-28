<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\Department;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\ScheduleException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Departments, practitioners, schedules, exceptions and staff availability endpoints.
 */
class SchedulingControllersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 18:00'));
    }

    public function test_departments_list_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/departments')->assertUnauthorized();
    }

    public function test_receptionist_lists_departments_with_practitioner_counts(): void
    {
        $this->actingAsRole('receptionist');
        $department = Department::factory()->create(['name' => 'Dental Clinic', 'slug' => 'dental']);
        Practitioner::factory()->for($department)->count(2)->create();

        $this->getJson('/api/v1/departments')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'dental')
            ->assertJsonPath('data.0.practitioners_count', 2);
    }

    public function test_admin_creates_department_with_generated_slug(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/departments', ['name' => 'Eye Clinic', 'default_slot_minutes' => 20])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'eye-clinic')
            ->assertJsonPath('data.is_public', true);
    }

    public function test_duplicate_department_slug_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        Department::factory()->create(['slug' => 'eye-clinic']);

        $this->postJson('/api/v1/departments', ['name' => 'Eye Clinic'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.slug.0', 'The slug has already been taken.');
    }

    public function test_receptionist_cannot_create_department_403(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/departments', ['name' => 'Eye Clinic'])->assertForbidden();
    }

    public function test_department_with_practitioners_cannot_be_deleted(): void
    {
        $this->actingAsRole('hospital_admin');
        $department = Department::factory()->create();
        Practitioner::factory()->for($department)->create();

        $this->deleteJson("/api/v1/departments/{$department->slug}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This department has practitioners. Deactivate it instead (is_active: false).');
    }

    public function test_admin_creates_practitioner_for_staff_user(): void
    {
        $this->actingAsRole('hospital_admin');
        $doctor = User::factory()->staff()->withRole('doctor')->create(['name' => 'Asha Kaur']);
        $department = Department::factory()->create(['slug' => 'opd']);

        $this->postJson('/api/v1/practitioners', [
            'user_id' => $doctor->ulid, 'department' => 'opd', 'title' => 'Dr.', 'specialty' => 'General Practice',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Dr. Asha Kaur')
            ->assertJsonPath('data.department.slug', 'opd');

        $this->assertSame($department->id, $doctor->practitioner->department_id);
    }

    public function test_patient_only_account_cannot_become_practitioner_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $patient = User::factory()->withRole('patient')->create();
        Department::factory()->create(['slug' => 'opd']);

        $this->postJson('/api/v1/practitioners', ['user_id' => $patient->ulid, 'department' => 'opd'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', 'Only staff accounts can be practitioners.');
    }

    public function test_user_cannot_have_two_practitioner_profiles_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $practitioner = Practitioner::factory()->create();

        $this->postJson('/api/v1/practitioners', ['user_id' => $practitioner->user->ulid, 'department' => $practitioner->department->slug])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', 'This user already has a practitioner profile.');
    }

    public function test_practitioner_show_includes_weekly_schedule(): void
    {
        $this->actingAsRole('nurse');
        $practitioner = Practitioner::factory()->workingDays([1, 3], '08:00', '12:00')->create();

        $this->getJson("/api/v1/practitioners/{$practitioner->ulid}")
            ->assertOk()
            ->assertJsonCount(2, 'data.schedules')
            ->assertJsonPath('data.schedules.0.day_name', 'Monday')
            ->assertJsonPath('data.schedules.0.start_time', '08:00');
    }

    public function test_doctor_adds_working_hours_to_own_schedule(): void
    {
        $doctor = $this->actingAsRole('doctor');
        $practitioner = Practitioner::factory()->create(['user_id' => $doctor->id]);

        $this->postJson("/api/v1/practitioners/{$practitioner->ulid}/schedules", [
            'day_of_week' => 2, 'start_time' => '14:00', 'end_time' => '17:00', 'slot_minutes' => 20, 'capacity_per_slot' => 2,
        ])->assertCreated()
            ->assertJsonPath('data.day_name', 'Tuesday')
            ->assertJsonPath('data.capacity_per_slot', 2);
    }

    public function test_doctor_cannot_edit_another_doctors_schedule_403(): void
    {
        $this->actingAsRole('doctor');
        $other = Practitioner::factory()->create();

        $this->postJson("/api/v1/practitioners/{$other->ulid}/schedules", [
            'day_of_week' => 2, 'start_time' => '14:00', 'end_time' => '17:00',
        ])->assertForbidden();
    }

    public function test_overlapping_working_window_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '12:00')->create();

        $this->postJson("/api/v1/practitioners/{$practitioner->ulid}/schedules", [
            'day_of_week' => 1, 'start_time' => '11:00', 'end_time' => '14:00',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'This overlaps another working window on the same day.');
    }

    public function test_adjacent_window_on_same_day_is_allowed(): void
    {
        $this->actingAsRole('hospital_admin');
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '12:00')->create();

        $this->postJson("/api/v1/practitioners/{$practitioner->ulid}/schedules", [
            'day_of_week' => 1, 'start_time' => '12:00', 'end_time' => '14:00',
        ])->assertCreated();
    }

    public function test_updating_a_window_does_not_conflict_with_itself(): void
    {
        $this->actingAsRole('hospital_admin');
        $schedule = PractitionerSchedule::factory()->create(['day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '12:00']);

        $this->putJson("/api/v1/schedules/{$schedule->ulid}", ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '13:00'])
            ->assertOk()
            ->assertJsonPath('data.start_time', '09:00');
    }

    public function test_end_before_start_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $practitioner = Practitioner::factory()->create();

        $this->postJson("/api/v1/practitioners/{$practitioner->ulid}/schedules", [
            'day_of_week' => 1, 'start_time' => '12:00', 'end_time' => '08:00',
        ])->assertUnprocessable()->assertJsonValidationErrors(['end_time']);
    }

    public function test_doctor_books_leave_over_a_date_range(): void
    {
        $doctor = $this->actingAsRole('doctor');
        $practitioner = Practitioner::factory()->create(['user_id' => $doctor->id]);

        $this->postJson('/api/v1/schedule-exceptions', [
            'practitioner_id' => $practitioner->ulid, 'date' => '2026-12-14', 'date_to' => '2026-12-18',
            'type' => 'unavailable', 'reason' => 'Annual leave',
        ])->assertCreated()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('message', '5 schedule exceptions added.')
            ->assertJsonPath('data.0.all_day', true);
    }

    public function test_doctor_cannot_create_hospital_wide_closure_403(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson('/api/v1/schedule-exceptions', ['date' => '2026-12-12', 'type' => 'unavailable', 'reason' => 'Jamhuri Day'])
            ->assertForbidden();

        $this->assertSame(0, ScheduleException::count());
    }

    public function test_extra_hours_require_times_with_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $practitioner = Practitioner::factory()->create();

        $this->postJson('/api/v1/schedule-exceptions', ['practitioner_id' => $practitioner->ulid, 'date' => '2026-12-05', 'type' => 'extra_hours'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', 'Extra hours need a start and end time.');
    }

    public function test_exception_in_the_past_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/schedule-exceptions', ['date' => '2026-11-01', 'type' => 'unavailable'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);
    }

    public function test_staff_availability_lists_open_slots_with_practitioners(): void
    {
        $this->actingAsRole('receptionist');
        $department = Department::factory()->create(['slug' => 'opd']);
        $practitioner = Practitioner::factory()->for($department)->workingDays([1], '08:00', '09:00')->create();

        $this->getJson('/api/v1/availability?department=opd&date_from=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Africa/Nairobi')
            ->assertJsonPath('data.days.0.date', '2026-11-30')
            ->assertJsonPath('data.days.0.slots.0.start', '2026-11-30T08:00:00+03:00')
            ->assertJsonPath('data.days.0.slots.0.remaining', 1)
            ->assertJsonPath('data.days.0.slots.0.practitioners.0.id', $practitioner->ulid);
    }

    public function test_availability_requires_practitioner_or_department_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/availability?date_from=2026-11-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['practitioner', 'department']);
    }

    public function test_availability_range_over_31_days_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        Department::factory()->create(['slug' => 'opd']);

        $this->getJson('/api/v1/availability?department=opd&date_from=2026-11-30&date_to=2027-01-15')
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_to.0', 'The date range may not exceed 31 days.');
    }

    public function test_patient_role_cannot_use_staff_availability_403(): void
    {
        $this->actingAsRole('patient');
        Department::factory()->create(['slug' => 'opd']);

        $this->getJson('/api/v1/availability?department=opd&date_from=2026-11-30')->assertForbidden();
    }
}
