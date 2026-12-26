<?php

namespace Database\Factories;

use App\Models\Info;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Info>
 */
class InfoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'key' => fake()->unique()->word(),
            'value' => fake()->sentence(),
            'index' => 0,
        ];
    }
}
