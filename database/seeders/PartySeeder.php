<?php

namespace Database\Seeders;

use App\Models\Party;
use Illuminate\Database\Seeder;

class PartySeeder extends Seeder
{
    public function run(): void
    {
        $parties = json_decode(file_get_contents(database_path('seeders/data/stakeholders.json')), true);
        Party::insert($parties);
    }
}
