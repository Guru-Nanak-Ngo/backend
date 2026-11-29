<?php

namespace App\Enums;

enum PrescriptionStatus: string
{
    case Pending = 'pending';
    case AwaitingPayment = 'awaiting_payment';
    case PartiallyDispensed = 'partially_dispensed';
    case Dispensed = 'dispensed';
    case Cancelled = 'cancelled';

    /**
     * Still at the pharmacy (not yet dispensed or cancelled).
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::AwaitingPayment], true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Pending, self::AwaitingPayment];
    }
}
