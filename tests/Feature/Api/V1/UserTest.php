<?php

namespace Tests\Feature\Api\V1;

use App\Models\Party;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_list_update_toggle_and_delete_users(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $project = Project::factory()->create();
        $party = Party::factory()->create();

        $id = $this->postJson('/api/v1/users', [
            'name' => 'New Person',
            'username' => 'newperson',
            'email' => 'newperson@example.com',
            'password' => 'password123',
            'project_ids' => [$project->id],
            'party_ids' => [$party->id],
        ])->assertCreated()
            ->assertJsonPath('data.username', 'newperson')
            ->assertJsonPath('data.project_ids.0', $project->id)
            ->json('data.id');

        $user = User::find($id);
        $this->assertNotNull($user);
        $this->assertTrue($user->projects->contains($project));

        $this->getJson('/api/v1/users?search=New')->assertOk()->assertJsonCount(1, 'data');

        $this->putJson('/api/v1/users/'.$id, [
            'name' => 'Renamed Person',
            'username' => 'newperson',
            'email' => 'newperson@example.com',
            'project_ids' => [$project->id],
            'party_ids' => [$party->id],
        ])->assertOk()->assertJsonPath('data.permissions', []);

        $this->putJson('/api/v1/users/'.$id.'/toggle-active', [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/users/'.$id)->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $id]);
    }

    public function test_admin_cannot_manage_users(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/v1/users')->assertForbidden();

        $project = Project::factory()->create();
        $party = Party::factory()->create();

        $this->postJson('/api/v1/users', [
            'name' => 'Nope',
            'username' => 'nope',
            'email' => 'nope@example.com',
            'password' => 'password123',
            'project_ids' => [$project->id],
            'party_ids' => [$party->id],
        ])->assertForbidden();
    }

    public function test_user_store_validates_unique_username(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        User::factory()->create(['username' => 'taken']);

        $project = Project::factory()->create();
        $party = Party::factory()->create();

        $this->postJson('/api/v1/users', [
            'name' => 'Copy',
            'username' => 'taken',
            'email' => 'copy@example.com',
            'password' => 'password123',
            'project_ids' => [$project->id],
            'party_ids' => [$party->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);
    }
}
