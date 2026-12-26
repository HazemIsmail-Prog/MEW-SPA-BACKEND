<?php

namespace Database\Seeders;

use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class TagSeeder extends Seeder
{
    public function run(): void
    {

        $path = database_path('seeders/data/tags.json');
        if (! File::exists($path)) {
            throw new RuntimeException("Tags data file not found: {$path}");
        }

        $tags = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($tags)) {
            throw new RuntimeException('Tags JSON must decode to an array.');
        }

        foreach (array_chunk($tags, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                Tag::create($attributes);
            }
        }
    }
}
