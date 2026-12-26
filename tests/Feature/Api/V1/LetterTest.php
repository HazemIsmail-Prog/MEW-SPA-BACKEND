<?php

namespace Tests\Feature\Api\V1;

use App\Models\Letter;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LetterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'sender' => 'Sender Dept',
            'receiver' => 'Receiver Dept',
            'prefix' => 'السادة',
            'subject' => 'Test subject',
            'copyTo' => 'Copy files',
            'body' => 'Letter body',
            'official' => true,
            ...$overrides,
        ];
    }

    public function test_user_can_store_letter_and_only_sees_own_letters(): void
    {
        $owner = User::factory()->regularUser()->create();
        $other = User::factory()->regularUser()->create();

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/letters', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.suffix', 'المحترمين');

        Letter::factory()->create(['user_id' => $other->id]);

        $this->getJson('/api/v1/letters')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_admin_sees_all_letters(): void
    {
        Letter::factory()->create();
        Letter::factory()->create();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/v1/letters')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_index_filters_by_file_number(): void
    {
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);
        Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/letters?id='.$letter->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $letter->id);

        $this->getJson('/api/v1/letters?id=999999')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_show_returns_letter_with_adjacent_ids(): void
    {
        $owner = User::factory()->regularUser()->create();
        $first = Letter::factory()->create(['user_id' => $owner->id]);
        $second = Letter::factory()->create(['user_id' => $owner->id]);
        $third = Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/letters/'.$second->id)
            ->assertOk()
            ->assertJsonPath('data.id', $second->id)
            ->assertJsonPath('data.prev_letter_id', $first->id)
            ->assertJsonPath('data.next_letter_id', $third->id);

        $this->getJson('/api/v1/letters/'.$first->id)
            ->assertOk()
            ->assertJsonPath('data.prev_letter_id', null);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/letters/'.$second->id)->assertForbidden();
    }

    public function test_user_cannot_update_or_delete_another_users_letter(): void
    {
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->putJson('/api/v1/letters/'.$letter->id, $this->payload())->assertForbidden();
        $this->deleteJson('/api/v1/letters/'.$letter->id)->assertForbidden();
    }

    public function test_owner_can_update_and_delete_letter(): void
    {
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->putJson('/api/v1/letters/'.$letter->id, $this->payload(['subject' => 'Changed']))
            ->assertOk()
            ->assertJsonPath('data.subject', 'Changed');

        $this->deleteJson('/api/v1/letters/'.$letter->id)->assertOk();
        $this->assertDatabaseMissing('generated_correspondences', ['id' => $letter->id]);
    }

    public function test_letter_pdf_endpoint_is_not_served(): void
    {
        // Letters are previewed as data in the SPA; no PDF is generated.
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->get('/api/v1/letters/'.$letter->id.'/pdf?variant=normal')
            ->assertNotFound();
    }

    public function test_letter_preferred_pages_is_validated_and_saved(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $id = $this->postJson('/api/v1/letters', $this->payload(['preferred_pages' => 1]))
            ->assertCreated()
            ->assertJsonPath('data.preferred_pages', 1)
            ->json('data.id');

        $this->putJson('/api/v1/letters/'.$id, $this->payload(['preferred_pages' => null]))
            ->assertOk()
            ->assertJsonPath('data.preferred_pages', null);

        $this->postJson('/api/v1/letters', $this->payload(['preferred_pages' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_pages']);

        $this->postJson('/api/v1/letters', $this->payload(['preferred_pages' => 11]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_pages']);
    }

    public function test_changing_letter_author_requires_change_author_permission(): void
    {
        $owner = User::factory()->regularUser()->create();
        $other = User::factory()->regularUser()->create();

        Sanctum::actingAs($owner);

        $letterId = $this->postJson('/api/v1/letters', $this->payload())
            ->assertCreated()
            ->json('data.id');

        $this->putJson('/api/v1/letters/'.$letterId, $this->payload(['user_id' => $other->id]))
            ->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson('/api/v1/letters/'.$letterId, $this->payload(['user_id' => $other->id]))
            ->assertOk()
            ->assertJsonPath('data.user_id', $other->id);
    }

    public function test_user_with_duplicate_permission_can_duplicate_own_letter(): void
    {
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create([
            'user_id' => $owner->id,
            'subject' => 'Duplicated subject',
            'body' => 'Duplicated body',
            'official' => true,
            'preferred_pages' => 2,
        ]);

        Sanctum::actingAs($owner);

        $newId = $this->postJson('/api/v1/letters/'.$letter->id.'/duplicate')
            ->assertCreated()
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.subject', 'Duplicated subject')
            ->assertJsonPath('data.body', 'Duplicated body')
            ->assertJsonPath('data.official', true)
            ->assertJsonPath('data.preferred_pages', 2)
            ->json('data.id');

        $this->assertNotEquals($letter->id, $newId);
        $this->assertDatabaseHas('generated_correspondences', ['id' => $newId, 'subject' => 'Duplicated subject']);
        $this->assertCount(2, Letter::query()->where('subject', 'Duplicated subject')->get());
    }

    public function test_duplicate_requires_permission_and_access_to_the_source_letter(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);

        $duplicatePermission = Permission::query()->where('name', 'letters.duplicate')->firstOrFail();
        $viewAllPermission = Permission::query()->where('name', 'letters.viewAll')->firstOrFail();

        // User without the duplicate permission cannot duplicate even their own letter.
        $withoutPermission = User::factory()->regularUser()->create();
        $withoutPermission->permissions()->detach($duplicatePermission->id);
        $ownLetter = Letter::factory()->create(['user_id' => $withoutPermission->id]);

        Sanctum::actingAs($withoutPermission);
        $this->postJson('/api/v1/letters/'.$ownLetter->id.'/duplicate')->assertForbidden();

        // User with the duplicate permission but no access to someone else's letter.
        $noAccess = User::factory()->regularUser()->create();
        $noAccess->permissions()->syncWithoutDetaching([$duplicatePermission->id]);

        Sanctum::actingAs($noAccess);
        $this->postJson('/api/v1/letters/'.$letter->id.'/duplicate')->assertForbidden();

        // User with both permissions can duplicate another user's letter; the copy is theirs.
        $privileged = User::factory()->regularUser()->create();
        $privileged->permissions()->syncWithoutDetaching([$duplicatePermission->id, $viewAllPermission->id]);

        Sanctum::actingAs($privileged);
        $this->postJson('/api/v1/letters/'.$letter->id.'/duplicate')
            ->assertCreated()
            ->assertJsonPath('data.user_id', $privileged->id);
    }

    public function test_letter_preview_is_not_served_by_backend(): void
    {
        // The preview is rendered by the SPA from the show endpoint's JSON
        // data; the backend no longer serves a styled HTML preview page.
        $owner = User::factory()->regularUser()->create();
        $letter = Letter::factory()->create(['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->get('/api/v1/letters/'.$letter->id.'/preview?variant=normal')
            ->assertNotFound();
    }
}
