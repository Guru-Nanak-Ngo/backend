<?php

namespace Database\Factories;

use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Practitioner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = CarbonImmutable::now()->addDays(3)->setTime(9, 0);

        return [
            'reference' => Appointment::generateReference(),
            'patient_id' => Patient::factory(),
            'practitioner_id' => Practitioner::factory(),
            'department_id' => fn (array $attributes) => Practitioner::query()->find($attributes['practitioner_id'])->department_id,
            'start_at' => $start,
            'end_at' => $start->addMinutes(30),
            'visit_type' => VisitType::New,
            'reason' => fake()->optional()->sentence(),
            'channel' => AppointmentChannel::Staff,
            'status' => AppointmentStatus::Approved,
            'approved_at' => now(),
            'fee_amount' => 0,
            'currency' => 'KES',
            'payment_status' => PaymentStatus::NotRequired,
        ];
    }

    public function at(CarbonImmutable|string $start, int $minutes = 30): static
    {
        $start = CarbonImmutable::parse($start);

        return $this->state(fn (array $attributes) => ['start_at' => $start, 'end_at' => $start->addMinutes($minutes)]);
    }

    public function status(AppointmentStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => ['status' => AppointmentStatus::Pending, 'approved_at' => null]);
    }

    public function fromPublic(): static
    {
        return $this->state(fn (array $attributes) => ['channel' => AppointmentChannel::PublicWeb]);
    }
}
