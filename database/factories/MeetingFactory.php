<?php

namespace Database\Factories;

use App\Models\Meeting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Meeting>
 */
class MeetingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'date' => fake()->dateTimeBetween('-1 month', '+1 month')->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'location' => fake()->words(2, true),
            'attendees' => fake()->optional()->words(3, true),
            'notes' => fake()->optional()->sentence(),
            'agenda' => fake()->optional()->sentence(),
        ];
    }
}
