<?php

namespace Database\Factories;

use App\Models\Correspondence;
use App\Models\Step;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Step>
 */
class StepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'correspondence_id' => Correspondence::factory(),
            'user_id' => User::factory(),
            'action' => fake()->sentence(),
            'date' => fake()->boolean(70) ? fake()->dateTimeBetween('-1 month', '+1 month')->format('Y-m-d') : null,
            'order' => 1,
            'is_completed' => false,
        ];
    }
}
