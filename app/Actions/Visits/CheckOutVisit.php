<?php

namespace App\Actions\Visits;

use App\Enums\AuditEvent;
use App\Enums\BillStatus;
use App\Enums\LabOrderStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\VisitStatus;
use App\Events\VisitCheckedOut;
use App\Exceptions\AppointmentException;
use App\Models\Bill;
use App\Models\LabOrder;
use App\Models\Prescription;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\Billing\VisitBilling;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Ends a visit. Paired identification tags are released by the VisitCheckedOut listener.
 * An unpaid bill blocks checkout when the pharmacy billing settings say so.
 */
class CheckOutVisit
{
    public function __construct(private AuditLogger $audit, private Settings $settings) {}

    public function handle(Visit $visit, ?User $actor, ?string $reason = null): Visit
    {
        return DB::transaction(function () use ($visit, $actor, $reason): Visit {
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
            ]), ['visits'], $actor);

            VisitCheckedOut::dispatch($locked, $actor);

            return $visit->refresh();
        });
    }

    /**
     * The checkout guard: an unpaid bill blocks checkout when pharmacy billing and the guard are on.
     */
    public function unpaidBillBlocker(Visit $visit): ?string
    {
        if (! $this->settings->get('pharmacy.billing_enabled') || ! $this->settings->get('pharmacy.block_checkout_with_balance')) {
            return null;
        }

        $bill = Bill::query()->where('visit_id', $visit->id)->where('status', '!=', BillStatus::Void)->first();
        $balance = $bill?->balance() ?? 0.0;

        return $balance > 0 ? 'This visit has an unpaid bill of '.VisitBilling::money($balance).'. Collect payment or waive it before checkout.' : null;
    }

    /**
     * Automatic checkout (appointment completed/cancelled) waits while the patient still has
     * pharmacy, lab or billing business in the hospital.
     */
    public function canAutoCheckOut(Visit $visit): bool
    {
        return $this->unpaidBillBlocker($visit) === null
            && ! Prescription::query()->where('visit_id', $visit->id)->whereIn('status', PrescriptionStatus::open())->exists()
            && ! LabOrder::query()->where('visit_id', $visit->id)->whereIn('status', [LabOrderStatus::Ordered, LabOrderStatus::SampleCollected, LabOrderStatus::InProgress])->exists();
    }
}
