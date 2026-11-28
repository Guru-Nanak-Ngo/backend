<?php

namespace App\Enums;

/**
 * ordered → sample_collected → in_progress → completed (cancelled at any point before results).
 */
enum LabOrderStatus: string
{
    case Ordered = 'ordered';
    case SampleCollected = 'sample_collected';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return in_array($this, [self::Ordered, self::SampleCollected, self::InProgress], true);
    }
}
