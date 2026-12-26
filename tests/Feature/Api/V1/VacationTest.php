<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Models\Vacation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VacationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_vacations(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $employee = User::factory()->create();

        $id = $this->postJson('/api/v1/vacations', [
            'user_id' => $employee->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-10',
            'reason' => 'Annual leave',
            'type' => 'annual',
        ])->assertCreated()
            ->assertJsonPath('data.user_id', $employee->id)
            ->assertJsonPath('data.formatted_start_date', '2026-12-01')
            ->json('data.id');

        $this->putJson('/api/v1/vacations/'.$id, [
            'user_id' => $employee->id,
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-11',
            'reason' => 'Extended',
            'type' => 'annual',
        ])->assertOk()->assertJsonPath('data.formatted_start_date', '2026-12-02');

        $this->deleteJson('/api/v1/vacations/'.$id)->assertOk();
        $this->assertDatabaseMissing('vacations', ['id' => $id]);
    }

    public function test_vacation_index_month_year_overlap(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        Vacation::factory()->create([
            'start_date' => '2026-12-28',
            'end_date' => '2027-01-05',
        ]);
        Vacation::factory()->create([
            'start_date' => '2027-06-01',
            'end_date' => '2027-06-05',
        ]);

        $this->getJson('/api/v1/vacations?month=1&year=2027')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_manager_can_view_but_not_manage_vacations(): void
    {
        Sanctum::actingAs(User::factory()->manager()->create());

        $this->getJson('/api/v1/vacations')->assertOk();

        $employee = User::factory()->create();

        $this->postJson('/api/v1/vacations', [
            'user_id' => $employee->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'type' => 'annual',
        ])->assertForbidden();
    }
}
