<?php

namespace App\Enums;

enum CoverageStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Pending = 'pending';
}
