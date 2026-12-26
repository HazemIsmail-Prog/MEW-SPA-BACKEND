<?php

namespace Tests\Feature\Api\V1;

use App\Models\Correspondence;
use App\Models\Meeting;
use App\Models\Party;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_can_fetch_option_lists(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        Project::factory()->create(['name' => 'Zeta Project']);
        Project::factory()->create(['name' => 'Alpha Project']);
        Party::factory()->create(['name' => 'Party A']);
        Tag::factory()->create(['name' => 'Urgent']);
        Meeting::factory()->create(['location' => 'Room 2']);
        Meeting::factory()->create(['location' => 'Room 1']);
        Meeting::factory()->create(['location' => 'Room 1']);

        $this->getJson('/api/v1/options/projects')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha Project')
            ->assertJsonPath('data.1.name', 'Zeta Project');

        $this->getJson('/api/v1/options/parties')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Party A');

        $this->getJson('/api/v1/options/tags')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Urgent');

        $this->getJson('/api/v1/options/users')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'username']]]);

        $this->getJson('/api/v1/meetings/locations')
            ->assertOk()
            ->assertJsonPath('data.0', 'Room 1')
            ->assertJsonCount(2, 'data');
    }

    public function test_party_options_can_be_searched(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        Party::factory()->create(['name' => 'إدارة التصميم']);
        Party::factory()->create(['name' => 'إدارة المشاريع']);
        Party::factory()->create(['name' => 'شركة التصميم الحديثة']);

        // 3 explicit parties + 1 created by the acting user's factory.
        $this->getJson('/api/v1/options/parties')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->getJson('/api/v1/options/parties?search='.urlencode('تصميم'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'إدارة التصميم');
    }

    public function test_options_are_sorted_by_most_used_first(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $mostUsedProject = Project::factory()->create(['name' => 'Zzz Most Used Project']);
        $leastUsedProject = Project::factory()->create(['name' => 'Aaa Least Used Project']);
        $mostUsedParty = Party::factory()->create(['name' => 'Zzz Most Used Party']);
        $leastUsedParty = Party::factory()->create(['name' => 'Aaa Least Used Party']);
        $mostUsedTag = Tag::factory()->create(['name' => 'Zzz Most Used Tag']);
        $leastUsedTag = Tag::factory()->create(['name' => 'Aaa Least Used Tag']);
        $mostUsedUser = User::factory()->create(['name' => 'Zzz Most Used User']);
        $leastUsedUser = User::factory()->create(['name' => 'Aaa Least Used User']);

        $makeDocument = function (Project $project, Party $party, Tag $tag, User $follower) {
            $document = Correspondence::factory()->create([
                'from_id' => $party->id,
            ]);
            $document->projects()->attach($project->id);
            $document->tags()->attach($tag->id);
            $document->users()->attach($follower->id);

            return $document;
        };

        $makeDocument($mostUsedProject, $mostUsedParty, $mostUsedTag, $mostUsedUser);
        $makeDocument($mostUsedProject, $mostUsedParty, $mostUsedTag, $mostUsedUser);
        $makeDocument($leastUsedProject, $leastUsedParty, $leastUsedTag, $leastUsedUser);

        $projectIds = collect($this->getJson('/api/v1/options/projects')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertLessThan(array_search($leastUsedProject->id, $projectIds), array_search($mostUsedProject->id, $projectIds));

        $partyIds = collect($this->getJson('/api/v1/options/parties')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertLessThan(array_search($leastUsedParty->id, $partyIds), array_search($mostUsedParty->id, $partyIds));

        $tagIds = collect($this->getJson('/api/v1/options/tags')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertLessThan(array_search($leastUsedTag->id, $tagIds), array_search($mostUsedTag->id, $tagIds));

        $userIds = collect($this->getJson('/api/v1/options/users')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertLessThan(array_search($leastUsedUser->id, $userIds), array_search($mostUsedUser->id, $userIds));
    }

    public function test_guest_cannot_fetch_options(): void
    {
        $this->getJson('/api/v1/options/projects')->assertUnauthorized();
    }

    public function test_user_can_update_own_profile(): void
    {
        $user = User::factory()->create(['name' => 'Old Name', 'email' => 'old@example.com']);

        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ])->assertOk()
            ->assertJsonPath('data.name', 'New Name')
            ->assertJsonPath('data.email', 'new@example.com');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'New Name', 'email' => 'new@example.com']);
    }

    public function test_profile_email_must_be_unique(): void
    {
        $user = User::factory()->create();
        User::factory()->create(['email' => 'taken@example.com']);

        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => $user->name,
            'email' => 'taken@example.com',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);
    }
}
