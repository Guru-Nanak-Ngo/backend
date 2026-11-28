<?php

namespace App\Enums;

enum VisitStatus: string
{
    case Active = 'active';
    case CheckedOut = 'checked_out';
}
