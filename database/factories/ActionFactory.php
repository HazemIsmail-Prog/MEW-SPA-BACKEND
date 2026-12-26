<?php

namespace Database\Factories;

use App\Models\Action;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Action>
 */
class ActionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'created_by' => User::factory(),
            'date' => fake()->dateTimeBetween('-1 month', 'now')->format('Y-m-d'),
            'authority' => fake()->optional()->word(),
            'description' => fake()->optional()->sentence(),
            'notes' => fake()->optional()->sentence(),
            'is_milestone' => false,
        ];
    }
}
