<?php

namespace App\Services\Availability;

use App\Enums\ScheduleExceptionType;
use App\Models\Department;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\ScheduleException;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Turns weekly schedules + exceptions + existing bookings into bookable slots.
 *
 * Patients ("forPatients") additionally get the booking-window rules from the
 * appointments settings: minimum notice and maximum days ahead.
 */
class AvailabilityService
{
    public function __construct(private Settings $settings, private BookedSlotCounter $bookings) {}

    /**
     * @return Collection<int, Slot>
     */
    public function forPractitioner(Practitioner $practitioner, CarbonImmutable $from, CarbonImmutable $to, bool $forPatients = false, ?int $ignoreAppointmentId = null): Collection
    {
        return $this->forPractitioners(collect([$practitioner]), $from, $to, $forPatients, $ignoreAppointmentId);
    }

    /**
     * Every practitioner of the department ("any doctor").
     *
     * @return Collection<int, Slot>
     */
    public function forDepartment(Department $department, CarbonImmutable $from, CarbonImmutable $to, bool $forPatients = false): Collection
    {
        $practitioners = $department->practitioners()
            ->with('department')
            ->when($forPatients, fn ($query) => $query->bookableOnline(), fn ($query) => $query->where('is_active', true))
            ->get();

        return $this->forPractitioners($practitioners, $from, $to, $forPatients);
    }

    /**
     * The open slot starting exactly at $start, or null when it is not bookable.
     */
    public function findOpenSlot(Practitioner $practitioner, CarbonImmutable $start, bool $forPatients = false, ?int $ignoreAppointmentId = null): ?Slot
    {
        return $this->forPractitioner($practitioner, $start->startOfDay(), $start->endOfDay(), $forPatients, $ignoreAppointmentId)
            ->first(fn (Slot $slot) => $slot->start->equalTo($start) && $slot->remaining() > 0);
    }

    /**
     * @param  Collection<int, Practitioner>  $practitioners
     * @return Collection<int, Slot>
     */
    private function forPractitioners(Collection $practitioners, CarbonImmutable $from, CarbonImmutable $to, bool $forPatients, ?int $ignoreAppointmentId = null): Collection
    {
        $practitioners = $practitioners->filter(fn (Practitioner $practitioner) => $practitioner->is_active
            && (! $forPatients || $practitioner->accepts_online_booking));

        if ($practitioners->isEmpty()) {
            return collect();
        }

        [$earliest, $latest] = $this->window($forPatients);
        $from = $from->startOfDay()->max($earliest->startOfDay());
        $to = $latest ? $to->endOfDay()->min($latest) : $to->endOfDay();

        if ($from->gt($to)) {
            return collect();
        }

        $ids = $practitioners->pluck('id')->all();
        $schedules = PractitionerSchedule::query()->whereIn('practitioner_id', $ids)->where('is_active', true)->get()->groupBy('practitioner_id');
        $exceptions = ScheduleException::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($query) => $query->whereNull('practitioner_id')->orWhereIn('practitioner_id', $ids))
            ->get();

        $slots = collect();

        foreach ($practitioners as $practitioner) {
            for ($date = $from->startOfDay(); $date->lte($to); $date = $date->addDay()) {
                $slots->push(...$this->slotsForDay(
                    $practitioner,
                    $date,
                    $schedules->get($practitioner->id, collect()),
                    $exceptions->filter(fn (ScheduleException $exception) => $exception->date->isSameDay($date)
                        && ($exception->practitioner_id === null || $exception->practitioner_id === $practitioner->id)),
                ));
            }
        }

        $slots = $slots->filter(fn (Slot $slot) => $slot->start->gte($earliest) && $slot->start->gte($from) && $slot->start->lte($to));

        $booked = $this->bookings->countsByPractitionerAndStart($ids, $from, $to, $ignoreAppointmentId);

        return $slots
            ->map(fn (Slot $slot) => $slot->withBooked($booked[$slot->practitionerId][$slot->start->format('Y-m-d H:i')] ?? 0))
            ->sortBy(fn (Slot $slot) => $slot->start->getTimestamp().'-'.$slot->practitionerId)
            ->values();
    }

    /**
     * @param  Collection<int, PractitionerSchedule>  $schedules
     * @param  Collection<int, ScheduleException>  $exceptions
     * @return list<Slot>
     */
    private function slotsForDay(Practitioner $practitioner, CarbonImmutable $date, Collection $schedules, Collection $exceptions): array
    {
        $blocks = $exceptions->where('type', ScheduleExceptionType::Unavailable);

        if ($blocks->contains(fn (ScheduleException $block) => $block->isAllDay())) {
            return [];
        }

        $defaultMinutes = $practitioner->department?->default_slot_minutes ?: (int) $this->settings->get('appointments.default_slot_minutes');

        $windows = $schedules
            ->filter(fn (PractitionerSchedule $schedule) => $schedule->day_of_week === $date->dayOfWeek
                && ($schedule->effective_from === null || $schedule->effective_from->lte($date))
                && ($schedule->effective_until === null || $schedule->effective_until->gte($date)))
            ->map(fn (PractitionerSchedule $schedule) => [
                'start' => $schedule->start_time,
                'end' => $schedule->end_time,
                'minutes' => $schedule->slot_minutes ?: $defaultMinutes,
                'capacity' => max(1, $schedule->capacity_per_slot),
            ])
            ->concat($exceptions
                ->where('type', ScheduleExceptionType::ExtraHours)
                ->reject(fn (ScheduleException $extra) => $extra->isAllDay())
                ->map(fn (ScheduleException $extra) => [
                    'start' => $extra->start_time,
                    'end' => $extra->end_time,
                    'minutes' => $defaultMinutes,
                    'capacity' => 1,
                ]));

        $slots = [];

        foreach ($windows as $window) {
            $cursor = $date->setTimeFromTimeString($window['start']);
            $windowEnd = $date->setTimeFromTimeString($window['end']);

            while ($cursor->addMinutes($window['minutes'])->lte($windowEnd)) {
                $slot = new Slot($practitioner->id, $cursor, $cursor->addMinutes($window['minutes']), $window['capacity']);

                $isBlocked = $blocks->contains(fn (ScheduleException $block) => $slot->overlaps(
                    $date->setTimeFromTimeString($block->start_time),
                    $date->setTimeFromTimeString($block->end_time),
                ));

                if (! $isBlocked) {
                    $key = $slot->start->format('H:i');
                    $slots[$key] = isset($slots[$key]) && $slots[$key]->capacity >= $slot->capacity ? $slots[$key] : $slot;
                }

                $cursor = $slot->end;
            }
        }

        return array_values($slots);
    }

    /**
     * @return array{0: CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function window(bool $forPatients): array
    {
        $now = CarbonImmutable::now();

        if (! $forPatients) {
            return [$now, null];
        }

        return [
            $now->addMinutes((int) $this->settings->get('appointments.min_lead_minutes')),
            $now->addDays((int) $this->settings->get('appointments.max_days_ahead'))->endOfDay(),
        ];
    }
}
