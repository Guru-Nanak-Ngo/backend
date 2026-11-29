<?php

namespace App\Actions\Visits;

use App\Enums\AuditEvent;
use App\Enums\VisitStatus;
use App\Events\VisitCheckedOut;
use App\Exceptions\AppointmentException;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\Visits\CheckoutReadiness;
use Illuminate\Support\Facades\DB;

/**
 * Ends a visit. Paired identification tags are released by the VisitCheckedOut listener.
 * An unpaid bill blocks checkout when the pharmacy billing settings say so.
 */
class CheckOutVisit
{
    public function __construct(private AuditLogger $audit, private CheckoutReadiness $readiness) {}

    /**
     * @param  array<string, mixed>  $auditContext  extra audit values, e.g. ['via' => 'card_scan', 'warnings' => [...]]
     */
    public function handle(Visit $visit, ?User $actor, ?string $reason = null, array $auditContext = []): Visit
    {
        return DB::transaction(function () use ($visit, $actor, $reason, $auditContext): Visit {
            $locked = Visit::query()->whereKey($visit->id)->lockForUpdate()->first();

            if (! $locked->isActive()) {
                throw AppointmentException::rule('This visit is already checked out.');
            }

            if ($blocker = $this->unpaidBillBlocker($locked)) {
                throw AppointmentException::rule($blocker);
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
                ...$auditContext,
            ]), ['visits'], $actor);

            VisitCheckedOut::dispatch($locked, $actor);

            return $visit->refresh();
        });
    }

    public function unpaidBillBlocker(Visit $visit): ?string
    {
        return $this->readiness->unpaidBillBlocker($visit);
    }

    /**
     * Automatic checkout (appointment completed/cancelled) waits while the patient still has
     * pharmacy, lab or billing business in the hospital.
     */
    public function canAutoCheckOut(Visit $visit): bool
    {
        return $this->readiness->canAutoCheckOut($visit);
    }
}
