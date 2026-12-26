<?php

namespace Database\Seeders;

use App\Models\Info;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class InfoSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/info.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Info data file not found: {$path}");
        }

        $infos = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($infos)) {
            throw new RuntimeException('Info JSON must decode to an array.');
        }

        foreach (array_chunk($infos, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                $attributes['project_id'] = $attributes['contract_id'] ?? null;
                unset($attributes['contract_id']);

                Info::create($attributes);
            }
        }
    }
}
