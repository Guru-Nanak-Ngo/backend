<?php

namespace Database\Factories;

use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PractitionerSchedule>
 */
class PractitionerScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'practitioner_id' => Practitioner::factory(),
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
            'slot_minutes' => 30,
            'capacity_per_slot' => 1,
            'effective_from' => null,
            'effective_until' => null,
            'is_active' => true,
        ];
    }
}
