<?php

namespace App\Enums;

enum TagStatus: string
{
    case Available = 'available';
    case Assigned = 'assigned';
    case Lost = 'lost';
    case Retired = 'retired';
}
