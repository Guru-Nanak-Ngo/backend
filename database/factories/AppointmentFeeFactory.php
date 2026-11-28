<?php

namespace Database\Factories;

use App\Models\AppointmentFee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppointmentFee>
 */
class AppointmentFeeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'label' => 'Consultation',
            'department_id' => null,
            'practitioner_id' => null,
            'visit_type' => null,
            'amount' => 1000,
            'is_active' => true,
        ];
    }
}
