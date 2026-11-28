<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\LabOrderStatus;
use App\Enums\LabPriority;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'patient_id', 'visit_id', 'appointment_id', 'consultation_id', 'ordered_by', 'priority', 'status', 'clinical_notes',
    'ordered_at', 'collected_at', 'collected_by', 'completed_at', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
])]
#[Hidden(['id', 'patient_id', 'visit_id', 'appointment_id', 'consultation_id', 'ordered_by', 'collected_by', 'cancelled_by'])]
class LabOrder extends Model
{
    use Auditable, HasUlids;

    protected static function booted(): void
    {
        static::created(function (LabOrder $order): void {
            $order->order_no = sprintf('LAB-%06d', $order->id);
            $order->saveQuietly();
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

    /**
     * @return HasMany<LabOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(LabOrderItem::class)->orderBy('id');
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
     * @return BelongsTo<User, $this>
     */
    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => LabOrderStatus::class,
            'priority' => LabPriority::class,
            'ordered_at' => 'immutable_datetime',
            'collected_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
