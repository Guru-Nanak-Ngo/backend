<?php

namespace Database\Factories;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Models\Appointment;
use App\Models\Consultation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Consultation>
 */
class ConsultationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory()->status(AppointmentStatus::InProgress),
            'patient_id' => fn (array $attributes) => Appointment::query()->find($attributes['appointment_id'])->patient_id,
            'practitioner_id' => fn (array $attributes) => Appointment::query()->find($attributes['appointment_id'])->practitioner_id,
            'status' => ConsultationStatus::AwaitingConsent,
            'language' => 'en-KE',
            'started_at' => now(),
        ];
    }

    public function recording(): static
    {
        return $this->state(fn (array $attributes) => ['status' => ConsultationStatus::Recording, 'consent_confirmed_at' => now()]);
    }
}
