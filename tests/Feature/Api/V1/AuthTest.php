<?php

namespace Tests\Feature\Api\V1;

use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_with_username_and_password(): void
    {
        $user = User::factory()->create(['username' => 'hazem', 'password' => 'password']);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'hazem',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('data.username', 'hazem')
            ->assertJsonPath('data.id', $user->id);

        $this->assertAuthenticated('web');
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create(['username' => 'hazem', 'password' => 'password']);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'hazem',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);

        $this->assertGuest('web');
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->create([
            'username' => 'inactive',
            'password' => 'password',
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'inactive',
            'password' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);
    }

    public function test_authenticated_user_can_get_me_and_logout(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.username', $user->username);

        $this->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_user_can_switch_party_among_memberships_only(): void
    {
        $user = User::factory()->create();
        $otherParty = Party::factory()->create();
        $nonMemberParty = Party::factory()->create();
        $user->parties()->attach($otherParty->id);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/switch-party', ['party_id' => $nonMemberParty->id])
            ->assertForbidden();

        $originalPartyId = $user->party_id;

        $response = $this->postJson('/api/v1/auth/switch-party', ['party_id' => $otherParty->id])
            ->assertOk()
            ->assertJsonPath('data.party_id', $otherParty->id);

        $this->assertEqualsCanonicalizing([$originalPartyId, $otherParty->id], $response->json('data.party_ids'));

        $this->assertSame($otherParty->id, $user->fresh()->party_id);
    }

    public function test_guest_cannot_access_me(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_bearer_token_authenticates_me_without_session(): void
    {
        $user = User::factory()->create();
        $plainTextToken = $user->createToken('spa')->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$plainTextToken])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_login_issues_a_working_bearer_token(): void
    {
        $user = User::factory()->create(['username' => 'token-user', 'password' => 'password']);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'token-user',
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.id', $user->id);

        $plainTextToken = $response->json('token');
        $this->assertIsString($plainTextToken);
        $this->assertNotSame('', $plainTextToken);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_logout_revokes_the_bearer_token(): void
    {
        $user = User::factory()->create();
        $accessToken = $user->createToken('spa');
        $plainTextToken = $accessToken->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$plainTextToken])
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $accessToken->accessToken->id]);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$plainTextToken])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_user_can_update_password(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-password', $user->fresh()->password));
    }

    public function test_password_change_revokes_other_tokens_but_keeps_current(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $current = $user->createToken('spa');
        $other = $user->createToken('spa');

        $this->withHeaders(['Authorization' => 'Bearer '.$current->plainTextToken])
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'password',
                'password' => 'new-secret-password',
                'password_confirmation' => 'new-secret-password',
            ])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $other->accessToken->id]);
    }
}
