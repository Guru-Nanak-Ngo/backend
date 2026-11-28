<?php

namespace Database\Factories;

use App\Enums\TagStatus;
use App\Models\PatientTag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PatientTag>
 */
class PatientTagFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rfid_uid' => null,
            'label' => 'Wristbands A',
            'status' => TagStatus::Available,
        ];
    }

    public function withRfid(?string $uid = null): static
    {
        return $this->state(fn (array $attributes) => ['rfid_uid' => $uid ?? strtoupper(fake()->unique()->regexify('04[0-9A-F]{12}'))]);
    }

    public function lost(): static
    {
        return $this->state(fn (array $attributes) => ['status' => TagStatus::Lost, 'lost_at' => now()]);
    }
}
