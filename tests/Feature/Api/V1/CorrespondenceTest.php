<?php

namespace Tests\Feature\Api\V1;

use App\Models\Correspondence;
use App\Models\Party;
use App\Models\Project;
use App\Models\Step;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Project $project;

    private Party $otherParty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->project = Project::factory()->create();
        $this->otherParty = Party::factory()->create();
        $this->admin->projects()->attach($this->project);

        Sanctum::actingAs($this->admin);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'project_ids' => [$this->project->id],
            'from_id' => $this->otherParty->id,
            'to_id' => $this->otherParty->id,
            'type' => 'incoming',
            'subject' => 'Quarterly report',
            'ref' => 'REF-1',
            ...$overrides,
        ];
    }

    public function test_admin_can_store_correspondence_and_incoming_recipient_is_forced_to_own_party(): void
    {
        $tag = Tag::factory()->create();
        $follower = User::factory()->create();

        $id = $this->postJson('/api/v1/correspondences', $this->payload([
            'follow_ids' => [$follower->id],
            'tag_ids' => [$tag->id],
        ]))->assertCreated()
            ->assertJsonPath('data.project_ids.0', $this->project->id)
            ->assertJsonPath('data.to_id', $this->admin->party_id)
            ->assertJsonPath('data.follow_ids.0', $follower->id)
            ->assertJsonPath('data.tag_ids.0', $tag->id)
            ->json('data.id');

        $this->assertDatabaseHas('correspondences', [
            'id' => $id,
            'to_id' => $this->admin->party_id,
        ]);
    }

    public function test_correspondence_index_searches_and_scopes_to_user_projects(): void
    {
        $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Alpha needle']))->assertCreated();
        $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Beta other']))->assertCreated();

        $this->getJson('/api/v1/correspondences?search=needle')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Alpha needle');

        $outsider = User::factory()->regularUser()->create();
        Sanctum::actingAs($outsider);

        $this->getJson('/api/v1/correspondences')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_correspondence_index_filters_by_status(): void
    {
        $id = $this->postJson('/api/v1/correspondences', $this->payload())->assertCreated()->json('data.id');
        $correspondence = Correspondence::find($id);

        Step::factory()->create([
            'correspondence_id' => $correspondence->id,
            'user_id' => $this->admin->id,
            'order' => 1,
            'is_completed' => false,
        ]);

        $this->getJson('/api/v1/correspondences?statuses[]=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);

        $this->getJson('/api/v1/correspondences?statuses[]=completed')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_can_update_and_delete_correspondence(): void
    {
        $id = $this->postJson('/api/v1/correspondences', $this->payload())->assertCreated()->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$id, $this->payload([
            'subject' => 'Updated title',
            'type' => 'outgoing',
        ]))->assertOk()->assertJsonPath('data.title', 'Updated title');

        $this->deleteJson('/api/v1/correspondences/'.$id)->assertOk();
        $this->assertDatabaseMissing('correspondences', ['id' => $id]);
    }

    public function test_admin_can_update_created_at_to_reorder_sorting(): void
    {
        $id = $this->postJson('/api/v1/correspondences', $this->payload())->assertCreated()->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$id, $this->payload([
            'created_at' => '2020-01-02T03:04',
        ]))->assertOk();

        $this->assertDatabaseHas('correspondences', [
            'id' => $id,
            'created_at' => '2020-01-02 03:04:00',
        ]);
    }

    public function test_derived_type_is_relative_to_the_viewers_active_party(): void
    {
        $creator = User::factory()->regularUser()->create();
        $otherParty = Party::factory()->create();
        $creator->parties()->attach($otherParty->id, ['is_current' => false]);

        $document = Correspondence::factory()->create([
            'created_by' => $creator->id,
            'from_id' => $creator->party_id,
            'to_id' => $otherParty->id,
        ]);

        Sanctum::actingAs($creator);

        $this->getJson('/api/v1/correspondences/'.$document->id)
            ->assertOk()
            ->assertJsonPath('data.type', 'outgoing');

        $creator->parties()->newPivotQuery()
            ->where('user_id', $creator->id)
            ->update(['is_current' => false]);
        $creator->parties()->syncWithoutDetaching([$otherParty->id => ['is_current' => true]]);
        $creator->unsetRelation('parties');

        $this->getJson('/api/v1/correspondences/'.$document->id)
            ->assertOk()
            ->assertJsonPath('data.type', 'incoming');
    }

    public function test_super_admin_sees_correspondences_from_unattached_projects(): void
    {
        $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Visible to super admin']))->assertCreated();

        $superAdmin = User::factory()->superAdmin()->create();
        $superAdmin->parties()->attach($this->admin->party_id, ['is_current' => true]);
        $superAdmin->parties()->newPivotQuery()
            ->where('user_id', $superAdmin->id)
            ->where('party_id', '!=', $this->admin->party_id)
            ->update(['is_current' => false]);

        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/v1/correspondences')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Visible to super admin');
    }

    public function test_admin_can_create_correspondence_with_parent_and_children(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Incoming original']))
            ->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Outgoing reply',
            'type' => 'outgoing',
            'parent_ids' => [$parentId],
        ]))->assertCreated()
            ->assertJsonPath('data.parent_ids.0', $parentId)
            ->assertJsonPath('data.parents.0.id', $parentId)
            ->assertJsonPath('data.ancestor_ids.0', $parentId)
            ->json('data.id');

        $this->assertDatabaseHas('correspondences', ['id' => $childId]);
        $this->assertDatabaseHas('correspondence_relations', [
            'parent_id' => $parentId,
            'child_id' => $childId,
        ]);

        $this->getJson('/api/v1/correspondences/'.$parentId)
            ->assertOk()
            ->assertJsonCount(0, 'data.ancestor_ids')
            ->assertJsonPath('data.children_count', 1)
            ->assertJsonPath('data.children.0.id', $childId);
    }

    public function test_update_can_change_or_clear_parent(): void
    {
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Parent A']))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Parent B']))->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'parent_ids' => [$parentAId],
        ]))->assertCreated()->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => [$parentBId],
        ]))->assertOk()
            ->assertJsonPath('data.parent_ids.0', $parentBId)
            ->assertJsonPath('data.parents.0.id', $parentBId);

        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => null,
        ]))->assertOk()
            ->assertJsonPath('data.parent_ids', [])
            ->assertJsonCount(0, 'data.parents');
    }

    public function test_parent_validation_rejects_self_missing_and_descendants(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Validation root']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Validation child',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Validation grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$rootId, $this->payload([
            'parent_ids' => [$rootId],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.0']);

        $this->postJson('/api/v1/correspondences', $this->payload([
            'parent_ids' => [999999],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.0']);

        $this->putJson('/api/v1/correspondences/'.$rootId, $this->payload([
            'parent_ids' => [$grandchildId],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.0']);
    }

    public function test_deleting_parent_makes_children_roots(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Parent to delete']))->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Child to orphan',
            'parent_ids' => [$parentId],
        ]))->assertCreated()->json('data.id');

        $this->deleteJson('/api/v1/correspondences/'.$parentId)->assertOk();

        $this->assertDatabaseHas('correspondences', ['id' => $childId]);
        $this->assertDatabaseMissing('correspondence_relations', ['child_id' => $childId]);

        $ids = collect($this->getJson('/api/v1/correspondences?roots_only=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($childId, $ids);
    }

    public function test_roots_only_filter_returns_only_root_correspondences(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Filter root']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Filter child',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Filter grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $unrelatedRootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Filter unrelated root']))->assertCreated()->json('data.id');

        $ids = collect($this->getJson('/api/v1/correspondences?roots_only=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($rootId, $ids);
        $this->assertContains($unrelatedRootId, $ids);
        $this->assertNotContains($childId, $ids);
        $this->assertNotContains($grandchildId, $ids);

        $allIds = collect($this->getJson('/api/v1/correspondences')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($childId, $allIds);
        $this->assertContains($grandchildId, $allIds);
    }

    public function test_parent_id_filter_returns_only_direct_children(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Thread parent']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Thread child',
            'parent_ids' => [$parentId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Thread grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Thread unrelated']))->assertCreated()->json('data.id');

        $ids = collect($this->getJson('/api/v1/correspondences?parent_id='.$parentId)
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame([$childId], $ids);

        $grandchildIds = collect($this->getJson('/api/v1/correspondences?parent_id='.$childId)
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame([$grandchildId], $grandchildIds);
        $this->assertNotContains($unrelatedId, $ids);
    }

    public function test_has_children_filter_returns_only_roots_with_children(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Root with child']))->assertCreated()->json('data.id');
        $childlessId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Root without child']))->assertCreated()->json('data.id');

        $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Only child',
            'parent_ids' => [$parentId],
        ]))->assertCreated();

        $ids = collect($this->getJson('/api/v1/correspondences?roots_only=1&has_children=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame([$parentId], $ids);
        $this->assertNotContains($childlessId, $ids);
    }

    public function test_pending_status_filter_includes_ancestors_of_pending_child_steps(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Status parent']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Status child',
            'parent_ids' => [$parentId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Status grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $lonelyId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Status lonely']))->assertCreated()->json('data.id');

        Correspondence::query()->findOrFail($grandchildId)->steps()->create([
            'action' => 'Grandchild pending step',
            'is_completed' => false,
            'order' => 1,
        ]);

        $pendingIds = collect($this->getJson('/api/v1/correspondences?statuses[]=pending')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($grandchildId, $pendingIds);
        $this->assertContains($childId, $pendingIds);
        $this->assertContains($parentId, $pendingIds);
        $this->assertNotContains($lonelyId, $pendingIds);

        $completedIds = collect($this->getJson('/api/v1/correspondences?statuses[]=completed')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($lonelyId, $completedIds);
        $this->assertNotContains($parentId, $completedIds);
        $this->assertNotContains($childId, $completedIds);
        $this->assertNotContains($grandchildId, $completedIds);
    }

    public function test_attach_and_detach_parent_endpoints(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Assign root']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Assign child',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Assign grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Assign unrelated']))->assertCreated()->json('data.id');

        $this->postJson('/api/v1/correspondences/'.$rootId.'/parents', ['parent_id' => $grandchildId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);

        $this->postJson('/api/v1/correspondences/'.$rootId.'/parents', ['parent_id' => $rootId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);

        // Attaching is additive and idempotent: the child keeps its
        // existing parent and gains the new one.
        $this->postJson('/api/v1/correspondences/'.$childId.'/parents', ['parent_id' => $unrelatedId])
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$rootId, $unrelatedId]);

        $this->postJson('/api/v1/correspondences/'.$childId.'/parents', ['parent_id' => $unrelatedId])
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$rootId, $unrelatedId]);

        $this->deleteJson('/api/v1/correspondences/'.$childId.'/parents/'.$rootId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$unrelatedId]);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->postJson('/api/v1/correspondences/'.$childId.'/parents', ['parent_id' => $rootId])
            ->assertForbidden();
    }

    public function test_correspondence_options_assignable_mode_excludes_ancestors_and_subtree(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Assignable root']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Assignable child',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Assignable grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Assignable unrelated']))->assertCreated()->json('data.id');

        $idsForChild = collect($this->getJson('/api/v1/options/correspondences?assignable_to='.$childId)
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertNotContains($rootId, $idsForChild);
        $this->assertNotContains($childId, $idsForChild);
        $this->assertNotContains($grandchildId, $idsForChild);
        $this->assertContains($unrelatedId, $idsForChild);
    }

    public function test_correspondence_options_search_includes_content_notes_and_step_actions(): void
    {
        $byContentId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Plain title one',
            'content' => 'uniquecontentword inside',
        ]))->assertCreated()->json('data.id');

        $byNotesId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Plain title two',
            'notes' => 'uniquenotesword inside',
        ]))->assertCreated()->json('data.id');

        $byStepId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Plain title three',
        ]))->assertCreated()->json('data.id');

        Correspondence::query()->findOrFail($byStepId)->steps()->create([
            'action' => 'uniquestepsword happened',
            'is_completed' => false,
            'order' => 1,
        ]);

        foreach (['uniquecontentword' => $byContentId, 'uniquenotesword' => $byNotesId, 'uniquestepsword' => $byStepId] as $keyword => $expectedId) {
            $ids = collect($this->getJson('/api/v1/options/correspondences?search='.$keyword)
                ->assertOk()
                ->json('data'))
                ->pluck('id')
                ->all();

            $this->assertContains($expectedId, $ids, "Search '{$keyword}' should find correspondence {$expectedId}");
        }
    }

    public function test_correspondence_options_exclude_the_whole_subtree(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Options root']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Options child',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Options unrelated']))->assertCreated()->json('data.id');

        $ids = collect($this->getJson('/api/v1/options/correspondences?exclude_correspondence_id='.$rootId)
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertNotContains($rootId, $ids);
        $this->assertNotContains($childId, $ids);
        $this->assertContains($unrelatedId, $ids);
    }

    public function test_correspondence_resource_includes_sender_and_receiver_names(): void
    {
        $sender = Party::factory()->create(['name' => 'Sender Dept']);
        $receiver = Party::factory()->create(['name' => 'Receiver Dept']);

        // Incoming preserves the sender (receiver is forced to the creator's party).
        $this->postJson('/api/v1/correspondences', $this->payload([
            'from_id' => $sender->id,
            'to_id' => $receiver->id,
        ]))->assertCreated()
            ->assertJsonPath('data.sender.id', $sender->id)
            ->assertJsonPath('data.sender.name', 'Sender Dept');

        // Outgoing preserves the receiver.
        $this->postJson('/api/v1/correspondences', $this->payload([
            'type' => 'outgoing',
            'from_id' => $sender->id,
            'to_id' => $receiver->id,
        ]))->assertCreated()
            ->assertJsonPath('data.receiver.id', $receiver->id)
            ->assertJsonPath('data.receiver.name', 'Receiver Dept');
    }

    public function test_children_items_include_sender_and_receiver(): void
    {
        $sender = Party::factory()->create(['name' => 'Sender Dept']);
        $receiver = Party::factory()->create(['name' => 'Receiver Dept']);
        $follower = User::factory()->create();

        $sourceId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Party source',
            'from_id' => $sender->id,
        ]))->assertCreated()->json('data.id');

        $targetId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Party target',
            'type' => 'outgoing',
            'parent_ids' => [$sourceId],
            'from_id' => $sender->id,
            'to_id' => $receiver->id,
            'party_ref_no' => 'PR-9',
            'party_ref_date' => '2026-12-01',
            'follow_ids' => [$follower->id],
        ]))->assertCreated()
            ->assertJsonPath('data.parents.0.id', $sourceId)
            ->json('data.id');

        $this->getJson('/api/v1/correspondences/'.$sourceId)
            ->assertOk()
            ->assertJsonPath('data.sender.name', 'Sender Dept')
            ->assertJsonPath('data.children.0.receiver.name', 'Receiver Dept')
            ->assertJsonPath('data.children.0.projects.0.id', $this->project->id)
            ->assertJsonPath('data.children.0.party_ref_no', 'PR-9')
            ->assertJsonPath('data.children.0.party_ref_date', '2026-12-01')
            ->assertJsonPath('data.children.0.followers.0.id', $follower->id)
            ->assertJsonCount(0, 'data.children.0.uncompleted_steps');

        $this->getJson('/api/v1/correspondences/'.$targetId)
            ->assertOk()
            ->assertJsonPath('data.receiver.name', 'Receiver Dept')
            ->assertJsonPath('data.parents.0.id', $sourceId)
            ->assertJsonPath('data.parents.0.sender.name', 'Sender Dept')
            ->assertJsonPath('data.parents.0.projects.0.id', $this->project->id)
            ->assertJsonPath('data.parents.0.alertable', false)
            ->assertJsonPath('data.ancestor_ids.0', $sourceId);
    }

    public function test_correspondence_includes_step_counts_and_subtree_progress(): void
    {
        $sourceId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Counts source',
        ]))->assertCreated()->json('data.id');

        $targetId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Counts target',
            'parent_ids' => [$sourceId],
        ]))->assertCreated()->json('data.id');

        $source = Correspondence::query()->findOrFail($sourceId);
        $target = Correspondence::query()->findOrFail($targetId);

        $source->steps()->create(['action' => 'Source done', 'is_completed' => true, 'order' => 1]);
        $source->steps()->create(['action' => 'Source pending', 'is_completed' => false, 'order' => 2]);
        $target->steps()->create(['action' => 'Target done', 'is_completed' => true, 'order' => 1]);

        $this->getJson('/api/v1/correspondences/'.$sourceId)
            ->assertOk()
            ->assertJsonPath('data.completed_steps_count', 1)
            ->assertJsonPath('data.pending_steps_count', 1)
            ->assertJsonPath('data.steps_total_count', 2)
            ->assertJsonPath('data.children.0.completed_steps_count', 1)
            ->assertJsonPath('data.children.0.pending_steps_count', 0)
            ->assertJsonPath('data.steps_progress.completed', 2)
            ->assertJsonPath('data.steps_progress.pending', 1)
            ->assertJsonPath('data.steps_progress.total', 3);
    }

    public function test_child_payload_includes_alertable_follow_up_flag(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Alert parent',
        ]))->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Alert child',
            'parent_ids' => [$parentId],
            'alert_after' => 3,
        ]))->assertCreated()->json('data.id');

        Correspondence::query()->findOrFail($childId)->steps()->create([
            'action' => 'Child follow-up pending',
            'is_completed' => false,
            'order' => 1,
        ]);

        Correspondence::query()->whereKey($childId)->update([
            'created_at' => now()->subDays(5),
        ]);

        $this->getJson('/api/v1/correspondences/'.$parentId)
            ->assertOk()
            ->assertJsonPath('data.children.0.alertable', true);
    }

    public function test_recipient_required_by_correspondence_type(): void
    {
        $this->postJson('/api/v1/correspondences', $this->payload([
            'type' => 'outgoing',
            'to_id' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['to_id']);

        $this->postJson('/api/v1/correspondences', $this->payload([
            'type' => 'incoming',
            'from_id' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['from_id']);
    }

    public function test_regular_user_cannot_store_correspondence(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->postJson('/api/v1/correspondences', $this->payload())->assertForbidden();
    }

    public function test_correspondence_show_for_authorized_role(): void
    {
        $id = $this->postJson('/api/v1/correspondences', $this->payload())->assertCreated()->json('data.id');

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/correspondences/'.$id)
            ->assertOk()
            ->assertJsonPath('data.id', $id);
    }

    public function test_multiple_parents_on_create_update_sync_and_clear(): void
    {
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Multi parent A']))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Multi parent B']))->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Multi-parent child',
            'parent_ids' => [$parentAId, $parentBId],
        ]))->assertCreated()
            ->assertJsonPath('data.parent_ids', [$parentAId, $parentBId])
            ->assertJsonCount(2, 'data.parents')
            ->json('data.id');

        $this->assertDatabaseHas('correspondence_relations', ['parent_id' => $parentAId, 'child_id' => $childId]);
        $this->assertDatabaseHas('correspondence_relations', ['parent_id' => $parentBId, 'child_id' => $childId]);

        $ancestorIds = $this->getJson('/api/v1/correspondences/'.$childId)
            ->assertOk()
            ->json('data.ancestor_ids');
        $this->assertEqualsCanonicalizing([$parentAId, $parentBId], $ancestorIds);

        // The child appears under each parent, carrying both parent ids.
        $this->getJson('/api/v1/correspondences/'.$parentAId)
            ->assertOk()
            ->assertJsonPath('data.children.0.parent_ids', [$parentAId, $parentBId]);

        // Absent key leaves parents untouched ("sometimes" semantics).
        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload(['subject' => 'Renamed child']))
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$parentAId, $parentBId]);

        // Sync replaces the set; [] detaches all.
        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => [$parentBId],
        ]))->assertOk()
            ->assertJsonPath('data.parent_ids', [$parentBId]);

        $this->assertDatabaseMissing('correspondence_relations', ['parent_id' => $parentAId, 'child_id' => $childId]);

        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => [],
        ]))->assertOk()
            ->assertJsonPath('data.parent_ids', [])
            ->assertJsonCount(0, 'data.parents');
    }

    public function test_relations_can_be_synced_via_the_dedicated_endpoint_without_touching_the_document(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Relations parent']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Relations child']))->assertCreated()->json('data.id');

        $id = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Relations subject']))
            ->assertCreated()
            ->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$id.'/relations', [
            'parent_ids' => [$parentId],
            'child_ids' => [$childId],
        ])->assertOk()
            ->assertJsonPath('data.title', 'Relations subject')
            ->assertJsonPath('data.parent_ids', [$parentId])
            ->assertJsonPath('data.parents.0.id', $parentId)
            ->assertJsonPath('data.children.0.id', $childId);

        $this->assertDatabaseHas('correspondence_relations', ['parent_id' => $parentId, 'child_id' => $id]);
        $this->assertDatabaseHas('correspondence_relations', ['parent_id' => $id, 'child_id' => $childId]);

        // Absent keys leave the other relation sets untouched.
        $this->putJson('/api/v1/correspondences/'.$id.'/relations', [
            'child_ids' => [],
        ])->assertOk()
            ->assertJsonPath('data.parent_ids', [$parentId])
            ->assertJsonCount(0, 'data.children');

        // Users without the update permission cannot sync relations.
        Sanctum::actingAs(User::factory()->regularUser()->create());
        $this->putJson('/api/v1/correspondences/'.$id.'/relations', [
            'parent_ids' => [],
        ])->assertForbidden();
    }

    public function test_roots_only_excludes_multi_parent_correspondences(): void
    {
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Roots parent A']))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Roots parent B']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Roots multi-parent child',
            'parent_ids' => [$parentAId, $parentBId],
        ]))->assertCreated()->json('data.id');

        $rootIds = collect($this->getJson('/api/v1/correspondences?roots_only=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertNotContains($childId, $rootIds);

        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => [$parentAId],
        ]))->assertOk();

        $rootIds = collect($this->getJson('/api/v1/correspondences?roots_only=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertNotContains($childId, $rootIds);

        $this->putJson('/api/v1/correspondences/'.$childId, $this->payload([
            'parent_ids' => [],
            'to_id' => $this->admin->party_id,
        ]))->assertOk();

        $rootIds = collect($this->getJson('/api/v1/correspondences?roots_only=1')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($childId, $rootIds);
    }

    public function test_diamond_pending_status_marks_both_parents_and_grandparent_pending(): void
    {
        $grandparentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Diamond grandparent']))->assertCreated()->json('data.id');
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Diamond parent A',
            'parent_ids' => [$grandparentId],
        ]))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Diamond parent B',
            'parent_ids' => [$grandparentId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Diamond grandchild',
            'parent_ids' => [$parentAId, $parentBId],
        ]))->assertCreated()->json('data.id');

        Correspondence::query()->findOrFail($grandchildId)->steps()->create([
            'action' => 'Diamond pending step',
            'is_completed' => false,
            'order' => 1,
        ]);

        $pendingIds = collect($this->getJson('/api/v1/correspondences?statuses[]=pending')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($grandchildId, $pendingIds);
        $this->assertContains($parentAId, $pendingIds);
        $this->assertContains($parentBId, $pendingIds);
        $this->assertContains($grandparentId, $pendingIds);

        $this->getJson('/api/v1/correspondences/'.$grandparentId)
            ->assertOk()
            ->assertJsonPath('data.steps_progress.total', 1)
            ->assertJsonPath('data.steps_progress.pending', 1)
            ->assertJsonPath('data.steps_progress.completed', 0);
    }

    public function test_both_sides_cycle_rejection_and_combined_edge_swap(): void
    {
        $rootId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Cycle root']))->assertCreated()->json('data.id');
        $midId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Cycle mid',
            'parent_ids' => [$rootId],
        ]))->assertCreated()->json('data.id');
        $leafId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Cycle leaf',
            'parent_ids' => [$midId],
        ]))->assertCreated()->json('data.id');

        // Neither side alone closes the loop in the current graph
        // (root already has mid as child); together the proposed edges
        // leaf -> root -> mid -> leaf form a cycle.
        $this->putJson('/api/v1/correspondences/'.$rootId, $this->payload([
            'parent_ids' => [$leafId],
            'child_ids' => [$midId],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.0']);

        // A descendant-as-child edge closing the loop is rejected too.
        $this->putJson('/api/v1/correspondences/'.$leafId, $this->payload([
            'child_ids' => [$rootId],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['child_ids.0']);

        // Replacing both sides at once is judged on the proposed graph:
        // mid gets leaf as parent and drops leaf as child, which is fine.
        $this->putJson('/api/v1/correspondences/'.$midId, $this->payload([
            'parent_ids' => [$leafId],
            'child_ids' => [],
        ]))->assertOk()
            ->assertJsonPath('data.parent_ids', [$leafId]);

        $this->getJson('/api/v1/correspondences/'.$leafId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', []);
    }

    public function test_duplicate_and_invisible_parent_rejection(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Visible parent']))->assertCreated()->json('data.id');

        $otherProject = Project::factory()->create();
        $invisible = Correspondence::factory()->create();
        $invisible->projects()->sync($otherProject->id);

        $this->postJson('/api/v1/correspondences', $this->payload([
            'parent_ids' => [$parentId, $parentId],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.1']);

        $this->postJson('/api/v1/correspondences', $this->payload([
            'parent_ids' => [$invisible->id],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['parent_ids.0']);

    }

    public function test_deleting_one_parent_keeps_the_other_parents(): void
    {
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Delete parent A']))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Delete parent B']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Child surviving a parent deletion',
            'parent_ids' => [$parentAId, $parentBId],
        ]))->assertCreated()->json('data.id');

        $this->deleteJson('/api/v1/correspondences/'.$parentAId)->assertOk();

        $this->assertDatabaseHas('correspondences', ['id' => $childId]);
        $this->assertDatabaseMissing('correspondence_relations', ['parent_id' => $parentAId]);
        $this->assertDatabaseHas('correspondence_relations', ['parent_id' => $parentBId, 'child_id' => $childId]);

        $this->getJson('/api/v1/correspondences/'.$childId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$parentBId]);
    }

    public function test_child_ids_sync_attaches_and_detaches_single_edges(): void
    {
        $otherParentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Other parent']))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Attachable child',
            'parent_ids' => [$otherParentId],
        ]))->assertCreated()->json('data.id');
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'New parent']))->assertCreated()->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$parentId, $this->payload([
            'child_ids' => [$childId],
        ]))->assertOk()
            ->assertJsonPath('data.children.0.id', $childId);

        $this->getJson('/api/v1/correspondences/'.$childId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$otherParentId, $parentId]);

        $this->putJson('/api/v1/correspondences/'.$parentId, $this->payload([
            'child_ids' => [],
        ]))->assertOk();

        $this->getJson('/api/v1/correspondences/'.$childId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$otherParentId]);

        // Store accepts child_ids too.
        $newParentId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Store parent',
            'child_ids' => [$childId],
        ]))->assertCreated()->json('data.id');

        $this->getJson('/api/v1/correspondences/'.$childId)
            ->assertOk()
            ->assertJsonPath('data.parent_ids', [$otherParentId, $newParentId]);
    }

    public function test_options_assignable_excludes_all_ancestors_and_subtree(): void
    {
        $grandparentId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Options DAG grandparent']))->assertCreated()->json('data.id');
        $parentAId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Options DAG parent A',
            'parent_ids' => [$grandparentId],
        ]))->assertCreated()->json('data.id');
        $parentBId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Options DAG parent B',
            'parent_ids' => [$grandparentId],
        ]))->assertCreated()->json('data.id');
        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Options DAG child',
            'parent_ids' => [$parentAId, $parentBId],
        ]))->assertCreated()->json('data.id');
        $grandchildId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Options DAG grandchild',
            'parent_ids' => [$childId],
        ]))->assertCreated()->json('data.id');
        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload(['subject' => 'Options DAG unrelated']))->assertCreated()->json('data.id');

        $assignableIds = collect($this->getJson('/api/v1/options/correspondences?assignable_to='.$childId)
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertNotContains($grandparentId, $assignableIds);
        $this->assertNotContains($parentAId, $assignableIds);
        $this->assertNotContains($parentBId, $assignableIds);
        $this->assertNotContains($childId, $assignableIds);
        $this->assertNotContains($grandchildId, $assignableIds);
        $this->assertContains($unrelatedId, $assignableIds);

    }

    public function test_options_correspondences_include_rich_identity_fields(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Rich options parent',
            'ref_no' => 'REF-PARENT-1',
            'party_ref_no' => 'PARTY-REF-9',
            'party_ref_date' => '2026-12-01',
        ]))->assertCreated()->json('data.id');

        $childId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Rich options child',
            'parent_ids' => [$parentId],
        ]))->assertCreated()->json('data.id');

        $options = collect($this->getJson('/api/v1/options/correspondences?search=Rich%20options')->assertOk()->json('data'));

        $child = $options->firstWhere('id', $childId);
        $this->assertNotNull($child);
        $this->assertSame('incoming', $child['type']);
        $this->assertSame($this->otherParty->name, $child['party_name']);
        $this->assertContains($this->project->name, $child['project_names']);
        $this->assertStringContainsString('REF-PARENT-1', (string) $child['breadcrumb']);

        $parent = $options->firstWhere('id', $parentId);
        $this->assertNotNull($parent);
        $this->assertSame(1, $parent['children_count']);
        $this->assertSame('PARTY-REF-9', $parent['party_ref_no']);
        $this->assertSame('2026-12-01', $parent['party_ref_date']);
    }

    public function test_suggestions_rank_likely_parent_with_reasons_and_respect_visibility(): void
    {
        $parentId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Quarterly tender documents approval',
            'ref_no' => '202612100009',
            'ref_date' => '2026-12-09',
        ]))->assertCreated()->json('data.id');

        $otherProject = Project::factory()->create();
        $otherParty = Party::factory()->create();

        $unrelatedId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Completely different subject matter',
            'ref_no' => 'ZZZ-UNRELATED',
            'ref_date' => '2020-01-01',
            'project_ids' => [$otherProject->id],
            'from_id' => $otherParty->id,
        ]))->assertCreated()->json('data.id');

        $targetId = $this->postJson('/api/v1/correspondences', $this->payload([
            'subject' => 'Quarterly tender documents review',
            'ref_no' => '202612100010',
            'ref_date' => '2026-12-10',
        ]))->assertCreated()->json('data.id');

        $suggestions = $this->getJson('/api/v1/options/correspondences?suggest_for='.$targetId.'&suggest_mode=parent')
            ->assertOk()
            ->json('data');

        $ids = collect($suggestions)->pluck('id')->all();
        $this->assertContains($parentId, $ids);
        $this->assertNotContains($unrelatedId, $ids);
        $this->assertSame($parentId, $suggestions[0]['id']);
        $this->assertGreaterThanOrEqual(30, $suggestions[0]['score']);
        $this->assertContains('نفس العقد', $suggestions[0]['reasons']);
        $this->assertContains('رقم مرجع متقارب', $suggestions[0]['reasons']);

        $childSuggestions = collect($this->getJson('/api/v1/options/correspondences?suggest_for='.$parentId.'&suggest_mode=child')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertContains($targetId, $childSuggestions);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/options/correspondences?suggest_for='.$targetId.'&suggest_mode=parent')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
