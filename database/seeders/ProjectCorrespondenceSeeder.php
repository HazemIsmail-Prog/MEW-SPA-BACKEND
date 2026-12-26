<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProjectCorrespondenceSeeder extends Seeder
{
    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/contract_document.json')), true);

        $rows = array_map(fn (array $row): array => [
            'project_id' => $row['contract_id'],
            'correspondence_id' => $row['document_id'],
        ], $rows);

        DB::table('project_correspondence')->insert($rows);
    }
}
