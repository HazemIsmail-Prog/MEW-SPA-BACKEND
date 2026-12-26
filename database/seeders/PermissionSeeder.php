<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    /**
     * Upsert the full permission catalog. Existing grants are left
     * untouched; users only ever hold explicitly granted permissions.
     */
    public function run(): void
    {
        foreach (PermissionCatalog::all() as $definition) {
            Permission::query()->updateOrCreate(
                ['name' => $definition['name']],
                ['label' => $definition['label'], 'group' => $definition['group']],
            );
        }
    }
}
