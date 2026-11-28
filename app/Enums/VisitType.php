<?php

namespace App\Enums;

enum VisitType: string
{
    case New = 'new';
    case FollowUp = 'follow_up';
    case Review = 'review';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New consultation',
            self::FollowUp => 'Follow-up',
            self::Review => 'Review / results',
        };
    }
}
