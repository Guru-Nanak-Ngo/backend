<?php

namespace Database\Factories;

use App\Enums\TriagePriority;
use App\Models\Visit;
use App\Models\VitalSign;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VitalSign>
 */
class VitalSignFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'patient_id' => fn (array $attributes) => Visit::query()->find($attributes['visit_id'])->patient_id,
            'recorded_at' => now(),
            'temperature_c' => 36.8,
            'pulse_bpm' => 76,
            'respiratory_rate' => 16,
            'systolic_bp' => 122,
            'diastolic_bp' => 78,
            'spo2' => 98,
            'consciousness' => 'alert',
            'early_warning_score' => 0,
            'warning_level' => 'low',
            'flags' => [],
            'suggested_priority' => TriagePriority::Standard,
        ];
    }
}
