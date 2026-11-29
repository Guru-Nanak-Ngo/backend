<?php

namespace App\Enums;

enum StockMovementReason: string
{
    case Restock = 'restock';
    case Dispense = 'dispense';
    case Adjustment = 'adjustment';
    case Return = 'return';
}
