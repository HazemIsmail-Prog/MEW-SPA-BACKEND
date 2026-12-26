<?php

namespace Database\Seeders;

use App\Models\Letter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class GeneratedCorrespondenceSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/letters.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Generated correspondences data file not found: {$path}");
        }

        $letters = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($letters)) {
            throw new RuntimeException('Generated correspondences JSON must decode to an array.');
        }

        // Chunk to stay under DB parameter limits, and use create() so
        // casts/events/timestamps/observers still run.
        foreach (array_chunk($letters, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                Letter::create($attributes);
            }
        }
    }
}
