<?php

namespace App\Services;

use App\Enums\VisitType;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;

/**
 * Works out what an appointment costs.
 *
 * Most specific active rule wins:
 *   practitioner + visit type → practitioner → department + visit type → department
 *   → visit type → billing.default_fee
 *
 * The practitioner only counts when the patient chose them; "any doctor" bookings
 * are priced at department level so the quoted price never changes after assignment.
 */
class FeeResolver
{
    public function __construct(private Settings $settings) {}

    public function feesEnabled(): bool
    {
        return (bool) $this->settings->get('billing.appointment_fees_enabled');
    }

    /**
     * @return array{required: bool, amount: float, currency: string, label: string, rule_id: ?string}
     */
    public function quote(Department $department, ?Practitioner $practitioner, VisitType $visitType): array
    {
        $currency = (string) $this->settings->get('billing.currency');

        if (! $this->feesEnabled()) {
            return ['required' => false, 'amount' => 0.0, 'currency' => $currency, 'label' => 'Free', 'rule_id' => null];
        }

        $rule = AppointmentFee::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('department_id')->orWhere('department_id', $department->id))
            ->where(fn ($query) => $query->whereNull('practitioner_id')->when($practitioner, fn ($inner) => $inner->orWhere('practitioner_id', $practitioner->id)))
            ->where(fn ($query) => $query->whereNull('visit_type')->orWhere('visit_type', $visitType))
            ->get()
            ->sortByDesc(fn (AppointmentFee $fee) => [$fee->specificity(), $fee->id])
            ->first();

        $amount = $rule ? (float) $rule->amount : (float) $this->settings->get('billing.default_fee');

        return [
            'required' => $amount > 0,
            'amount' => round($amount, 2),
            'currency' => $currency,
            'label' => $rule?->label ?? 'Consultation fee',
            'rule_id' => $rule?->ulid,
        ];
    }
}
