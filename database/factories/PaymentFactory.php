<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Models\Appointment;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'patient_id' => fn (array $attributes) => Appointment::query()->find($attributes['appointment_id'])->patient_id,
            'method' => PaymentMethod::Mpesa,
            'status' => TransactionStatus::Pending,
            'amount' => 1000,
            'currency' => 'KES',
            'phone' => '254712345678',
            'merchant_request_id' => (string) Str::uuid(),
            'checkout_request_id' => 'ws_CO_'.fake()->unique()->numerify('##############'),
            'environment' => 'sandbox',
        ];
    }
}
