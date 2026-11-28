<?php

namespace App\Services\Availability;

use Carbon\CarbonImmutable;

/**
 * Counts how many bookings already hold each practitioner slot.
 * Appointments are introduced in the next step; until then nothing is booked.
 */
class BookedSlotCounter
{
    /**
     * @param  list<int>  $practitionerIds
     * @return array<int, array<string, int>> [practitionerId => ['Y-m-d H:i' => count]]
     */
    public function countsByPractitionerAndStart(array $practitionerIds, CarbonImmutable $from, CarbonImmutable $to, ?int $ignoreAppointmentId = null): array
    {
        return [];
    }
}
