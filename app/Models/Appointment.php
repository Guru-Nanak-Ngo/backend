<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\VisitType;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'reference', 'patient_id', 'department_id', 'practitioner_id', 'start_at', 'end_at', 'visit_type', 'reason',
    'staff_notes', 'channel', 'status', 'booked_by', 'approved_by', 'approved_at', 'rejection_reason',
    'cancelled_by', 'cancelled_at', 'cancellation_reason', 'checked_in_at', 'queue_number', 'started_at',
    'completed_at', 'no_show_at', 'reschedule_count', 'fee_amount', 'currency', 'payment_status', 'payment_due_at',
])]
#[Hidden(['id', 'patient_id', 'department_id', 'practitioner_id', 'booked_by', 'approved_by', 'cancelled_by'])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use Auditable, HasFactory, HasUlids;

    /**
     * Characters without look-alikes (no 0/O, 1/I/L) for references read over the phone.
     */
    public const REFERENCE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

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

    public static function generateReference(): string
    {
        do {
            $code = collect(range(1, 6))
                ->map(fn () => self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)])
                ->implode('');
            $reference = 'APT-'.$code;
        } while (self::query()->where('reference', $reference)->exists());

        return $reference;
    }

    public static function normalizeReference(string $reference): string
    {
        $clean = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $reference));

        return 'APT-'.Str::after($clean, 'APT');
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Practitioner, $this>
     */
    public function practitioner(): BelongsTo
    {
        return $this->belongsTo(Practitioner::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by')->withTrashed();
    }

    /**
     * @return HasMany<AppointmentStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(AppointmentStatusChange::class)->orderBy('id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    public function isPaymentOverdue(): bool
    {
        return $this->status === AppointmentStatus::PendingPayment
            && $this->payment_due_at !== null
            && $this->payment_due_at->isPast();
    }

    /**
     * Bookings that currently occupy their slot.
     *
     * @param  Builder<Appointment>  $query
     */
    public function scopeHoldingCapacity(Builder $query): void
    {
        $query->whereIn('status', AppointmentStatus::holdingCapacity())
            ->where(fn (Builder $inner) => $inner
                ->where('status', '!=', AppointmentStatus::PendingPayment)
                ->orWhereNull('payment_due_at')
                ->orWhere('payment_due_at', '>', now()));
    }

    /**
     * @param  Builder<Appointment>  $query
     */
    public function scopeUpcoming(Builder $query): void
    {
        $query->whereIn('status', [AppointmentStatus::PendingPayment, AppointmentStatus::Pending, AppointmentStatus::Approved])
            ->where('start_at', '>=', now());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_at' => 'immutable_datetime',
            'end_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'checked_in_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'no_show_at' => 'immutable_datetime',
            'payment_due_at' => 'immutable_datetime',
            'status' => AppointmentStatus::class,
            'channel' => AppointmentChannel::class,
            'visit_type' => VisitType::class,
            'payment_status' => PaymentStatus::class,
            'fee_amount' => 'decimal:2',
            'reschedule_count' => 'integer',
            'queue_number' => 'integer',
        ];
    }
}
