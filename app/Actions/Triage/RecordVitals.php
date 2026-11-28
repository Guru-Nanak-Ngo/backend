<?php

namespace App\Actions\Triage;

use App\Exceptions\AppointmentException;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Triage\EarlyWarningScore;
use Illuminate\Support\Facades\DB;

/**
 * Saves one set of observations, computes BMI, the early warning score, flags and a
 * suggested triage priority.
 */
class RecordVitals
{
    public function __construct(private EarlyWarningScore $scorer) {}

    /**
     * @param  array<string, mixed>  $measurements
     */
    public function handle(Visit $visit, array $measurements, User $actor, ?string $notes = null, ?string $chiefComplaint = null): VitalSign
    {
        if (! $visit->isActive()) {
            throw AppointmentException::rule('Vitals can only be recorded for an active visit.');
        }

        $measurements = array_filter($measurements, fn ($value) => $value !== null && $value !== '');

        if (collect($measurements)->except('on_supplemental_oxygen')->isEmpty()) {
            throw AppointmentException::rule('Record at least one measurement.');
        }

        $age = $visit->patient->date_of_birth?->age;
        $assessment = $this->scorer->assess($measurements, $age);
        $bmi = isset($measurements['weight_kg'], $measurements['height_cm']) && (float) $measurements['height_cm'] > 0
            ? round((float) $measurements['weight_kg'] / (((float) $measurements['height_cm'] / 100) ** 2), 1)
            : null;

        return DB::transaction(function () use ($visit, $measurements, $actor, $notes, $chiefComplaint, $assessment, $bmi): VitalSign {
            $vitals = $visit->vitals()->create([
                ...$measurements,
                'patient_id' => $visit->patient_id,
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
                'bmi' => $bmi,
                'notes' => $notes,
                'early_warning_score' => $assessment['score'],
                'warning_level' => $assessment['level'],
                'flags' => $assessment['flags'],
                'suggested_priority' => $assessment['suggested_priority'],
            ]);

            Visit::withoutAuditing(fn () => $visit->update(array_filter([
                'suggested_priority' => $assessment['suggested_priority'],
                'chief_complaint' => $chiefComplaint,
            ])));

            return $vitals->refresh();
        });
    }
}
