<?php

namespace App\Listeners;

use App\Events\VisitCheckedOut;
use App\Services\Tags\TagManager;

/**
 * Tags are unpaired automatically when the patient is checked out, ready for reuse.
 */
class ReleaseTagsOnCheckout
{
    public function __construct(private TagManager $tags) {}

    public function handle(VisitCheckedOut $event): void
    {
        $this->tags->releaseForVisit($event->visit, $event->actor);
    }
}
