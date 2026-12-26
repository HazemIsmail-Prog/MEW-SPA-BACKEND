<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CorrespondenceUserSeeder extends Seeder
{
    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/document_user.json')), true);

        $rows = array_map(fn (array $row): array => [
            'correspondence_id' => $row['document_id'],
            'user_id' => $row['user_id'],
        ], $rows);

        DB::table('correspondence_user')->insert($rows);
    }
}
