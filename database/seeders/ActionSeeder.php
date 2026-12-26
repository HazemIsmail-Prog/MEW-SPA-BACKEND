<?php

namespace Database\Seeders;

use App\Models\Action;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ActionSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/actions.json');

        if (! File::exists($path)) {
            throw new RuntimeException("Actions data file not found: {$path}");
        }

        $actions = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($actions)) {
            throw new RuntimeException('Actions JSON must decode to an array.');
        }

        foreach (array_chunk($actions, 500) as $chunk) {
            foreach ($chunk as $attributes) {
                $attributes['project_id'] = $attributes['contract_id'] ?? null;
                unset($attributes['contract_id']);

                if (isset($attributes['is_milestone'])) {
                    $attributes['is_milestone'] = (bool) $attributes['is_milestone'];
                }

                Action::create($attributes);
            }
        }
    }
}
