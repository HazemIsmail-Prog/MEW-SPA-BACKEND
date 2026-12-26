<?php

namespace Database\Factories;

use App\Models\Correspondence;
use App\Models\CorrespondenceRelation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CorrespondenceRelation>
 */
class CorrespondenceRelationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => Correspondence::factory(),
            'child_id' => Correspondence::factory(),
        ];
    }
}
