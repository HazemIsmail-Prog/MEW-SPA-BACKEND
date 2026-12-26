<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CorrespondenceTagSeeder extends Seeder
{
    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/document_tag.json')), true);

        $rows = array_map(fn (array $row): array => [
            'correspondence_id' => $row['document_id'],
            'tag_id' => $row['tag_id'],
        ], $rows);

        DB::table('correspondence_tag')->insert($rows);
    }
}
