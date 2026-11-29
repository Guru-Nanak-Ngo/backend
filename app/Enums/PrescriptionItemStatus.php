<?php

namespace App\Enums;

enum PrescriptionItemStatus: string
{
    case Pending = 'pending';
    case Dispensed = 'dispensed';
    case NotDispensed = 'not_dispensed';
    case Cancelled = 'cancelled';
}
