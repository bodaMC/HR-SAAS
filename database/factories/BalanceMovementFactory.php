<?php

namespace Database\Factories;

use App\Models\BalanceMovement;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BalanceMovement>
 */
class BalanceMovementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(), 'source_key' => fake()->uuid(),
            'kind' => 'manual_adjustment', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '0',
            'effective_date' => now()->toDateString(), 'metadata' => [], 'reason' => 'Synthetic adjustment',
        ];
    }
}
