<?php

namespace Database\Factories;

use App\Models\Correspondence;
use App\Models\Party;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Correspondence>
 */
class CorrespondenceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'created_by' => User::factory(),
            'from_id' => Party::factory(),
            'to_id' => Party::factory(),
            'subject' => fake()->sentence(),
            'ref_no' => fake()->optional()->numerify('MEW-2026-####'),
            'party_ref_no' => fake()->optional()->word(),
            'content' => fake()->optional()->paragraph(),
            'notes' => fake()->optional()->sentence(),
            'ref_date' => now()->toDateString(),
            'party_ref_date' => fake()->boolean(70) ? fake()->dateTimeBetween('-2 months', 'now')->format('Y-m-d') : null,
            'alert_after' => 0,
        ];
    }
}
