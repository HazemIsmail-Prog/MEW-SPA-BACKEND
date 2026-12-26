<?php

namespace Database\Seeders;

use App\Models\Meeting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class MeetingSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/meetings.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Meetings data file not found: {$path}");
        }

        $meetings = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($meetings)) {
            throw new RuntimeException('Meetings JSON must decode to an array.');
        }

        foreach (array_chunk($meetings, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                Meeting::create($attributes);
            }
        }
    }
}
