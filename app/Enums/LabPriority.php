<?php

namespace App\Enums;

enum LabPriority: string
{
    case Stat = 'stat';
    case Urgent = 'urgent';
    case Routine = 'routine';

    public function rank(): int
    {
        return match ($this) {
            self::Stat => 0,
            self::Urgent => 1,
            self::Routine => 2,
        };
    }
}
