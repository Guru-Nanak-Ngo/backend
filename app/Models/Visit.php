<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\HospitalVisitType;
use App\Enums\TriagePriority;
use App\Enums\TriageStatus;
use App\Enums\VisitStatus;
use Database\Factories\VisitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A patient's time in the hospital. At most one active visit per patient.
 */
#[Fillable([
    'patient_id', 'appointment_id', 'type', 'status', 'department_id', 'practitioner_id', 'location', 'notes',
    'opened_by', 'opened_at', 'closed_by', 'closed_at', 'checkout_reason',
    'triage_status', 'triage_priority', 'suggested_priority', 'triage_override_reason', 'chief_complaint', 'triaged_by', 'triaged_at',
])]
#[Hidden(['id', 'patient_id', 'appointment_id', 'department_id', 'practitioner_id', 'opened_by', 'closed_by', 'triaged_by'])]
class Visit extends Model
{
    /** @use HasFactory<VisitFactory> */
    use Auditable, HasFactory, HasUlids;

    protected static function booted(): void
    {
        static::created(function (Visit $visit): void {
            $visit->visit_no = sprintf('V-%06d', $visit->id);
            $visit->saveQuietly();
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
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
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
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    /**
     * Tags currently paired to this visit.
     *
     * @return HasMany<TagAssignment, $this>
     */
    public function activeTagAssignments(): HasMany
    {
        return $this->hasMany(TagAssignment::class)->whereNull('released_at');
    }

    /**
     * @return HasMany<VitalSign, $this>
     */
    public function vitals(): HasMany
    {
        return $this->hasMany(VitalSign::class)->orderBy('recorded_at')->orderBy('id');
    }

    /**
     * @return HasOne<VitalSign, $this>
     */
    public function latestVitals(): HasOne
    {
        return $this->hasOne(VitalSign::class)->latestOfMany('recorded_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triagedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triaged_by')->withTrashed();
    }

    public function isTriaged(): bool
    {
        return $this->triage_status === TriageStatus::Done;
    }

    public function isActive(): bool
    {
        return $this->status === VisitStatus::Active;
    }

    /**
     * @param  Builder<Visit>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', VisitStatus::Active);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => HospitalVisitType::class,
            'triage_status' => TriageStatus::class,
            'triage_priority' => TriagePriority::class,
            'suggested_priority' => TriagePriority::class,
            'triaged_at' => 'immutable_datetime',
            'status' => VisitStatus::class,
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }
}
