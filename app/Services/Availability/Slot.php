<?php

namespace App\Services\Availability;

use Carbon\CarbonImmutable;

/**
 * One bookable time slot for one practitioner.
 */
final readonly class Slot
{
    public function __construct(
        public int $practitionerId,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public int $capacity,
        public int $booked = 0,
    ) {}

    public function remaining(): int
    {
        return max(0, $this->capacity - $this->booked);
    }

    public function withBooked(int $booked): self
    {
        return new self($this->practitionerId, $this->start, $this->end, $this->capacity, $booked);
    }

    public function overlaps(CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $this->start->lt($end) && $this->end->gt($start);
    }
}
