<?php

namespace App\Enums;

/**
 * The appointment lifecycle. Every change goes through AppointmentStateMachine.
 *
 *  pending_payment → pending → approved → checked_in → in_progress → completed
 *        ↓              ↓          ↓
 *     expired     rejected/      cancelled / no_show
 *                 cancelled
 */
enum AppointmentStatus: string
{
    case PendingPayment = 'pending_payment';
    case Pending = 'pending';
    case Approved = 'approved';
    case CheckedIn = 'checked_in';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';
    case NoShow = 'no_show';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PendingPayment => 'Awaiting payment',
            self::Pending => 'Awaiting approval',
            self::Approved => 'Confirmed',
            self::CheckedIn => 'Checked in',
            self::InProgress => 'In consultation',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::Rejected => 'Declined',
            self::NoShow => 'Did not attend',
            self::Expired => 'Expired (unpaid)',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingPayment => [self::Pending, self::Approved, self::Cancelled, self::Expired],
            self::Pending => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Pending, self::CheckedIn, self::Cancelled, self::NoShow],
            self::CheckedIn => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Completed],
            default => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    /**
     * Upcoming bookings that can still be rescheduled or cancelled by the patient.
     */
    public function isUpcoming(): bool
    {
        return in_array($this, [self::PendingPayment, self::Pending, self::Approved], true);
    }

    /**
     * Statuses that occupy a slot (unpaid holds only until payment_due_at).
     *
     * @return list<self>
     */
    public static function holdingCapacity(): array
    {
        return [self::PendingPayment, self::Pending, self::Approved, self::CheckedIn, self::InProgress];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $status) => $status->value, self::cases());
    }
}
