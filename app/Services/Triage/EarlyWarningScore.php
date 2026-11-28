<?php

namespace App\Services\Triage;

use App\Enums\Consciousness;
use App\Enums\TriagePriority;
use App\Enums\WarningLevel;

/**
 * Scores a set of observations.
 *
 * Adults (16+): NEWS2 (Royal College of Physicians, SpO₂ scale 1).
 *   0 → low · 1–4 → low · any single parameter 3 → low-medium · 5–6 → medium · 7+ → high
 * Children: NEWS2 is not validated, so only red-flag checks apply (score = null).
 *
 * Flags highlight individual abnormal values. "critical" flags make the
 * suggested priority Emergency regardless of the score.
 *
 * Decision support only: the nurse confirms or overrides the priority.
 */
class EarlyWarningScore
{
    public const NEWS2_MIN_AGE = 16;

    /**
     * @param  array<string, mixed>  $vitals
     * @return array{score: ?int, level: ?WarningLevel, flags: list<array{field: string, severity: string, message: string}>, suggested_priority: TriagePriority, complete: bool}
     */
    public function assess(array $vitals, ?int $ageYears): array
    {
        $isAdult = $ageYears === null || $ageYears >= self::NEWS2_MIN_AGE;
        $flags = $this->flags($vitals, $ageYears);

        [$score, $level, $complete] = $isAdult ? $this->news2($vitals) : [null, null, false];

        $hasCritical = collect($flags)->contains('severity', 'critical');
        $hasWarning = collect($flags)->contains('severity', 'warning');

        $priority = match (true) {
            $hasCritical || $level === WarningLevel::High => TriagePriority::Emergency,
            $hasWarning || in_array($level, [WarningLevel::Medium, WarningLevel::LowMedium], true) => TriagePriority::Urgent,
            default => TriagePriority::Standard,
        };

        return ['score' => $score, 'level' => $level, 'flags' => $flags, 'suggested_priority' => $priority, 'complete' => $complete];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array{0: int, 1: WarningLevel, 2: bool}
     */
    private function news2(array $v): array
    {
        $parts = [
            'respiratory_rate' => $this->band($v['respiratory_rate'] ?? null, [[8, 3], [11, 1], [20, 0], [24, 2]], 3),
            'spo2' => $this->band($v['spo2'] ?? null, [[91, 3], [93, 2], [95, 1]], 0),
            'supplemental_oxygen' => ! empty($v['on_supplemental_oxygen']) ? 2 : 0,
            'temperature_c' => $this->band($v['temperature_c'] ?? null, [[35.0, 3], [36.0, 1], [38.0, 0], [39.0, 1]], 2),
            'systolic_bp' => $this->band($v['systolic_bp'] ?? null, [[90, 3], [100, 2], [110, 1], [219, 0]], 3),
            'pulse_bpm' => $this->band($v['pulse_bpm'] ?? null, [[40, 3], [50, 1], [90, 0], [110, 1], [130, 2]], 3),
            'consciousness' => isset($v['consciousness']) && $v['consciousness'] !== Consciousness::Alert->value ? 3 : 0,
        ];

        $score = array_sum($parts);
        $level = match (true) {
            $score >= 7 => WarningLevel::High,
            $score >= 5 => WarningLevel::Medium,
            in_array(3, $parts, true) => WarningLevel::LowMedium,
            default => WarningLevel::Low,
        };

        $complete = collect(['respiratory_rate', 'spo2', 'temperature_c', 'systolic_bp', 'pulse_bpm', 'consciousness'])
            ->every(fn (string $field) => isset($v[$field]));

        return [$score, $level, $complete];
    }

    /**
     * Score for the first band whose upper bound contains the value; $above beyond the last band.
     *
     * @param  list<array{0: float|int, 1: int}>  $bands  [upper bound inclusive, points]
     */
    private function band(float|int|string|null $value, array $bands, int $above): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        foreach ($bands as [$upper, $points]) {
            if ((float) $value <= $upper) {
                return $points;
            }
        }

        return $above;
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<array{field: string, severity: string, message: string}>
     */
    private function flags(array $v, ?int $age): array
    {
        $flags = [];
        $add = function (string $field, string $severity, string $message) use (&$flags): void {
            $flags[] = ['field' => $field, 'severity' => $severity, 'message' => $message];
        };
        $isChild = $age !== null && $age < self::NEWS2_MIN_AGE;

        if (isset($v['temperature_c'])) {
            $t = (float) $v['temperature_c'];
            match (true) {
                $t >= 40.0 => $add('temperature_c', 'critical', 'Hyperpyrexia (≥ 40 °C)'),
                $t >= 38.0 => $add('temperature_c', 'warning', 'Fever (≥ 38 °C)'),
                $t < 35.0 => $add('temperature_c', 'critical', 'Hypothermia (< 35 °C)'),
                default => null,
            };
        }

        if (isset($v['spo2'])) {
            $s = (int) $v['spo2'];
            match (true) {
                $s < 90 => $add('spo2', 'critical', 'Severe hypoxaemia (SpO₂ < 90%)'),
                $s < 94 => $add('spo2', 'warning', 'Low oxygen saturation (SpO₂ < 94%)'),
                default => null,
            };
        }

        if (isset($v['systolic_bp']) || isset($v['diastolic_bp'])) {
            $sys = (int) ($v['systolic_bp'] ?? 0);
            $dia = (int) ($v['diastolic_bp'] ?? 0);
            match (true) {
                $sys >= 180 || $dia >= 120 => $add('systolic_bp', 'critical', 'Hypertensive crisis (≥ 180/120)'),
                $sys > 0 && $sys < 90 => $add('systolic_bp', 'critical', 'Hypotension (systolic < 90)'),
                $sys >= 140 || $dia >= 90 => $add('systolic_bp', 'warning', 'High blood pressure (≥ 140/90)'),
                default => null,
            };
        }

        if (isset($v['pulse_bpm']) && ! $isChild) {
            $p = (int) $v['pulse_bpm'];
            match (true) {
                $p >= 130 || $p <= 40 => $add('pulse_bpm', 'critical', $p >= 130 ? 'Severe tachycardia (≥ 130 bpm)' : 'Severe bradycardia (≤ 40 bpm)'),
                $p > 100 => $add('pulse_bpm', 'warning', 'Tachycardia (> 100 bpm)'),
                $p < 50 => $add('pulse_bpm', 'warning', 'Bradycardia (< 50 bpm)'),
                default => null,
            };
        }

        if (isset($v['respiratory_rate']) && ! $isChild) {
            $r = (int) $v['respiratory_rate'];
            match (true) {
                $r >= 30 || $r <= 8 => $add('respiratory_rate', 'critical', 'Abnormal breathing rate (≤ 8 or ≥ 30 /min)'),
                $r > 20 => $add('respiratory_rate', 'warning', 'Fast breathing (> 20 /min)'),
                default => null,
            };
        }

        if (isset($v['consciousness']) && $v['consciousness'] !== Consciousness::Alert->value) {
            $add('consciousness', 'critical', 'Reduced level of consciousness or new confusion');
        }

        if (isset($v['blood_glucose_mmol'])) {
            $g = (float) $v['blood_glucose_mmol'];
            match (true) {
                $g < 3.0 => $add('blood_glucose_mmol', 'critical', 'Severe hypoglycaemia (< 3.0 mmol/L)'),
                $g < 3.9 => $add('blood_glucose_mmol', 'warning', 'Hypoglycaemia (< 3.9 mmol/L)'),
                $g > 20.0 => $add('blood_glucose_mmol', 'critical', 'Severe hyperglycaemia (> 20 mmol/L)'),
                $g > 11.1 => $add('blood_glucose_mmol', 'warning', 'Hyperglycaemia (> 11.1 mmol/L)'),
                default => null,
            };
        }

        if (isset($v['pain_score']) && (int) $v['pain_score'] >= 7) {
            $add('pain_score', 'warning', 'Severe pain (≥ 7/10)');
        }

        if (isset($v['muac_cm']) && $age !== null && $age < 5) {
            $m = (float) $v['muac_cm'];
            match (true) {
                $m < 11.5 => $add('muac_cm', 'critical', 'Severe acute malnutrition (MUAC < 11.5 cm)'),
                $m < 12.5 => $add('muac_cm', 'warning', 'Moderate acute malnutrition (MUAC < 12.5 cm)'),
                default => null,
            };
        }

        return $flags;
    }
}
