<?php

namespace App\Models;

use App\Enums\BillStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['patient_id', 'visit_id', 'status', 'currency', 'total', 'paid', 'waived', 'settled_at'])]
#[Hidden(['id', 'patient_id', 'visit_id'])]
class Bill extends Model
{
    use HasUlids;

    protected static function booted(): void
    {
        static::created(function (Bill $bill): void {
            $bill->bill_no = sprintf('BILL-%06d', $bill->id);
            $bill->saveQuietly();
        });
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function balance(): float
    {
        return round(max(0, (float) $this->total - (float) $this->paid - (float) $this->waived), 2);
    }

    /**
     * @return HasMany<BillItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Visit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BillStatus::class,
            'total' => 'decimal:2',
            'paid' => 'decimal:2',
            'waived' => 'decimal:2',
            'settled_at' => 'immutable_datetime',
        ];
    }
}
