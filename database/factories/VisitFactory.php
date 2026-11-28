<?php

namespace Database\Factories;

use App\Enums\HospitalVisitType;
use App\Enums\VisitStatus;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Visit>
 */
class VisitFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'type' => HospitalVisitType::Outpatient,
            'status' => VisitStatus::Active,
            'opened_at' => now(),
        ];
    }

    public function checkedOut(): static
    {
        return $this->state(fn (array $attributes) => ['status' => VisitStatus::CheckedOut, 'closed_at' => now()]);
    }

    public function inpatient(string $location = 'Ward 3, Bed 12'): static
    {
        return $this->state(fn (array $attributes) => ['type' => HospitalVisitType::Inpatient, 'location' => $location]);
    }
}
