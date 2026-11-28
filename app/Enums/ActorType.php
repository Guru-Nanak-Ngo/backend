<?php

namespace App\Enums;

/**
 * Who performed an appointment action.
 */
enum ActorType: string
{
    case Staff = 'staff';
    case Patient = 'patient';
    case System = 'system';
}
