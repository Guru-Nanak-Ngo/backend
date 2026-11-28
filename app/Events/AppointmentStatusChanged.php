<?php

namespace App\Events;

use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired after every timeline entry (booked, approved, cancelled, ...).
 * Hook point for patient notifications (mail today, SMS later).
 */
class AppointmentStatusChanged
{
    use Dispatchable;

    public function __construct(
        public Appointment $appointment,
        public AppointmentEvent $event,
        public ?AppointmentStatus $from,
        public AppointmentStatus $to,
        public ?string $reason = null,
    ) {}
}
