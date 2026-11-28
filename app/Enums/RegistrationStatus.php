<?php

namespace App\Enums;

/**
 * provisional = created by a booking with minimal details; registered = full KYC done.
 */
enum RegistrationStatus: string
{
    case Provisional = 'provisional';
    case Registered = 'registered';
}
