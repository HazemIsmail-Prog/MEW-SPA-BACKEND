<?php

namespace Database\Seeders;

use App\Models\Correspondence;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class CorrespondenceSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/documents.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Correspondences data file not found: {$path}");
        }

        $correspondences = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($correspondences)) {
            throw new RuntimeException('Correspondences JSON must decode to an array.');
        }

        // Chunk to stay under DB parameter limits, and use create() so
        // casts/events/timestamps/observers still run.
        foreach (array_chunk($correspondences, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                unset($attributes['ref']);          // drop keys not in the table
                unset($attributes['date']);          // drop keys not in the table
                unset($attributes['hyperlink']);          // drop keys not in the table
                unset($attributes['type']);         // direction is derived from creator party
                unset($attributes['is_completed']); // completion derives from steps
                unset($attributes['contract_id']);  // projects link via pivot

                $attributes['subject'] = $attributes['title'] ?? null;
                unset($attributes['title']);

                Correspondence::create($attributes);
            }
        }
    }
}
