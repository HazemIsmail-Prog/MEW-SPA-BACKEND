<?php

namespace Tests\Feature\Api\V1;

use App\Models\Meeting;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Weekly sync',
            'date' => '2026-12-20',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'location' => 'Room 1',
            ...$overrides,
        ];
    }

    public function test_admin_can_crud_meeting_with_projects(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $project = Project::factory()->create();

        $id = $this->postJson('/api/v1/meetings', $this->payload([
            'project_ids' => [$project->id],
        ]))->assertCreated()
            ->assertJsonPath('data.project_ids.0', $project->id)
            ->json('data.id');

        $this->putJson('/api/v1/meetings/'.$id, $this->payload([
            'title' => 'Weekly sync moved',
            'project_ids' => [$project->id],
        ]))->assertOk()->assertJsonPath('data.title', 'Weekly sync moved');

        $this->deleteJson('/api/v1/meetings/'.$id)->assertOk();
        $this->assertDatabaseMissing('meetings', ['id' => $id]);
    }

    public function test_meeting_index_month_year_range(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        Meeting::factory()->create(['date' => '2026-12-20']);
        Meeting::factory()->create(['date' => '2027-06-20']);

        $this->getJson('/api/v1/meetings?month=12&year=2026')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_manager_can_view_but_not_create_meetings(): void
    {
        Sanctum::actingAs(User::factory()->manager()->create());

        $this->getJson('/api/v1/meetings')->assertOk();
        $this->postJson('/api/v1/meetings', $this->payload())->assertForbidden();
    }

    public function test_regular_user_cannot_view_meetings(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/meetings')->assertForbidden();
    }
}
