<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserSeeder extends Seeder
{
    /**
     * Permission grants per legacy `role` value in users.json. The app
     * itself has no roles — this mapping lives only in seeding so the
     * historical data file keeps producing the same grants.
     *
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

    public function run(): void
    {
        $users = json_decode(file_get_contents(database_path('seeders/data/users.json')), true);

        $roles = [];

        $partyMemberships = [];

        foreach ($users as &$user) {
            $roles[$user['id']] = $user['role'] ?? 'user';
            unset($user['role']);
            $partyMemberships[] = [
                'party_id' => $user['stakeholder_id'] ?? 1,
                'user_id' => $user['id'],
                'is_current' => 1,
            ];
            unset($user['stakeholder_id']);
        }

        DB::table('users')->insert($users);

        DB::table('party_user')->insert($partyMemberships);

        foreach ($roles as $id => $role) {
            $user = User::query()->find($id);

            if ($user !== null) {
                $this->syncNamedPermissions($user, $this->permissionsForRole($role));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function permissionsForRole(string $role): array
    {
        return match ($role) {
            'superAdmin' => PermissionCatalog::names(),
            'admin' => array_values(array_diff(
                PermissionCatalog::names(),
                self::ADMIN_EXCLUDED_PERMISSIONS,
            )),
            'manager' => self::MANAGER_PERMISSIONS,
            default => self::USER_PERMISSIONS,
        };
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
