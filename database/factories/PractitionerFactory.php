<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Practitioner>
 */
class PractitionerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->staff(),
            'department_id' => Department::factory(),
            'title' => 'Dr.',
            'specialty' => fake()->randomElement(['General Practice', 'Paediatrics', 'Obstetrics', 'Dentistry', 'Ophthalmology']),
            'bio' => fake()->sentence(12),
            'accepts_online_booking' => true,
            'is_active' => true,
        ];
    }

    /**
     * Give the practitioner a weekly schedule on the given days (0 = Sunday).
     *
     * @param  list<int>  $days
     */
    public function workingDays(array $days = [1, 2, 3, 4, 5], string $start = '08:00', string $end = '12:00', int $slotMinutes = 30, int $capacity = 1): static
    {
        return $this->afterCreating(function (Practitioner $practitioner) use ($days, $start, $end, $slotMinutes, $capacity): void {
            foreach ($days as $day) {
                PractitionerSchedule::factory()->for($practitioner)->create([
                    'day_of_week' => $day,
                    'start_time' => $start,
                    'end_time' => $end,
                    'slot_minutes' => $slotMinutes,
                    'capacity_per_slot' => $capacity,
                ]);
            }
        });
    }

    public function offline(): static
    {
        return $this->state(fn (array $attributes) => ['accepts_online_booking' => false]);
    }
}
