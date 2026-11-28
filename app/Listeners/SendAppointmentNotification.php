<?php

namespace App\Listeners;

use App\Enums\AppointmentEvent;
use App\Events\AppointmentStatusChanged;
use App\Notifications\AppointmentUpdate;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the patient about changes that matter to them. Only patients with an email for now.
 */
class SendAppointmentNotification
{
    private const NOTIFY_ON = [
        AppointmentEvent::Booked,
        AppointmentEvent::Approved,
        AppointmentEvent::Rejected,
        AppointmentEvent::Cancelled,
        AppointmentEvent::Rescheduled,
        AppointmentEvent::Expired,
        AppointmentEvent::PaymentReceived,
    ];

    public function handle(AppointmentStatusChanged $event): void
    {
        if (! in_array($event->event, self::NOTIFY_ON, true)) {
            return;
        }

        $email = $event->appointment->patient?->email;

        if (blank($email)) {
            return;
        }

        Notification::route('mail', $email)->notify(new AppointmentUpdate($event->appointment, $event->event, $event->reason));
    }
}
