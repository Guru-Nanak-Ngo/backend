<?php

namespace App\Enums;

/**
 * NEWS2 clinical risk bands.
 */
enum WarningLevel: string
{
    case Low = 'low';
    case LowMedium = 'low_medium';
    case Medium = 'medium';
    case High = 'high';
}
