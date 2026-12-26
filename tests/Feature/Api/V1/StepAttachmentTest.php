<?php

namespace Tests\Feature\Api\V1;

use App\Models\Attachment;
use App\Models\Correspondence;
use App\Models\Step;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StepAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Correspondence $correspondence;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);

        $this->correspondence = Correspondence::factory()->create();
    }

    public function test_admin_can_manage_steps_with_reorder_and_toggle(): void
    {
        $firstId = $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => 'First step',
        ])->assertCreated()->assertJsonPath('data.order', 1)->json('data.id');

        $secondId = $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => 'Second step',
        ])->assertCreated()->assertJsonPath('data.order', 2)->json('data.id');

        $this->putJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/'.$firstId.'/toggle-completed', [
            'is_completed' => true,
        ])->assertOk()->assertJsonPath('data.is_completed', true);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/reorder', [
            'id' => $secondId,
            'newPosition' => 0,
        ])->assertOk();

        $steps = $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps')->assertOk()->json('data');

        $this->assertSame($secondId, $steps[0]['id']);
        $this->assertSame(1, $steps[0]['order']);
        $this->assertSame($firstId, $steps[1]['id']);
        $this->assertSame(2, $steps[1]['order']);

        $this->putJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/'.$firstId, [
            'action' => 'First step edited',
        ])->assertOk()->assertJsonPath('data.action', 'First step edited');

        $this->deleteJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/'.$firstId)->assertOk();

        $remaining = Step::where('correspondence_id', $this->correspondence->id)->get();
        $this->assertCount(1, $remaining);
        $this->assertSame(1, $remaining->first()->order);
    }

    public function test_admin_can_create_and_update_step_with_date(): void
    {
        $id = $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => "First line\nSecond line",
            'date' => '2026-12-20',
        ])->assertCreated()
            ->assertJsonPath('data.action', "First line\nSecond line")
            ->assertJsonPath('data.date', '2026-12-20')
            ->json('data.id');

        $this->assertDatabaseHas('steps', ['id' => $id, 'date' => '2026-12-20']);

        $this->putJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/'.$id, [
            'action' => 'Updated step text',
            'date' => '2027-01-05',
        ])->assertOk()->assertJsonPath('data.date', '2027-01-05');

        $this->putJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps/'.$id, [
            'action' => 'Updated step text',
            'date' => null,
        ])->assertOk()->assertJsonPath('data.date', null);
    }

    public function test_step_date_is_optional_and_validated(): void
    {
        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => 'No date step',
        ])->assertCreated()->assertJsonPath('data.date', null);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => 'Bad date step',
            'date' => 'not-a-date',
        ])->assertUnprocessable()->assertJsonValidationErrors(['date']);
    }

    public function test_regular_user_can_view_but_not_create_steps(): void
    {
        Step::factory()->create(['correspondence_id' => $this->correspondence->id, 'user_id' => $this->admin->id, 'order' => 1]);

        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/steps', [
            'action' => 'Nope',
        ])->assertForbidden();
    }

    // Attachment upload/download coverage lives in AttachmentUploadTest.
}
