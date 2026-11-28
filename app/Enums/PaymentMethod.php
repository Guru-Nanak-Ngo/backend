<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Mpesa = 'mpesa';
    case Cash = 'cash';
    case Waiver = 'waiver';
}
