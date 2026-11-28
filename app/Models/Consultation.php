<?php

namespace App\Models;

use App\Enums\ConsultationStatus;
use Database\Factories\ConsultationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Not Auditable on purpose: transcripts and notes are PHI, so actions are logged as
 * explicit consultation_* audit events without their text.
 */
#[Fillable([
    'appointment_id', 'visit_id', 'patient_id', 'practitioner_id', 'status', 'language', 'consent_confirmed_at',
    'consent_confirmed_by', 'started_at', 'ended_at', 'draft_notes', 'final_notes', 'ai_model', 'ai_generated_at',
    'ai_error', 'signed_by', 'signed_at',
])]
#[Hidden(['id', 'appointment_id', 'visit_id', 'patient_id', 'practitioner_id', 'consent_confirmed_by', 'signed_by'])]
class Consultation extends Model
{
    /** @use HasFactory<ConsultationFactory> */
    use HasFactory, HasUlids;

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
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /**
     * @return BelongsTo<Visit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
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
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by')->withTrashed();
    }

    /**
     * @return HasMany<ConsultationSegment, $this>
     */
    public function segments(): HasMany
    {
        return $this->hasMany(ConsultationSegment::class)->orderBy('sequence');
    }

    public function transcript(): string
    {
        return $this->segments->pluck('text')->filter()->implode(' ');
    }

    public function nextSequence(): int
    {
        return (int) $this->segments()->max('sequence') + ($this->segments()->exists() ? 1 : 0);
    }

    public function isConductedBy(User $user): bool
    {
        return $this->practitioner?->user_id === $user->id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConsultationStatus::class,
            'consent_confirmed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'ai_generated_at' => 'immutable_datetime',
            'signed_at' => 'immutable_datetime',
            'draft_notes' => 'array',
            'final_notes' => 'array',
        ];
    }
}
