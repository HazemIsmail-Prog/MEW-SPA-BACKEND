<?php

namespace Database\Seeders;

use App\Models\Step;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class StepSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/steps.json');
        if (! File::exists($path)) {
            throw new RuntimeException("Steps data file not found: {$path}");
        }

        $steps = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($steps)) {
            throw new RuntimeException('Steps JSON must decode to an array.');
        }

        foreach (array_chunk($steps, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                $attributes['correspondence_id'] = $attributes['document_id'];
                unset($attributes['document_id']);

                Step::create($attributes);
            }
        }
    }
}
