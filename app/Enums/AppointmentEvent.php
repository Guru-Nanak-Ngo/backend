<?php

namespace App\Enums;

/**
 * Entries of the appointment timeline.
 */
enum AppointmentEvent: string
{
    case Booked = 'booked';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Rescheduled = 'rescheduled';
    case CheckedIn = 'checked_in';
    case Started = 'started';
    case Completed = 'completed';
    case NoShow = 'no_show';
    case Expired = 'expired';
    case PaymentRequested = 'payment_requested';
    case PaymentReceived = 'payment_received';
    case PaymentFailed = 'payment_failed';
    case PaymentWaived = 'payment_waived';
}
