<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\PrescriptionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'patient_id', 'visit_id', 'appointment_id', 'consultation_id', 'prescribed_by', 'status', 'notes', 'prescribed_at',
    'charged_at', 'charged_by', 'dispensed_at', 'dispensed_by', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
])]
#[Hidden(['id', 'patient_id', 'visit_id', 'appointment_id', 'consultation_id', 'prescribed_by', 'charged_by', 'dispensed_by', 'cancelled_by'])]
class Prescription extends Model
{
    use Auditable, HasUlids;

    protected static function booted(): void
    {
        static::created(function (Prescription $prescription): void {
            $prescription->prescription_no = sprintf('RX-%06d', $prescription->id);
            $prescription->saveQuietly();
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
     * @return HasMany<PrescriptionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class)->orderBy('id');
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
    public function prescribedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prescribed_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function dispensedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispensed_by')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PrescriptionStatus::class,
            'prescribed_at' => 'immutable_datetime',
            'charged_at' => 'immutable_datetime',
            'dispensed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
