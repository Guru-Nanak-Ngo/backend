<?php

namespace Tests\Feature\Services\Availability;

use App\Enums\ScheduleExceptionType;
use App\Models\Department;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\ScheduleException;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\Slot;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * 2026-11-30 is a Monday. Times are Africa/Nairobi.
 */
class AvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-11-30';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 18:00'));
    }

    private function service(): AvailabilityService
    {
        return app(AvailabilityService::class);
    }

    private function monday(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::MONDAY);
    }

    /**
     * @param  Collection<int, Slot>  $slots
     * @return list<string>
     */
    private function times(Collection $slots): array
    {
        return $slots->map(fn (Slot $slot) => $slot->start->format('D H:i'))->all();
    }

    public function test_weekly_schedule_generates_slots_of_the_configured_length(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00', 30)->create();

        $slots = $this->service()->forPractitioner($practitioner, $this->monday(), $this->monday());

        $this->assertSame(['Mon 08:00', 'Mon 08:30', 'Mon 09:00', 'Mon 09:30'], $this->times($slots));
        $this->assertSame('10:00', $slots->last()->end->format('H:i'));
    }

    public function test_partial_trailing_slot_is_not_offered(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '09:45', 30)->create();

        $this->assertSame(['Mon 08:00', 'Mon 08:30', 'Mon 09:00'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday())));
    }

    public function test_days_without_schedule_have_no_slots(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '09:00')->create();

        $this->assertCount(0, $this->service()->forPractitioner($practitioner, $this->monday()->addDay(), $this->monday()->addDays(6)));
    }

    public function test_slot_length_falls_back_to_department_then_settings_default(): void
    {
        $department = Department::factory()->create(['default_slot_minutes' => 20]);
        $practitioner = Practitioner::factory()->for($department)->create();
        PractitionerSchedule::factory()->for($practitioner)->create(['day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '09:00', 'slot_minutes' => null]);

        $this->assertSame(['Mon 08:00', 'Mon 08:20', 'Mon 08:40'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday())));

        $department->update(['default_slot_minutes' => null]);
        app(Settings::class)->set('appointments', ['default_slot_minutes' => 60]);

        $this->assertSame(['Mon 08:00'], $this->times($this->service()->forPractitioner($practitioner->fresh('department'), $this->monday(), $this->monday())));
    }

    public function test_effective_dates_limit_a_schedule(): void
    {
        $practitioner = Practitioner::factory()->create();
        PractitionerSchedule::factory()->for($practitioner)->create([
            'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '08:30', 'effective_from' => '2026-12-07',
        ]);

        $slots = $this->service()->forPractitioner($practitioner, $this->monday(), $this->monday()->addDays(7));

        $this->assertSame(['2026-12-07 08:00'], $slots->map(fn (Slot $slot) => $slot->start->format('Y-m-d H:i'))->all());
    }

    public function test_all_day_leave_removes_the_whole_day(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1, 2], '08:00', '09:00')->create();
        ScheduleException::factory()->for($practitioner)->create(['date' => self::MONDAY]);

        $this->assertSame(['Tue 08:00', 'Tue 08:30'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday()->addDay())));
    }

    public function test_partial_block_removes_only_overlapping_slots(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        ScheduleException::factory()->for($practitioner)->create(['date' => self::MONDAY, 'start_time' => '08:45', 'end_time' => '09:15']);

        $this->assertSame(['Mon 08:00', 'Mon 09:30'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday())));
    }

    public function test_hospital_wide_holiday_blocks_every_practitioner(): void
    {
        $first = Practitioner::factory()->workingDays([1])->create();
        $second = Practitioner::factory()->workingDays([1])->create();
        ScheduleException::factory()->create(['practitioner_id' => null, 'date' => self::MONDAY, 'reason' => 'Jamhuri Day']);

        $this->assertCount(0, $this->service()->forPractitioner($first, $this->monday(), $this->monday()));
        $this->assertCount(0, $this->service()->forPractitioner($second, $this->monday(), $this->monday()));
    }

    public function test_extra_hours_add_slots_on_a_non_working_day(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1])->create();
        ScheduleException::factory()->for($practitioner)->create([
            'date' => '2026-12-05', 'type' => ScheduleExceptionType::ExtraHours, 'start_time' => '09:00', 'end_time' => '10:00',
        ]);

        $this->assertSame(['Sat 09:00', 'Sat 09:30'], $this->times($this->service()->forPractitioner($practitioner, CarbonImmutable::parse('2026-12-05'), CarbonImmutable::parse('2026-12-05'))));
    }

    public function test_staff_never_get_past_slots(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:40'));
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $this->assertSame(['Mon 09:00', 'Mon 09:30'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday())));
    }

    public function test_patients_respect_minimum_notice(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 07:30'));
        app(Settings::class)->set('appointments', ['min_lead_minutes' => 90]);
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $this->assertSame(['Mon 09:00', 'Mon 09:30'], $this->times($this->service()->forPractitioner($practitioner, $this->monday(), $this->monday(), forPatients: true)));
        $this->assertCount(4, $this->service()->forPractitioner($practitioner, $this->monday(), $this->monday()));
    }

    public function test_patients_cannot_see_beyond_max_days_ahead(): void
    {
        app(Settings::class)->set('appointments', ['max_days_ahead' => 7]);
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '08:30')->create();

        $slots = $this->service()->forPractitioner($practitioner, $this->monday(), $this->monday()->addDays(14), forPatients: true);

        $this->assertSame(['2026-11-30'], $slots->map(fn (Slot $slot) => $slot->start->toDateString())->all());
    }

    public function test_offline_or_inactive_practitioners_are_hidden_from_patients(): void
    {
        $offline = Practitioner::factory()->offline()->workingDays([1])->create();
        $inactive = Practitioner::factory()->workingDays([1])->create(['is_active' => false]);

        $this->assertCount(0, $this->service()->forPractitioner($offline, $this->monday(), $this->monday(), forPatients: true));
        $this->assertNotEmpty($this->service()->forPractitioner($offline, $this->monday(), $this->monday()));
        $this->assertCount(0, $this->service()->forPractitioner($inactive, $this->monday(), $this->monday()));
    }

    public function test_department_merges_all_practitioners(): void
    {
        $department = Department::factory()->create();
        Practitioner::factory()->for($department)->workingDays([1], '08:00', '09:00')->create();
        Practitioner::factory()->for($department)->workingDays([1], '08:30', '09:30')->create();
        Practitioner::factory()->workingDays([1], '07:00', '08:00')->create();

        $slots = $this->service()->forDepartment($department, $this->monday(), $this->monday());

        $this->assertSame(['Mon 08:00', 'Mon 08:30', 'Mon 08:30', 'Mon 09:00'], $this->times($slots));
    }

    public function test_find_open_slot_matches_exact_start_only(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '09:00')->create();

        $this->assertNotNull($this->service()->findOpenSlot($practitioner, CarbonImmutable::parse(self::MONDAY.' 08:30')));
        $this->assertNull($this->service()->findOpenSlot($practitioner, CarbonImmutable::parse(self::MONDAY.' 08:15')));
        $this->assertNull($this->service()->findOpenSlot($practitioner, CarbonImmutable::parse(self::MONDAY.' 09:00')));
    }

    public function test_capacity_per_slot_is_exposed(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '08:30', 30, capacity: 3)->create();

        $this->assertSame(3, $this->service()->forPractitioner($practitioner, $this->monday(), $this->monday())->first()->remaining());
    }
}
