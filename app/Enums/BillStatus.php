<?php

namespace App\Enums;

enum BillStatus: string
{
    case Open = 'open';
    case Settled = 'settled';
    case Void = 'void';
}
