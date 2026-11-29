<?php

namespace Database\Factories;

use App\Models\Drug;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Drug>
 */
class DrugFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('DRG-####')),
            'name' => ucfirst(fake()->unique()->word()).'ine',
            'generic_name' => null,
            'form' => 'tablet',
            'strength' => '500mg',
            'unit' => 'tablet',
            'unit_price' => 10,
            'stock_quantity' => 100,
            'reorder_level' => 20,
            'is_active' => true,
        ];
    }

    public function outOfStock(): static
    {
        return $this->state(['stock_quantity' => 0]);
    }
}
