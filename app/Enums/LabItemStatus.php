<?php

namespace App\Enums;

enum LabItemStatus: string
{
    case Pending = 'pending';
    case Collected = 'collected';
    case Resulted = 'resulted';
    case Cancelled = 'cancelled';
}
