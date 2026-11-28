<?php

namespace App\Enums;

/**
 * Payment state of an appointment's fee.
 */
enum PaymentStatus: string
{
    case NotRequired = 'not_required';
    case Unpaid = 'unpaid';
    case Pending = 'pending';
    case Paid = 'paid';
    case Waived = 'waived';
    case Failed = 'failed';

    public function isSettled(): bool
    {
        return in_array($this, [self::NotRequired, self::Paid, self::Waived], true);
    }
}
