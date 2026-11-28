<?php

namespace App\Enums;

/**
 * ACVPU: Alert, new Confusion, responds to Voice, responds to Pain, Unresponsive.
 */
enum Consciousness: string
{
    case Alert = 'alert';
    case NewConfusion = 'new_confusion';
    case Voice = 'voice';
    case Pain = 'pain';
    case Unresponsive = 'unresponsive';
}
