<?php

namespace App\Services\Availability;

use App\Models\Appointment;
use Carbon\CarbonImmutable;

/**
 * Counts how many bookings currently hold each practitioner slot.
 */
class BookedSlotCounter
{
    /**
     * @param  list<int>  $practitionerIds
     * @return array<int, array<string, int>> [practitionerId => ['Y-m-d H:i' => count]]
     */
    public function countsByPractitionerAndStart(array $practitionerIds, CarbonImmutable $from, CarbonImmutable $to, ?int $ignoreAppointmentId = null): array
    {
        $counts = [];

        Appointment::query()
            ->holdingCapacity()
            ->whereIn('practitioner_id', $practitionerIds)
            ->whereBetween('start_at', [$from, $to])
            ->when($ignoreAppointmentId, fn ($query) => $query->whereKeyNot($ignoreAppointmentId))
            ->get(['id', 'practitioner_id', 'start_at'])
            ->each(function (Appointment $appointment) use (&$counts): void {
                $key = $appointment->start_at->format('Y-m-d H:i');
                $counts[$appointment->practitioner_id][$key] = ($counts[$appointment->practitioner_id][$key] ?? 0) + 1;
            });

        return $counts;
    }
}
