<?php

namespace App\Enums;

/**
 * Order in which the doctor sees triaged patients.
 */
enum TriagePriority: string
{
    case Emergency = 'emergency';
    case Urgent = 'urgent';
    case Standard = 'standard';

    public function rank(): int
    {
        return match ($this) {
            self::Emergency => 0,
            self::Urgent => 1,
            self::Standard => 2,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Emergency => 'Emergency – see immediately',
            self::Urgent => 'Urgent – see soon',
            self::Standard => 'Standard',
        };
    }
}
