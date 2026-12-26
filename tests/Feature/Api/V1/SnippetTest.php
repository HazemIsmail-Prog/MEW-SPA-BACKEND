<?php

namespace Tests\Feature\Api\V1;

use App\Models\Snippet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SnippetTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_crud_own_snippets(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/v1/snippets', [
            'content' => 'السلام عليكم ورحمة الله وبركاته',
        ])->assertCreated()
            ->assertJsonPath('data.content', 'السلام عليكم ورحمة الله وبركاته')
            ->assertJsonPath('data.user_id', $user->id)
            ->json('data.id');

        $this->putJson('/api/v1/snippets/'.$id, [
            'content' => 'صباح الخير',
        ])->assertOk()->assertJsonPath('data.content', 'صباح الخير');

        $this->deleteJson('/api/v1/snippets/'.$id)->assertOk();
        $this->assertDatabaseMissing('snippets', ['id' => $id]);
    }

    public function test_user_only_sees_own_snippets_and_can_search_content(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        Snippet::factory()->create(['user_id' => $user->id, 'content' => 'unique-needle-phrase']);
        Snippet::factory()->create(['user_id' => $other->id, 'content' => 'other text']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/snippets')->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/snippets?search=unique-needle')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.content', 'unique-needle-phrase');
    }

    public function test_user_cannot_update_or_delete_another_users_snippet(): void
    {
        $owner = User::factory()->create();
        $snippet = Snippet::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->putJson('/api/v1/snippets/'.$snippet->id, [
            'content' => 'hijacked',
        ])->assertForbidden();

        $this->deleteJson('/api/v1/snippets/'.$snippet->id)->assertForbidden();

        $this->assertDatabaseHas('snippets', ['id' => $snippet->id, 'user_id' => $owner->id]);
    }

    public function test_guest_cannot_access_snippets(): void
    {
        $this->getJson('/api/v1/snippets')->assertUnauthorized();
        $this->postJson('/api/v1/snippets', ['content' => 'y'])->assertUnauthorized();
    }

    public function test_user_can_store_multiline_snippet_longer_than_255_characters(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $content = implode("\n", array_fill(0, 40, 'سطر متكرر'));

        $this->postJson('/api/v1/snippets', ['content' => $content])
            ->assertCreated()
            ->assertJsonPath('data.content', $content);
    }

    public function test_global_snippet_is_visible_to_other_users(): void
    {
        $owner = User::factory()->admin()->create();
        Snippet::factory()->create(['user_id' => $owner->id, 'content' => 'global-phrase', 'is_global' => true]);
        Snippet::factory()->create(['user_id' => $owner->id, 'content' => 'private-phrase', 'is_global' => false]);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/snippets?search=global-phrase')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_global', true);

        $this->getJson('/api/v1/snippets?search=private-phrase')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_regular_user_cannot_flag_snippet_as_global(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->postJson('/api/v1/snippets', ['content' => 'try global', 'is_global' => true])
            ->assertForbidden();
    }

    public function test_authorized_admin_can_globalize_and_manage_global_snippets(): void
    {
        $owner = User::factory()->regularUser()->create();
        $snippet = Snippet::factory()->create(['user_id' => $owner->id, 'content' => 'owned phrase', 'is_global' => true]);

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/snippets', ['content' => 'admin global', 'is_global' => true])
            ->assertCreated()
            ->assertJsonPath('data.is_global', true);

        $this->putJson('/api/v1/snippets/'.$snippet->id, ['content' => 'edited by admin', 'is_global' => false])
            ->assertOk()
            ->assertJsonPath('data.content', 'edited by admin');
    }

    public function test_snippet_validation(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/snippets', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['content']);
    }
}
