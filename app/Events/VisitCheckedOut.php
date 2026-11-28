<?php

namespace App\Events;

use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired (synchronously, inside the checkout transaction) when a patient leaves.
 * Releases identification tags paired to the visit.
 */
class VisitCheckedOut
{
    use Dispatchable;

    public function __construct(public Visit $visit, public ?User $actor) {}
}
