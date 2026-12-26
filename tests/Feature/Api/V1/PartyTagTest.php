<?php

namespace Tests\Feature\Api\V1;

use App\Models\Party;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartyTagTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_parties_and_tags(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $partyId = $this->postJson('/api/v1/parties', [
            'name' => 'Party One',
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $this->assertInstanceOf(Party::class, Party::find($partyId));

        $this->putJson('/api/v1/parties/'.$partyId, [
            'name' => 'Party Renamed',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.name', 'Party Renamed');

        $this->putJson('/api/v1/parties/'.$partyId.'/toggle-active', [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/parties/'.$partyId)->assertOk();

        $tagId = $this->postJson('/api/v1/tags', [
            'name' => 'Urgent',
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $this->assertInstanceOf(Tag::class, Tag::find($tagId));

        $this->putJson('/api/v1/tags/'.$tagId.'/toggle-active', [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/tags/'.$tagId)->assertOk();
        $this->assertDatabaseMissing('tags', ['id' => $tagId]);
    }

    public function test_regular_user_cannot_manage_parties_or_tags(): void
    {
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/parties')->assertForbidden();
        $this->getJson('/api/v1/tags')->assertForbidden();
        $this->postJson('/api/v1/tags', ['name' => 'Nope'])->assertForbidden();
    }
}
