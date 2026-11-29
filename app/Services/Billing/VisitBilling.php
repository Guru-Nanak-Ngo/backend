<?php

namespace App\Services\Billing;

use App\Enums\BillCategory;
use App\Enums\BillStatus;
use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Exceptions\AppointmentException;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Payment;
use App\Models\User;
use App\Models\Visit;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * The visit bill: lines from any department, totals, and which lines a payment covered.
 */
class VisitBilling
{
    /**
     * Minutes an unanswered M-Pesa prompt keeps the bill locked against line changes.
     */
    public const PENDING_PAYMENT_LOCK_MINUTES = 5;

    /**
     * "KES 1,250" / "KES 12.50".
     */
    public static function money(float $amount): string
    {
        $currency = app(Settings::class)->get('billing.currency') ?? 'KES';

        return $currency.' '.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }

    public function billFor(Visit $visit): Bill
    {
        return Bill::query()->firstOrCreate(['visit_id' => $visit->id], [
            'patient_id' => $visit->patient_id,
            'currency' => app(Settings::class)->get('billing.currency') ?? 'KES',
        ])->refresh();
    }

    /**
     * Replace the unpaid lines that came from one source (e.g. a prescription item).
     *
     * @param  list<array{description: string, quantity: float|int, unit_price: float|int|string, source?: Model|null}>  $lines
     * @param  list<Model>  $sources  every source whose unpaid lines are being replaced
     */
    public function replaceLines(Bill $bill, BillCategory $category, array $sources, array $lines, ?User $actor): Bill
    {
        return DB::transaction(function () use ($bill, $category, $sources, $lines, $actor): Bill {
            $locked = Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $this->assertNoPaymentInProgress($locked);

            foreach ($sources as $source) {
                if ($this->query($locked, $source)->whereNotNull('paid_at')->exists()) {
                    throw AppointmentException::rule('These items are already paid and can no longer be changed.');
                }

                $this->query($locked, $source)->whereNull('paid_at')->delete();
            }

            foreach ($lines as $line) {
                $quantity = (float) $line['quantity'];
                $unitPrice = (float) $line['unit_price'];

                $locked->items()->create([
                    'category' => $category,
                    'source_type' => isset($line['source']) ? $line['source']->getMorphClass() : null,
                    'source_id' => isset($line['source']) ? $line['source']->getKey() : null,
                    'description' => $line['description'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'amount' => round($quantity * $unitPrice, 2),
                    'created_by' => $actor?->id,
                ]);
            }

            return $this->recalculate($locked);
        });
    }

    /**
     * Unpaid amount for the given sources (0 when everything is paid or nothing was billed).
     *
     * @param  list<Model>  $sources
     */
    public function unpaidFor(Bill $bill, array $sources): float
    {
        return round((float) collect($sources)->sum(fn (Model $source) => $this->query($bill, $source)->whereNull('paid_at')->sum('amount')), 2);
    }

    /**
     * Mark the lines a successful payment covered (those unpaid when it was requested) and refresh totals.
     */
    public function applyPayment(Bill $bill, Payment $payment): Bill
    {
        $bill->items()->whereNull('paid_at')->where('created_at', '<=', $payment->created_at)->update(['paid_at' => $payment->paid_at ?? now()]);

        return $this->recalculate($bill);
    }

    public function recalculate(Bill $bill): Bill
    {
        $successful = $bill->payments()->where('status', TransactionStatus::Success)->get();
        $total = round((float) $bill->items()->sum('amount'), 2);
        $waived = round((float) $successful->where('method', PaymentMethod::Waiver)->sum('amount'), 2);
        $paid = round((float) $successful->where('method', '!=', PaymentMethod::Waiver)->sum('amount'), 2);
        $settled = $total > 0 && $total - $paid - $waived <= 0;

        $bill->update([
            'total' => $total,
            'paid' => $paid,
            'waived' => $waived,
            'status' => $settled ? BillStatus::Settled : BillStatus::Open,
            'settled_at' => $settled ? ($bill->settled_at ?? now()) : null,
        ]);

        return $bill;
    }

    public function assertNoPaymentInProgress(Bill $bill): void
    {
        $pending = $bill->payments()
            ->where('method', PaymentMethod::Mpesa)
            ->where('status', TransactionStatus::Pending)
            ->where('created_at', '>', now()->subMinutes(self::PENDING_PAYMENT_LOCK_MINUTES))
            ->exists();

        if ($pending) {
            throw AppointmentException::conflict('An M-Pesa payment for this bill is in progress. Wait for it to complete before changing the bill.');
        }
    }

    /**
     * @return HasMany<BillItem, Bill>
     */
    private function query(Bill $bill, Model $source)
    {
        return $bill->items()->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey());
    }
}
