<?php

namespace Tests\Feature\Api\V1;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_and_toggle_project(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Alpha Project',
            'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.name', 'Alpha Project');

        $project = Project::find($response->json('data.id'));

        $this->putJson('/api/v1/projects/'.$project->id, [
            'name' => 'Alpha Project Updated',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.name', 'Alpha Project Updated');

        $this->putJson('/api/v1/projects/'.$project->id.'/toggle-active', [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/projects/'.$project->id)->assertOk();

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    public function test_admin_can_search_projects(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        Project::factory()->create(['name' => 'Alpha']);
        Project::factory()->create(['name' => 'Beta']);

        $this->getJson('/api/v1/projects?search=Alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alpha');
    }

    public function test_regular_user_cannot_manage_projects(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/projects')->assertForbidden();

        $this->postJson('/api/v1/projects', ['name' => 'Nope'])->assertForbidden();
    }

    public function test_guest_cannot_list_projects(): void
    {
        $this->getJson('/api/v1/projects')->assertUnauthorized();
    }

    public function test_project_store_validates_name(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/projects', [])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }
}
