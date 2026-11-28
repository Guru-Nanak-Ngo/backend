<?php

namespace App\Enums;

/**
 * Interpretation of a result against its reference range.
 */
enum ResultFlag: string
{
    case Normal = 'normal';
    case Low = 'low';
    case High = 'high';
    case Abnormal = 'abnormal';
    case CriticalLow = 'critical_low';
    case CriticalHigh = 'critical_high';

    public function isAbnormal(): bool
    {
        return $this !== self::Normal;
    }

    public function isCritical(): bool
    {
        return in_array($this, [self::CriticalLow, self::CriticalHigh], true);
    }
}
