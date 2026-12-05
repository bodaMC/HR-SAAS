<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\OvertimeTimeBalance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeTimeBalance>
 */
class OvertimeTimeBalanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(), 'earned_minutes' => 0, 'used_minutes' => 0, 'pending_minutes' => 0,
        ];
    }
}
