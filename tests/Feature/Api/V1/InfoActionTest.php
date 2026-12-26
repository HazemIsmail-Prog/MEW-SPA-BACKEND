<?php

namespace Tests\Feature\Api\V1;

use App\Models\Action;
use App\Models\Info;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InfoActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_infos(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $project = Project::factory()->create();

        $id = $this->postJson('/api/v1/projects/'.$project->id.'/infos', [
            'key' => 'Manager',
            'value' => 'Some One',
        ])->assertCreated()->assertJsonPath('data.key', 'Manager')->json('data.id');

        $this->assertDatabaseHas('info', ['id' => $id, 'project_id' => $project->id]);

        $this->putJson('/api/v1/projects/'.$project->id.'/infos/'.$id, [
            'key' => 'Manager',
            'value' => 'Some One Else',
        ])->assertOk()->assertJsonPath('data.value', 'Some One Else');

        $this->getJson('/api/v1/projects/'.$project->id.'/infos')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson('/api/v1/projects/'.$project->id.'/infos/'.$id)->assertOk();
        $this->assertDatabaseMissing('info', ['id' => $id]);
    }

    public function test_regular_user_cannot_create_info(): void
    {
        $project = Project::factory()->create();

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->postJson('/api/v1/projects/'.$project->id.'/infos', [
            'key' => 'Manager',
            'value' => 'Some One',
        ])->assertForbidden();
    }

    public function test_user_can_create_action_and_creator_can_update_it(): void
    {
        $project = Project::factory()->create();
        $creator = User::factory()->regularUser()->create();
        $other = User::factory()->regularUser()->create();

        Sanctum::actingAs($creator);

        $id = $this->postJson('/api/v1/projects/'.$project->id.'/actions', [
            'date' => '2026-12-15',
            'description' => 'Kickoff done',
            'is_milestone' => true,
        ])->assertCreated()
            ->assertJsonPath('data.created_by', $creator->id)
            ->assertJsonPath('data.is_milestone', true)
            ->json('data.id');

        Sanctum::actingAs($other);

        $this->putJson('/api/v1/projects/'.$project->id.'/actions/'.$id, [
            'date' => '2026-12-16',
            'description' => 'Hijacked',
        ])->assertForbidden();

        Sanctum::actingAs($creator);

        $this->putJson('/api/v1/projects/'.$project->id.'/actions/'.$id, [
            'date' => '2026-12-16',
            'description' => 'Updated note',
        ])->assertOk()->assertJsonPath('data.description', 'Updated note');

        $this->assertInstanceOf(Action::class, Action::find($id));
        $this->assertInstanceOf(Info::class, Info::factory()->create());
    }
}
