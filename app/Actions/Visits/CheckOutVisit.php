<?php

namespace App\Actions\Visits;

use App\Enums\AuditEvent;
use App\Enums\VisitStatus;
use App\Events\VisitCheckedOut;
use App\Exceptions\AppointmentException;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Ends a visit. Paired identification tags are released by the VisitCheckedOut listener.
 */
class CheckOutVisit
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(Visit $visit, ?User $actor, ?string $reason = null): Visit
    {
        return DB::transaction(function () use ($visit, $actor, $reason): Visit {
            $locked = Visit::query()->whereKey($visit->id)->lockForUpdate()->first();

            if (! $locked->isActive()) {
                throw AppointmentException::rule('This visit is already checked out.');
            }

            Visit::withoutAuditing(fn () => $locked->update([
                'status' => VisitStatus::CheckedOut,
                'closed_by' => $actor?->id,
                'closed_at' => now(),
                'checkout_reason' => $reason,
            ]));

            $this->audit->log(AuditEvent::VisitCheckedOut, $locked, ['status' => 'active'], array_filter([
                'status' => 'checked_out',
                'reason' => $reason,
            ]), ['visits'], $actor);

            VisitCheckedOut::dispatch($locked, $actor);

            return $visit->refresh();
        });
    }
}
