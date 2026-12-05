<?php

namespace Database\Factories;

use App\Models\BalancePolicy;
use App\Models\PolicyPreset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BalancePolicy>
 */
class BalancePolicyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'policy_preset_id' => PolicyPreset::factory(),
            'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null,
            'rules' => config('balance_presets.templates.general.rules'),
            'rules_hash' => hash('sha256', json_encode(config('balance_presets.templates.general.rules'))),
            'preset_version' => 1, 'created_by' => 0, 'reason' => 'Synthetic test configuration',
        ];
    }
}
