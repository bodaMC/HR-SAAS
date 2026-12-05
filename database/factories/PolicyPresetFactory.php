<?php

namespace Database\Factories;

use App\Models\PolicyPreset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PolicyPreset>
 */
class PolicyPresetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => 'preset-'.fake()->uuid(), 'name' => 'Synthetic policy preset',
            'template_key' => 'general', 'template_version' => 1,
            'rules' => config('balance_presets.templates.general.rules'), 'base_rules' => config('balance_presets.templates.general.rules'),
            'created_by' => 0, 'is_active' => true,
        ];
    }
}
