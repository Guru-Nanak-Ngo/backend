<?php

namespace App\Services\Lab;

use App\Enums\AuditEvent;
use App\Enums\LabItemStatus;
use App\Enums\LabOrderStatus;
use App\Enums\LabPriority;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doctor orders → lab collects the sample → lab records results (auto-flagged) → order completed.
 */
class LabWorkflow
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  list<string>  $testCodes
     */
    public function place(Visit $visit, array $testCodes, LabPriority $priority, User $doctor, ?string $clinicalNotes = null, ?Consultation $consultation = null): LabOrder
    {
        if (! $visit->isActive()) {
            throw AppointmentException::rule('Lab tests can only be ordered for a patient with an active visit.');
        }

        $tests = LabTest::query()->where('is_active', true)->whereIn('code', $testCodes)->get();

        if ($tests->count() !== count(array_unique($testCodes))) {
            throw ValidationException::withMessages(['tests' => ['One or more tests are unknown or inactive: '.implode(', ', array_diff($testCodes, $tests->pluck('code')->all())).'.']]);
        }

        return DB::transaction(function () use ($visit, $tests, $priority, $doctor, $clinicalNotes, $consultation): LabOrder {
            $order = LabOrder::withoutAuditing(fn () => LabOrder::query()->create([
                'patient_id' => $visit->patient_id,
                'visit_id' => $visit->id,
                'appointment_id' => $consultation?->appointment_id ?? Appointment::query()->where('patient_id', $visit->patient_id)
                    ->where('status', 'in_progress')->latest('start_at')->value('id'),
                'consultation_id' => $consultation?->id,
                'ordered_by' => $doctor->id,
                'priority' => $priority,
                'status' => LabOrderStatus::Ordered,
                'clinical_notes' => $clinicalNotes,
                'ordered_at' => now(),
            ]))->refresh();

            foreach ($tests as $test) {
                $order->items()->create(['lab_test_id' => $test->id, 'status' => LabItemStatus::Pending]);
            }

            $this->audit->log(AuditEvent::LabOrdered, $order, null, ['order' => $order->order_no, 'tests' => $tests->pluck('code')->all(), 'priority' => $priority->value], ['lab'], $doctor);

            return $order;
        });
    }

    /**
     * Mark samples as taken and give each a specimen label (LAB-000123-1, ...).
     *
     * @param  list<string>|null  $itemIds  item ULIDs, or null for every pending item
     */
    public function collect(LabOrder $order, User $actor, ?array $itemIds = null): LabOrder
    {
        $this->assertOpen($order);

        return DB::transaction(function () use ($order, $actor, $itemIds): LabOrder {
            $items = $order->items()->where('status', LabItemStatus::Pending)
                ->when($itemIds, fn ($query) => $query->whereIn('ulid', $itemIds))->get();

            if ($items->isEmpty()) {
                throw AppointmentException::rule('There are no samples left to collect for this order.');
            }

            foreach ($items as $item) {
                $position = $order->items()->where('id', '<=', $item->id)->count();
                $item->update(['status' => LabItemStatus::Collected, 'specimen_label' => "{$order->order_no}-{$position}"]);
            }

            $order->update([
                'status' => $order->status === LabOrderStatus::Ordered ? LabOrderStatus::SampleCollected : $order->status,
                'collected_at' => $order->collected_at ?? now(),
                'collected_by' => $order->collected_by ?? $actor->id,
            ]);

            $this->audit->log(AuditEvent::LabSampleCollected, $order, null, ['specimens' => $items->map->fresh()->pluck('specimen_label')->all()], ['lab'], $actor);

            return $order;
        });
    }

    /**
     * @param  array<string, string|int|float>  $values  parameter code => value
     */
    public function recordResults(LabOrderItem $item, array $values, User $actor, ?string $notes = null): LabOrderItem
    {
        $this->assertOpen($item->order);

        match ($item->status) {
            LabItemStatus::Pending => throw AppointmentException::rule('Collect the sample before entering results.'),
            LabItemStatus::Resulted => throw AppointmentException::rule('Results for this test have already been recorded.'),
            LabItemStatus::Cancelled => throw AppointmentException::rule('This test was cancelled.'),
            default => null,
        };

        $parameters = $item->test->parameters->keyBy('code');
        $errors = [];

        foreach ($parameters as $code => $parameter) {
            $value = $values[$code] ?? null;

            if ($value === null || $value === '') {
                $errors["results.{$code}"] = ["Enter a result for {$parameter->name}."];
            } elseif ($parameter->value_type === 'numeric' && ! is_numeric($value)) {
                $errors["results.{$code}"] = ["{$parameter->name} must be a number".($parameter->unit ? " in {$parameter->unit}" : '').'.'];
            } elseif ($parameter->value_type === 'choice' && ! in_array((string) $value, $parameter->choices ?? [], true)) {
                $errors["results.{$code}"] = ["{$parameter->name} must be one of: ".implode(', ', $parameter->choices ?? []).'.'];
            }
        }

        foreach (array_diff(array_keys($values), $parameters->keys()->all()) as $unknown) {
            $errors["results.{$unknown}"] = ['This test has no such parameter.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($item, $values, $actor, $notes, $parameters): LabOrderItem {
            $flags = [];

            foreach ($parameters as $code => $parameter) {
                /** @var LabTestParameter $parameter */
                $flag = $parameter->flag((string) $values[$code]);
                $flags[] = $flag;

                $item->results()->create([
                    'lab_test_parameter_id' => $parameter->id,
                    'value' => (string) $values[$code],
                    'numeric_value' => $parameter->value_type === 'numeric' ? (float) $values[$code] : null,
                    'unit' => $parameter->unit,
                    'reference_range' => $parameter->referenceRange(),
                    'flag' => $flag,
                ]);
            }

            $item->update([
                'status' => LabItemStatus::Resulted,
                'resulted_at' => now(),
                'resulted_by' => $actor->id,
                'result_notes' => $notes,
                'has_abnormal' => collect($flags)->contains(fn ($flag) => $flag->isAbnormal()),
                'has_critical' => collect($flags)->contains(fn ($flag) => $flag->isCritical()),
            ]);

            $order = $item->order;
            $remaining = $order->items()->whereIn('status', [LabItemStatus::Pending, LabItemStatus::Collected])->exists();
            $order->update($remaining ? ['status' => LabOrderStatus::InProgress] : ['status' => LabOrderStatus::Completed, 'completed_at' => now()]);

            $this->audit->log(AuditEvent::LabResultsRecorded, $order, null, array_filter([
                'test' => $item->test->code,
                'abnormal' => $item->has_abnormal,
                'critical' => $item->has_critical,
                'order_completed' => ! $remaining,
            ]), ['lab'], $actor);

            return $item;
        });
    }

    public function cancel(LabOrder $order, User $actor, string $reason): LabOrder
    {
        $this->assertOpen($order);

        if ($order->items()->where('status', LabItemStatus::Resulted)->exists()) {
            throw AppointmentException::rule('Some results are already recorded. This order can no longer be cancelled.');
        }

        DB::transaction(function () use ($order, $actor, $reason): void {
            $order->items()->update(['status' => LabItemStatus::Cancelled]);
            LabOrder::withoutAuditing(fn () => $order->update([
                'status' => LabOrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ]));
            $this->audit->log(AuditEvent::LabOrderCancelled, $order, null, ['reason' => $reason], ['lab'], $actor);
        });

        return $order;
    }

    private function assertOpen(LabOrder $order): void
    {
        if (! $order->status->isOpen()) {
            throw AppointmentException::rule("This lab order is {$order->status->value}.");
        }
    }
}
