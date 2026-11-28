<?php

namespace App\Enums;

enum TagReleaseReason: string
{
    case Checkout = 'checkout';
    case Manual = 'manual';
    case Replaced = 'replaced';
    case Lost = 'lost';
    case Retired = 'retired';
}
