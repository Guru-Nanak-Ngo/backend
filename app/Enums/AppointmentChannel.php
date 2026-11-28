<?php

namespace App\Enums;

enum AppointmentChannel: string
{
    case PublicWeb = 'public_web';
    case PatientApp = 'patient_app';
    case Staff = 'staff';
    case WalkIn = 'walk_in';
    case AiAgent = 'ai_agent';

    /**
     * Booked by the patient themselves (patient booking rules apply).
     */
    public function isSelfService(): bool
    {
        return in_array($this, [self::PublicWeb, self::PatientApp], true);
    }
}
