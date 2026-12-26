<?php

namespace Tests\Feature\Api\V1;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_only_include_the_users_projects(): void
    {
        $user = User::factory()->regularUser()->create();
        $mine = Project::factory()->create(['name' => 'My Alpha Project']);
        $theirs = Project::factory()->create(['name' => 'Other Beta Project']);
        $user->projects()->attach($mine);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'My Alpha Project');

        $this->assertNotSame($theirs->id, $mine->id);
    }

    public function test_reports_search_filters_by_name(): void
    {
        $user = User::factory()->regularUser()->create();
        $user->projects()->attach([
            Project::factory()->create(['name' => 'Alpha One'])->id,
            Project::factory()->create(['name' => 'Beta Two'])->id,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports?search=Alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alpha One');
    }
}
