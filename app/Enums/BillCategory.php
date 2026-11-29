<?php

namespace App\Enums;

enum BillCategory: string
{
    case Pharmacy = 'pharmacy';
    case Lab = 'lab';
    case Consultation = 'consultation';
    case Other = 'other';
}
