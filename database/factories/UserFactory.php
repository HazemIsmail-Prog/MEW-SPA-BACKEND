<?php

namespace Database\Factories;

use App\Models\Party;
use App\Models\Permission;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * Test-only bundles (the app has no roles; these are just convenient
     * permission sets for factories).
     *
     * @var list<string>
     */
    private const ADMIN_EXCLUDED_PERMISSIONS = [
        'correspondences.viewAll',
        'users.view',
        'users.create',
        'users.update',
        'users.delete',
        'users.permissions',
        'users.impersonate',
    ];

    /**
     * @var list<string>
     */
    private const MANAGER_PERMISSIONS = [
        'correspondences.view',
        'correspondences.steps.view',
        'correspondences.attachments.view',
        'followups.viewAll',
        'letters.view',
        'letters.viewAll',
        'letters.create',
        'letters.duplicate',
        'meetings.view',
        'vacations.view',
        'reports.view',
        'infos.view',
        'actions.view',
        'actions.create',
        'snippets.view',
        'snippets.create',
        'snippets.update',
        'snippets.delete',
    ];

    /**
     * @var list<string>
     */
    private const USER_PERMISSIONS = [
        'correspondences.view',
        'correspondences.duplicate',
        'correspondences.steps.view',
        'correspondences.attachments.view',
        'letters.view',
        'letters.create',
        'letters.duplicate',
        'reports.view',
        'infos.view',
        'actions.view',
        'actions.create',
        'snippets.view',
        'snippets.create',
        'snippets.update',
        'snippets.delete',
    ];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => fake()->unique()->userName().fake()->numberBetween(1, 99999),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => null,
            'password' => static::$password ??= Hash::make('password'),
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            if ($user->parties()->count() === 0) {
                $user->parties()->attach(Party::factory()->create()->id, ['is_current' => true]);
            }

            if ($user->permissions()->count() === 0) {
                $this->syncNamedPermissions($user, self::USER_PERMISSIONS);
            }
        });
    }

    public function superAdmin(): static
    {
        return $this->afterCreating(function (User $user): void {
            $this->syncNamedPermissions($user, PermissionCatalog::names());
        });
    }

    public function admin(): static
    {
        return $this->afterCreating(function (User $user): void {
            $this->syncNamedPermissions($user, array_values(array_diff(
                PermissionCatalog::names(),
                self::ADMIN_EXCLUDED_PERMISSIONS,
            )));
        });
    }

    public function manager(): static
    {
        return $this->afterCreating(function (User $user): void {
            $this->syncNamedPermissions($user, self::MANAGER_PERMISSIONS);
        });
    }

    public function regularUser(): static
    {
        return $this->afterCreating(function (User $user): void {
            $this->syncNamedPermissions($user, self::USER_PERMISSIONS);
        });
    }

    /**
     * @param  list<string>  $names
     */
    private function syncNamedPermissions(User $user, array $names): void
    {
        $ids = [];

        foreach ($names as $name) {
            $definition = PermissionCatalog::find($name);

            if ($definition === null) {
                continue;
            }

            $permission = Permission::query()->firstOrCreate(
                ['name' => $definition['name']],
                ['label' => $definition['label'], 'group' => $definition['group']],
            );

            $ids[] = $permission->id;
        }

        $user->permissions()->sync($ids);
    }
}
