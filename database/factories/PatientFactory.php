<?php

namespace Database\Factories;

use App\Enums\Gender;
use App\Enums\IdentificationType;
use App\Enums\PatientSource;
use App\Enums\RegistrationStatus;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $gender = fake()->randomElement([Gender::Male, Gender::Female]);

        return [
            'first_name' => fake()->firstName($gender->value),
            'last_name' => fake()->lastName(),
            'other_names' => fake()->optional(0.3)->firstName(),
            'gender' => $gender,
            'date_of_birth' => fake()->dateTimeBetween('-85 years', '-1 year')->format('Y-m-d'),
            'phone' => '2547'.fake()->unique()->numerify('########'),
            'email' => fake()->optional(0.5)->safeEmail(),
            'identification_type' => IdentificationType::NationalId,
            'identification_number' => fake()->unique()->numerify('2#######'),
            'county' => fake()->randomElement(['Nairobi', 'Kiambu', 'Nakuru', 'Mombasa', 'Kisumu', 'Machakos']),
            'address' => fake()->optional()->address(),
            'next_of_kin_name' => fake()->optional()->name(),
            'next_of_kin_phone' => fake()->optional()->numerify('2547########'),
            'next_of_kin_relationship' => fake()->optional()->randomElement(['Spouse', 'Parent', 'Sibling', 'Child', 'Guardian']),
            'source' => PatientSource::Staff,
            'registration_status' => RegistrationStatus::Registered,
            'registered_at' => now(),
        ];
    }

    /**
     * Linked to a patient-app user account.
     */
    public function forUser(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => $user->id,
            'email' => $user->email,
            'source' => PatientSource::PatientApp,
        ]);
    }

    public function fromPublicBooking(): static
    {
        return $this->provisional()->state(fn (array $attributes) => ['source' => PatientSource::Public]);
    }

    /**
     * Created by a booking with minimal details, awaiting registration at reception.
     */
    public function provisional(): static
    {
        return $this->state(fn (array $attributes) => [
            'registration_status' => RegistrationStatus::Provisional,
            'registered_at' => null,
            'identification_type' => null,
            'identification_number' => null,
            'county' => null,
            'next_of_kin_name' => null,
            'next_of_kin_phone' => null,
        ]);
    }
}
