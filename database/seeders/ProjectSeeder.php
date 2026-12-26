<?php

namespace Database\Seeders;

use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    public function run(): void
    {
        $projects = json_decode(file_get_contents(database_path('seeders/data/contracts.json')), true);

        // Projects are flat: the legacy parent contract_id is dropped.
        $projects = array_map(function (array $project): array {
            unset($project['contract_id']);

            return $project;
        }, $projects);

        Project::insert($projects);
    }
}
