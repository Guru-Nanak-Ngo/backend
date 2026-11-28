<?php

namespace App\Enums;

/**
 * Kind of hospital stay (not to be confused with an appointment's VisitType).
 */
enum HospitalVisitType: string
{
    case Outpatient = 'outpatient';
    case Inpatient = 'inpatient';
    case Emergency = 'emergency';
}
