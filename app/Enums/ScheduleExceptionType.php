<?php

namespace App\Enums;

enum ScheduleExceptionType: string
{
    /** Leave, training, blocked time. */
    case Unavailable = 'unavailable';

    /** An extra clinic outside the weekly schedule. */
    case ExtraHours = 'extra_hours';
}
