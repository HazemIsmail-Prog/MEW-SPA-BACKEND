<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PartySeeder::class,
            UserSeeder::class,
            PermissionSeeder::class,
            ProjectSeeder::class,
            ActionSeeder::class,
            InfoSeeder::class,
            MeetingSeeder::class,
            VacationSeeder::class,
            CorrespondenceSeeder::class,
            StepSeeder::class,
            AttachmentSeeder::class,
            TagSeeder::class,
            ProjectCorrespondenceSeeder::class,
            ProjectUserSeeder::class,
            CorrespondenceTagSeeder::class,
            CorrespondenceUserSeeder::class,
            GeneratedCorrespondenceSeeder::class,
        ]);

    }
}
