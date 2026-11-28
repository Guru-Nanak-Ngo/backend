<?php

namespace Database\Factories;

use App\Enums\ScheduleExceptionType;
use App\Models\ScheduleException;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleException>
 */
class ScheduleExceptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'practitioner_id' => null,
            'date' => now()->addWeek()->toDateString(),
            'start_time' => null,
            'end_time' => null,
            'type' => ScheduleExceptionType::Unavailable,
            'reason' => fake()->randomElement(['Annual leave', 'Training', 'Public holiday']),
        ];
    }
}
