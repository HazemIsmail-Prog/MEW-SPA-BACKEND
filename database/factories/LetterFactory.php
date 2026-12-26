<?php

namespace Database\Factories;

use App\Models\Letter;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Letter>
 */
class LetterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'code' => false,
            'internal' => false,
            'official' => false,
            'has_attachments' => false,
            'address' => fake()->optional()->address(),
            'prefix' => 'السادة',
            'sender' => fake()->words(3, true),
            'receiver' => fake()->words(3, true),
            'subject' => fake()->sentence(),
            'copyTo' => fake()->words(3, true),
            'body' => fake()->paragraph(),
        ];
    }
}
