<?php

namespace Tests\Feature\Api\V1;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_impersonate_and_switch_back(): void
    {
        $admin = User::factory()->superAdmin()->create(['name' => 'Original Admin']);
        $target = User::factory()->regularUser()->create(['name' => 'Target User']);

        Sanctum::actingAs($admin);

        $impersonateResponse = $this->postJson('/api/v1/auth/impersonate', ['user_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.impersonator.id', $admin->id)
            ->assertJsonPath('data.impersonator.name', 'Original Admin');

        $impersonateResponse->assertCookie('impersonator_id');

        $cookieValue = collect($impersonateResponse->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'impersonator_id')
            ?->getValue();

        $this->withCredentials()->withUnencryptedCookies(['impersonator_id' => $cookieValue])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.impersonator.id', $admin->id);

        $this->withCredentials()->withUnencryptedCookies(['impersonator_id' => $cookieValue])
            ->postJson('/api/v1/auth/stop-impersonating')
            ->assertOk()
            ->assertJsonPath('data.id', $admin->id)
            ->assertJsonPath('data.impersonator', null);
    }

    public function test_bearer_token_impersonation_round_trip(): void
    {
        $admin = User::factory()->superAdmin()->create(['name' => 'Original Admin']);
        $target = User::factory()->regularUser()->create(['name' => 'Target User']);
        $third = User::factory()->regularUser()->create();
        $adminToken = $admin->createToken('spa')->plainTextToken;

        $impersonateResponse = $this->withHeaders(['Authorization' => 'Bearer '.$adminToken])
            ->postJson('/api/v1/auth/impersonate', ['user_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.impersonator.id', $admin->id);

        $impersonationToken = $impersonateResponse->json('token');
        $this->assertIsString($impersonationToken);
        $this->assertNotSame('', $impersonationToken);

        // A token that is itself impersonating cannot impersonate further.
        // (Guards are forgotten between calls so each request re-authenticates
        // from its bearer token instead of the previous request's user.)
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$impersonationToken])
            ->postJson('/api/v1/auth/impersonate', ['user_id' => $third->id])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $stopResponse = $this->withHeaders([
            'Authorization' => 'Bearer '.$impersonationToken,
            'X-Impersonator-Token' => $adminToken,
        ])->postJson('/api/v1/auth/stop-impersonating')
            ->assertOk()
            ->assertJsonPath('data.id', $admin->id)
            ->assertJsonPath('data.impersonator', null);

        $freshToken = $stopResponse->json('token');
        $this->assertIsString($freshToken);
        $this->assertNotSame($adminToken, $freshToken);

        // The presented original token was revoked and replaced.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$adminToken])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$freshToken])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $admin->id);
    }

    public function test_user_without_impersonate_permission_cannot_impersonate(): void
    {
        $user = User::factory()->regularUser()->create();
        $target = User::factory()->regularUser()->create();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/impersonate', ['user_id' => $target->id])
            ->assertForbidden();
    }

    public function test_granted_user_can_impersonate(): void
    {
        $user = User::factory()->regularUser()->create();
        $target = User::factory()->regularUser()->create();

        $permission = Permission::query()->firstOrCreate(
            ['name' => 'users.impersonate'],
            ['label' => 'Impersonate users', 'group' => 'Users'],
        );
        $user->permissions()->attach($permission->id);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/impersonate', ['user_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.impersonator.id', $user->id);
    }

    public function test_cannot_impersonate_while_already_impersonating(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $target = User::factory()->admin()->create();
        $third = User::factory()->regularUser()->create();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/auth/impersonate', ['user_id' => $target->id])
            ->assertOk();

        $this->postJson('/api/v1/auth/impersonate', ['user_id' => $third->id])
            ->assertForbidden();
    }
}
