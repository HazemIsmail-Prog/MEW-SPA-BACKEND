<?php

namespace Tests\Feature\Api\V1;

use App\Models\Party;
use App\Models\Permission;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    private Party $party;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        $this->user = User::factory()->regularUser()->create();
        $this->project = Project::factory()->create();
        $this->party = Party::factory()->create();
        $this->user->projects()->attach($this->project);
    }

    /**
     * @return array<string, mixed>
     */
    private function correspondencePayload(): array
    {
        return [
            'project_ids' => [$this->project->id],
            'from_id' => $this->party->id,
            'to_id' => $this->party->id,
            'type' => 'incoming',
            'subject' => 'Permission-gated correspondence',
        ];
    }

    public function test_user_without_create_permission_cannot_create_correspondence(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/correspondences', $this->correspondencePayload())
            ->assertForbidden();
    }

    public function test_user_with_create_permission_can_create_correspondence(): void
    {
        $permission = Permission::query()->where('name', 'correspondences.create')->firstOrFail();
        $this->user->permissions()->attach($permission->id);

        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/correspondences', $this->correspondencePayload())
            ->assertCreated();
    }

    public function test_super_admin_can_assign_permissions_via_user_update(): void
    {
        $permission = Permission::query()->where('name', 'correspondences.create')->firstOrFail();

        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->putJson('/api/v1/users/'.$this->user->id, [
            'name' => $this->user->name,
            'username' => $this->user->username,
            'email' => $this->user->email,
            'project_ids' => [$this->project->id],
            'party_ids' => [$this->user->party_id],
            'permissions' => [$permission->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.permission_ids.0', $permission->id)
            ->assertJsonPath('data.permissions.0', 'correspondences.create');

        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/correspondences', $this->correspondencePayload())
            ->assertCreated();
    }

    public function test_permissions_can_be_synced_via_the_dedicated_endpoint(): void
    {
        $permission = Permission::query()->where('name', 'correspondences.create')->firstOrFail();

        Sanctum::actingAs($this->user);

        $this->putJson('/api/v1/users/'.$this->user->id.'/permissions', ['permissions' => [$permission->id]])
            ->assertForbidden();

        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->putJson('/api/v1/users/'.$this->user->id.'/permissions', ['permissions' => [$permission->id]])
            ->assertOk()
            ->assertJsonPath('data.permission_ids.0', $permission->id);

        $this->assertTrue($this->user->fresh()->hasPermission('correspondences.create'));
    }

    public function test_projects_can_be_synced_via_the_dedicated_endpoint(): void
    {
        $otherProject = Project::factory()->create();

        Sanctum::actingAs($this->user);

        $this->putJson('/api/v1/users/'.$this->user->id.'/projects', ['project_ids' => [$otherProject->id]])
            ->assertForbidden();

        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->putJson('/api/v1/users/'.$this->user->id.'/projects', ['project_ids' => [$otherProject->id]])
            ->assertOk()
            ->assertJsonPath('data.project_ids.0', $otherProject->id);
    }
}
