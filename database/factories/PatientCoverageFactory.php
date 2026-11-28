<?php

namespace Database\Factories;

use App\Enums\CoverageStatus;
use App\Models\Patient;
use App\Models\PatientCoverage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PatientCoverage>
 */
class PatientCoverageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'provider' => 'sha',
            'member_number' => 'CR'.fake()->unique()->numerify('##########'),
            'status' => CoverageStatus::Active,
            'scheme' => 'SHIF',
            'member_type' => 'principal',
            'source' => 'sha_lookup',
            'verified_at' => now(),
        ];
    }
}
