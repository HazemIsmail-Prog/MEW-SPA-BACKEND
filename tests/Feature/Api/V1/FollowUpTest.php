<?php

namespace Tests\Feature\Api\V1;

use App\Models\Correspondence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FollowUpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $user;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Admin User']);
        $this->user = User::factory()->regularUser()->create(['name' => 'Regular User']);
        $this->otherUser = User::factory()->regularUser()->create(['name' => 'Other User']);
    }

    private function createFollowUpCorrespondence(
        User $follower,
        bool $stepCompleted = false,
        string $title = 'Pending Correspondence',
        string $stepAction = 'Follow up the reply',
    ): Correspondence {
        $correspondence = Correspondence::factory()->create([
            'subject' => $title,
            'alert_after' => 0,
            'created_by' => $follower->id,
        ]);
        $correspondence->users()->attach($follower->id);
        $correspondence->steps()->create([
            'action' => $stepAction,
            'is_completed' => $stepCompleted,
            'user_id' => $follower->id,
            'order' => 1,
        ]);

        return $correspondence;
    }

    /**
     * @return array<int, int>
     */
    private function followUpIds(string $query = ''): array
    {
        return array_map(
            'intval',
            collect($this->getJson('/api/v1/follow-ups'.$query)->assertOk()->json('data'))->pluck('id')->all()
        );
    }

    public function test_guests_are_unauthorized(): void
    {
        $this->getJson('/api/v1/follow-ups')->assertUnauthorized();
        $this->getJson('/api/v1/follow-ups/users')->assertUnauthorized();
    }

    public function test_regular_users_only_see_themselves_in_the_user_list(): void
    {
        $this->createFollowUpCorrespondence($this->user);
        $this->createFollowUpCorrespondence($this->otherUser);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/v1/follow-ups/users')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->user->id)
            ->assertJsonPath('data.0.pending_follow_ups_count', 1)
            ->assertJsonPath('meta.can_view_all', false)
            ->assertJsonPath('meta.current_user_id', $this->user->id);
    }

    public function test_admins_see_every_user_with_their_pending_follow_up_counts(): void
    {
        $this->createFollowUpCorrespondence($this->user);
        $this->createFollowUpCorrespondence($this->otherUser);
        $this->createFollowUpCorrespondence($this->otherUser);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/follow-ups/users')->assertOk();
        $users = collect($response->json('data'));

        $response->assertJsonPath('meta.can_view_all', true)
            ->assertJsonPath('meta.current_user_id', $this->admin->id);
        $this->assertCount(3, $users);
        $this->assertSame(1, $users->firstWhere('id', $this->user->id)['pending_follow_ups_count']);
        $this->assertSame(2, $users->firstWhere('id', $this->otherUser->id)['pending_follow_ups_count']);
        $this->assertSame(0, $users->firstWhere('id', $this->admin->id)['pending_follow_ups_count']);
    }

    public function test_managers_can_view_all_follow_ups(): void
    {
        Sanctum::actingAs(User::factory()->manager()->create());

        $this->getJson('/api/v1/follow-ups/users')
            ->assertOk()
            ->assertJsonPath('meta.can_view_all', true);
    }

    public function test_index_returns_only_pending_follower_correspondences_for_the_requested_user(): void
    {
        $pending = $this->createFollowUpCorrespondence($this->user);
        $this->createFollowUpCorrespondence($this->user, stepCompleted: true);
        $this->createFollowUpCorrespondence($this->otherUser);
        $withoutSteps = $this->createFollowUpCorrespondence($this->user, title: 'No Steps Correspondence');
        $withoutSteps->steps()->delete();

        Sanctum::actingAs($this->admin);

        $this->assertSame([$pending->id], $this->followUpIds('?user_id='.$this->user->id));
    }

    public function test_regular_users_cannot_fetch_another_users_follow_ups(): void
    {
        $own = $this->createFollowUpCorrespondence($this->user);
        $this->createFollowUpCorrespondence($this->otherUser);

        Sanctum::actingAs($this->user);

        $this->assertSame([$own->id], $this->followUpIds('?user_id='.$this->otherUser->id));
    }

    public function test_admins_default_to_their_own_follow_ups_when_no_user_is_requested(): void
    {
        $own = $this->createFollowUpCorrespondence($this->admin);
        $this->createFollowUpCorrespondence($this->user);

        Sanctum::actingAs($this->admin);

        $this->assertSame([$own->id], $this->followUpIds());
    }

    public function test_search_matches_title(): void
    {
        $byTitle = $this->createFollowUpCorrespondence($this->user, title: 'Urgent Approval Request');
        $this->createFollowUpCorrespondence($this->user, title: 'Routine Notice');

        Sanctum::actingAs($this->user);

        $this->assertSame([$byTitle->id], $this->followUpIds('?search=Urgent'));
    }

    public function test_search_matches_pending_step_action_but_not_completed_step_action(): void
    {
        $correspondence = $this->createFollowUpCorrespondence($this->user, stepAction: 'Send the signed copy');
        $correspondence->steps()->create([
            'action' => 'Archive the old version',
            'is_completed' => true,
            'user_id' => $this->user->id,
            'order' => 2,
        ]);

        Sanctum::actingAs($this->user);

        $this->assertSame([$correspondence->id], $this->followUpIds('?search='.urlencode('signed copy')));
        $this->assertSame([], $this->followUpIds('?search='.urlencode('Archive the old')));
    }
}
