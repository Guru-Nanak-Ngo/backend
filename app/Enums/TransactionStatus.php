<?php

namespace App\Enums;

/**
 * State of one payment attempt (a row in the payments ledger).
 */
enum TransactionStatus: string
{
    case Pending = 'pending';
    case Success = 'success';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Timeout = 'timeout';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }

    /**
     * Map a Daraja STK ResultCode to our status.
     */
    public static function fromMpesaResultCode(int|string $code): self
    {
        return match ((int) $code) {
            0 => self::Success,
            1032 => self::Cancelled,
            1037 => self::Timeout,
            default => self::Failed,
        };
    }
}
