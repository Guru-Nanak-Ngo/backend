<?php

namespace App\Enums;

/**
 * How the patient record was first created.
 */
enum PatientSource: string
{
    case Staff = 'staff';
    case WalkIn = 'walk_in';
    case Public = 'public';
    case PatientApp = 'patient_app';
    case AiAgent = 'ai_agent';
}
