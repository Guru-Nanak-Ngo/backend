<?php

namespace App\Services\Pharmacy;

use App\Enums\AuditEvent;
use App\Enums\StockMovementReason;
use App\Exceptions\AppointmentException;
use App\Models\Drug;
use App\Models\DrugStockMovement;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Quantity on hand. Every change locks the drug row and writes a movement; stock never goes negative.
 */
class StockLedger
{
    public function __construct(private AuditLogger $audit) {}

    public function move(Drug $drug, int $change, StockMovementReason $reason, ?User $actor, ?string $reference = null, ?string $note = null): DrugStockMovement
    {
        if ($change === 0) {
            throw AppointmentException::rule('Enter a quantity other than zero.');
        }

        return DB::transaction(function () use ($drug, $change, $reason, $actor, $reference, $note): DrugStockMovement {
            $locked = Drug::query()->whereKey($drug->id)->lockForUpdate()->firstOrFail();
            $balance = $locked->stock_quantity + $change;

            if ($balance < 0) {
                throw AppointmentException::rule("Only {$locked->stock_quantity} {$this->plural($locked->unit, $locked->stock_quantity)} of {$locked->displayName()} in stock.");
            }

            Drug::withoutAuditing(fn () => $locked->update(['stock_quantity' => $balance]));
            $drug->setRawAttributes($locked->getAttributes(), true);

            $movement = $locked->movements()->create([
                'change' => $change,
                'balance_after' => $balance,
                'reason' => $reason,
                'reference' => $reference,
                'note' => $note,
                'user_id' => $actor?->id,
            ]);

            if ($reason !== StockMovementReason::Dispense) {
                $this->audit->log(AuditEvent::StockAdjusted, $locked, ['stock_quantity' => $balance - $change], array_filter([
                    'stock_quantity' => $balance,
                    'reason' => $reason->value,
                    'note' => $note,
                ]), ['pharmacy'], $actor);
            }

            return $movement;
        });
    }

    public function plural(string $unit, int $quantity): string
    {
        return $quantity === 1 || in_array($unit, ['ml', 'g'], true) ? $unit : "{$unit}s";
    }
}
