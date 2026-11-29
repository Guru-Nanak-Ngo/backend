<?php

namespace App\Services\Pharmacy;

use App\Enums\AuditEvent;
use App\Enums\BillCategory;
use App\Enums\DosingFrequency;
use App\Enums\PrescriptionItemStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\StockMovementReason;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Bill;
use App\Models\Consultation;
use App\Models\Drug;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\Billing\VisitBilling;
use App\Services\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doctor prescribes → (pharmacy billing on) pharmacist charges the visit bill → patient pays →
 * pharmacist dispenses, deducting stock. Billing rules come from the "pharmacy" settings group.
 */
class PrescriptionWorkflow
{
    /**
     * Dispensing units sold whole: the suggested quantity is one pack, not doses.
     */
    public const PACK_UNITS = ['bottle', 'tube', 'inhaler', 'pack', 'kit', 'jar', 'can'];

    public function __construct(
        private StockLedger $stock,
        private VisitBilling $billing,
        private Settings $settings,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items  drug (code) or drug_name, dose, dose_units, route, frequency, duration_days, quantity, instructions
     */
    public function prescribe(Visit $visit, array $items, User $doctor, ?string $notes = null, ?Consultation $consultation = null): Prescription
    {
        if (! $visit->isActive()) {
            throw AppointmentException::rule('Prescriptions can only be written for a patient with an active visit.');
        }

        $drugs = Drug::query()->where('is_active', true)->whereIn('code', collect($items)->pluck('drug')->filter()->map(fn ($code) => strtoupper($code)))->get()->keyBy('code');
        $errors = [];
        $lines = [];

        foreach ($items as $index => $input) {
            $drug = isset($input['drug']) ? $drugs->get(strtoupper($input['drug'])) : null;

            if (isset($input['drug']) && $drug === null) {
                $errors["items.{$index}.drug"] = ["Unknown or inactive drug: {$input['drug']}."];

                continue;
            }

            $frequency = DosingFrequency::parse($input['frequency'] ?? null);
            $doseUnits = (float) ($input['dose_units'] ?? 1);
            $quantity = $input['quantity'] ?? $this->suggestQuantity($drug, $doseUnits, $frequency, $input['duration_days'] ?? null);
            $name = $drug?->displayName() ?? $input['drug_name'];

            if ($quantity === null) {
                $errors["items.{$index}.quantity"] = ["Enter the quantity to dispense for {$name}."];

                continue;
            }

            $lines[] = [
                'drug_id' => $drug?->id,
                'drug_name' => $name,
                'dose' => $input['dose'] ?? null,
                'dose_units' => $doseUnits,
                'route' => $input['route'] ?? 'oral',
                'frequency' => $frequency?->value ?? ($input['frequency'] ?? null),
                'duration_days' => $input['duration_days'] ?? null,
                'quantity' => (int) $quantity,
                'instructions' => $input['instructions'] ?? null,
                'status' => PrescriptionItemStatus::Pending,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($visit, $lines, $doctor, $notes, $consultation): Prescription {
            $prescription = Prescription::withoutAuditing(fn () => Prescription::query()->create([
                'patient_id' => $visit->patient_id,
                'visit_id' => $visit->id,
                'appointment_id' => $consultation?->appointment_id ?? Appointment::query()->where('patient_id', $visit->patient_id)
                    ->where('status', 'in_progress')->latest('start_at')->value('id'),
                'consultation_id' => $consultation?->id,
                'prescribed_by' => $doctor->id,
                'status' => PrescriptionStatus::Pending,
                'notes' => $notes,
                'prescribed_at' => now(),
            ]))->refresh();

            $prescription->items()->createMany($lines);

            $this->audit->log(AuditEvent::PrescriptionCreated, $prescription, null, array_filter([
                'prescription' => $prescription->prescription_no,
                'items' => array_column($lines, 'drug_name'),
                'not_stocked' => count(array_filter($lines, fn ($line) => $line['drug_id'] === null)) ?: null,
            ]), ['pharmacy'], $doctor);

            return $prescription;
        });
    }

    public function suggestQuantity(?Drug $drug, float $doseUnits, ?DosingFrequency $frequency, ?int $durationDays): ?int
    {
        if ($drug !== null && in_array(strtolower($drug->unit), self::PACK_UNITS, true)) {
            return 1;
        }

        $doses = $frequency?->totalDoses($durationDays);

        return $doses === null ? null : (int) ceil($doseUnits * $doses);
    }

    /**
     * Pharmacist confirms quantities/substitutions and the drugs are added to the visit bill.
     *
     * @param  list<array<string, mixed>>|null  $input
     */
    public function charge(Prescription $prescription, ?array $input, User $actor): Prescription
    {
        if (! $this->settings->get('pharmacy.billing_enabled')) {
            throw AppointmentException::rule('Pharmacy billing is turned off. Dispense directly.');
        }

        return DB::transaction(function () use ($prescription, $input, $actor): Prescription {
            $locked = $this->lockOpen($prescription);
            $plan = $this->plan($locked, $input);
            $bill = $this->billing->billFor($locked->visit);

            $this->billing->replaceLines($bill, BillCategory::Pharmacy, $locked->items->all(), $this->billLines($plan), $actor);

            foreach ($plan as $entry) {
                $entry['item']->update([
                    'charged_quantity' => $entry['quantity'],
                    'substituted_drug_id' => $entry['drug'] && $entry['drug']->id !== $entry['item']->drug_id ? $entry['drug']->id : null,
                    'unit_price' => $entry['drug']?->unit_price,
                    'pharmacist_note' => $entry['note'],
                ]);
            }

            $due = $this->billing->unpaidFor($bill->refresh(), $locked->items->all());
            Prescription::withoutAuditing(fn () => $locked->update([
                'status' => $due > 0 ? PrescriptionStatus::AwaitingPayment : PrescriptionStatus::Pending,
                'charged_at' => now(),
                'charged_by' => $actor->id,
            ]));

            $this->audit->log(AuditEvent::PrescriptionCharged, $locked, null, ['amount' => $due, 'bill' => $bill->bill_no], ['pharmacy', 'billing'], $actor);

            return $this->sync($prescription, $locked);
        });
    }

    /**
     * Why the pharmacist cannot hand over the drugs yet, or null when they can.
     */
    public function dispenseBlocker(Prescription $prescription): ?string
    {
        if (! $prescription->status->isOpen()) {
            return "This prescription is {$prescription->status->value}.";
        }

        if (! $this->settings->get('pharmacy.billing_enabled')) {
            return null;
        }

        $beforeDispense = $this->settings->get('pharmacy.payment_timing') === 'before_dispense';

        if ($prescription->charged_at === null) {
            return $beforeDispense ? 'Confirm the items and charge the bill before dispensing.' : null;
        }

        $bill = Bill::query()->where('visit_id', $prescription->visit_id)->first();
        $due = $bill ? $this->billing->unpaidFor($bill, $prescription->items->all()) : 0;

        return $beforeDispense && $due > 0 ? "Payment of {$this->money($due)} is required before dispensing." : null;
    }

    /**
     * Hand over the drugs and deduct stock. Once charged, the charged quantities are dispensed.
     *
     * @param  list<array<string, mixed>>|null  $input
     */
    public function dispense(Prescription $prescription, ?array $input, User $actor): Prescription
    {
        return DB::transaction(function () use ($prescription, $input, $actor): Prescription {
            $locked = $this->lockOpen($prescription);

            if ($blocker = $this->dispenseBlocker($locked)) {
                throw AppointmentException::rule($blocker);
            }

            $plan = $locked->charged_at !== null
                ? $locked->items->map(fn (PrescriptionItem $item) => [
                    'item' => $item,
                    'drug' => $item->dispensingDrug(),
                    'quantity' => (int) $item->charged_quantity,
                    'note' => $item->pharmacist_note,
                ])->all()
                : $this->plan($locked, $input);

            foreach ($plan as $entry) {
                /** @var PrescriptionItem $item */
                $item = $entry['item'];
                $dispensed = $entry['quantity'] > 0 && $entry['drug'] !== null;

                if ($dispensed) {
                    $this->stock->move($entry['drug'], -$entry['quantity'], StockMovementReason::Dispense, $actor, $locked->prescription_no);
                }

                $item->update([
                    'status' => $dispensed ? PrescriptionItemStatus::Dispensed : PrescriptionItemStatus::NotDispensed,
                    'quantity_dispensed' => $dispensed ? $entry['quantity'] : 0,
                    'substituted_drug_id' => $entry['drug'] && $entry['drug']->id !== $item->drug_id ? $entry['drug']->id : null,
                    'unit_price' => $entry['drug']?->unit_price,
                    'pharmacist_note' => $entry['note'],
                ]);
            }

            if ($this->settings->get('pharmacy.billing_enabled') && $locked->charged_at === null) {
                $bill = $this->billing->billFor($locked->visit);
                $this->billing->replaceLines($bill, BillCategory::Pharmacy, $locked->items->all(), $this->billLines(array_filter($plan, fn ($entry) => $entry['quantity'] > 0 && $entry['drug'])), $actor);
            }

            $notDispensed = collect($plan)->filter(fn ($entry) => $entry['quantity'] === 0 || $entry['drug'] === null);
            Prescription::withoutAuditing(fn () => $locked->update([
                'status' => $notDispensed->isEmpty() ? PrescriptionStatus::Dispensed : PrescriptionStatus::PartiallyDispensed,
                'dispensed_at' => now(),
                'dispensed_by' => $actor->id,
            ]));

            $this->audit->log(AuditEvent::PrescriptionDispensed, $locked, null, array_filter([
                'dispensed' => collect($plan)->diffKeys($notDispensed)->map(fn ($entry) => "{$entry['drug']->displayName()} × {$entry['quantity']}")->values()->all(),
                'not_dispensed' => $notDispensed->map(fn ($entry) => $entry['item']->drug_name)->values()->all() ?: null,
            ]), ['pharmacy'], $actor);

            return $this->sync($prescription, $locked);
        });
    }

    public function cancel(Prescription $prescription, User $actor, string $reason): Prescription
    {
        return DB::transaction(function () use ($prescription, $actor, $reason): Prescription {
            $locked = $this->lockOpen($prescription);
            $bill = Bill::query()->where('visit_id', $locked->visit_id)->first();

            if ($bill !== null) {
                $this->billing->replaceLines($bill, BillCategory::Pharmacy, $locked->items->all(), [], $actor);
            }

            $locked->items()->update(['status' => PrescriptionItemStatus::Cancelled]);
            Prescription::withoutAuditing(fn () => $locked->update([
                'status' => PrescriptionStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ]));

            $this->audit->log(AuditEvent::PrescriptionCancelled, $locked, null, ['reason' => $reason], ['pharmacy'], $actor);

            return $this->sync($prescription, $locked);
        });
    }

    public function amountDue(Prescription $prescription): float
    {
        $bill = Bill::query()->where('visit_id', $prescription->visit_id)->first();

        return $bill ? $this->billing->unpaidFor($bill, $prescription->items->all()) : 0.0;
    }

    public function money(float $amount): string
    {
        $currency = $this->settings->get('billing.currency') ?? 'KES';

        return $currency.' '.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }

    /**
     * What will be handed over, per item: default is the prescribed drug and quantity.
     *
     * @param  list<array<string, mixed>>|null  $input  [{id, quantity?, drug? (substitute code), note?}]
     * @return list<array{item: PrescriptionItem, drug: ?Drug, quantity: int, note: ?string}>
     */
    private function plan(Prescription $prescription, ?array $input): array
    {
        $overrides = collect($input ?? [])->keyBy('id');
        $errors = [];

        foreach ($overrides->keys()->diff($prescription->items->pluck('ulid')) as $unknown) {
            $errors['items'][] = "Item {$unknown} is not on this prescription.";
        }

        $plan = [];

        foreach ($prescription->items as $index => $item) {
            $override = $overrides->get($item->ulid, []);
            $drug = isset($override['drug'])
                ? Drug::query()->where('is_active', true)->where('code', strtoupper($override['drug']))->first()
                : $item->drug;

            if (isset($override['drug']) && $drug === null) {
                $errors["items.{$index}.drug"] = ["Unknown or inactive drug: {$override['drug']}."];

                continue;
            }

            $quantity = $drug === null ? 0 : (int) ($override['quantity'] ?? $item->quantity);

            if ($drug !== null && $quantity > $drug->stock_quantity) {
                $errors["items.{$index}.quantity"] = ["Only {$drug->stock_quantity} {$this->stock->plural($drug->unit, $drug->stock_quantity)} of {$drug->displayName()} in stock. Dispense fewer or mark it not dispensed (quantity 0)."];
            }

            $plan[] = [
                'item' => $item,
                'drug' => $drug,
                'quantity' => $quantity,
                'note' => $override['note'] ?? ($drug === null ? 'Not stocked by the hospital pharmacy. Buy outside.' : null),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $plan;
    }

    /**
     * @param  array<int, array{item: PrescriptionItem, drug: ?Drug, quantity: int, note: ?string}>  $plan
     * @return list<array{description: string, quantity: int, unit_price: string, source: PrescriptionItem}>
     */
    private function billLines(array $plan): array
    {
        return collect($plan)
            ->filter(fn ($entry) => $entry['quantity'] > 0 && $entry['drug'] !== null)
            ->map(fn ($entry) => [
                'description' => $entry['drug']->displayName(),
                'quantity' => $entry['quantity'],
                'unit_price' => $entry['drug']->unit_price,
                'source' => $entry['item'],
            ])->values()->all();
    }

    private function lockOpen(Prescription $prescription): Prescription
    {
        $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
        $locked->load(['visit', 'items.drug', 'items.substitutedDrug']);

        if (! $locked->status->isOpen()) {
            throw AppointmentException::rule("This prescription is {$locked->status->value}.");
        }

        return $locked;
    }

    private function sync(Prescription $original, Prescription $locked): Prescription
    {
        $original->setRawAttributes($locked->refresh()->getAttributes(), true);
        $original->unsetRelations();

        return $original;
    }

    /**
     * @return Collection<int, Drug>
     */
    public function matchCatalogue(string $name, ?string $dose): Collection
    {
        $word = strtok(trim($name), ' ') ?: $name;

        return Drug::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('name', 'like', "{$word}%")->orWhere('generic_name', 'like', "{$word}%"))
            ->get()
            ->sortByDesc(fn (Drug $drug) => $dose && $drug->strength && str_contains(strtolower(str_replace(' ', '', $dose)), strtolower(str_replace(' ', '', $drug->strength))) ? 1 : 0)
            ->values();
    }
}
