<?php

namespace App\Policies;

use App\Models\Info;
use App\Models\User;

class InfoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('infos.view');
    }

    public function view(User $user, Info $info): bool
    {
        return $user->hasPermission('infos.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('infos.create');
    }

    public function update(User $user, Info $info): bool
    {
        return $user->hasPermission('infos.update');
    }

    public function delete(User $user, Info $info): bool
    {
        return $user->hasPermission('infos.delete');
    }
}
