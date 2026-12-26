<?php

namespace Database\Seeders;

use App\Models\Vacation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class VacationSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/vacations.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Vacations data file not found: {$path}");
        }

        $vacations = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($vacations)) {
            throw new RuntimeException('Vacations JSON must decode to an array.');
        }

        foreach (array_chunk($vacations, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                Vacation::create($attributes);
            }
        }
    }
}
