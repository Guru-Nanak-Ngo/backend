<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\Consciousness;
use App\Enums\TriagePriority;
use App\Enums\WarningLevel;
use Database\Factories\VitalSignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One set of observations. Never edited: a correction is recorded as a new reading.
 */
#[Fillable([
    'visit_id', 'patient_id', 'recorded_by', 'recorded_at', 'temperature_c', 'pulse_bpm', 'respiratory_rate',
    'systolic_bp', 'diastolic_bp', 'spo2', 'on_supplemental_oxygen', 'weight_kg', 'height_cm', 'bmi', 'pain_score',
    'blood_glucose_mmol', 'muac_cm', 'consciousness', 'notes', 'early_warning_score', 'warning_level', 'flags',
    'suggested_priority',
])]
#[Hidden(['id', 'visit_id', 'patient_id', 'recorded_by'])]
class VitalSign extends Model
{
    /** @use HasFactory<VitalSignFactory> */
    use Auditable, HasFactory, HasUlids;

    public const MEASUREMENTS = [
        'temperature_c', 'pulse_bpm', 'respiratory_rate', 'systolic_bp', 'diastolic_bp', 'spo2', 'on_supplemental_oxygen',
        'weight_kg', 'height_cm', 'pain_score', 'blood_glucose_mmol', 'muac_cm', 'consciousness',
    ];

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
     * @return BelongsTo<Visit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'immutable_datetime',
            'temperature_c' => 'float',
            'weight_kg' => 'float',
            'height_cm' => 'float',
            'bmi' => 'float',
            'blood_glucose_mmol' => 'float',
            'muac_cm' => 'float',
            'on_supplemental_oxygen' => 'boolean',
            'consciousness' => Consciousness::class,
            'warning_level' => WarningLevel::class,
            'suggested_priority' => TriagePriority::class,
            'flags' => 'array',
        ];
    }
}
