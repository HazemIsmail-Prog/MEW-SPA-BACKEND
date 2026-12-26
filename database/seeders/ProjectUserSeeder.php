<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProjectUserSeeder extends Seeder
{
    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/contract_user.json')), true);

        $rows = array_map(fn (array $row): array => [
            'project_id' => $row['contract_id'],
            'user_id' => $row['user_id'],
        ], $rows);

        DB::table('project_user')->insert($rows);
    }
}
