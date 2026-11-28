<?php

namespace App\Enums;

enum TriageStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
}
