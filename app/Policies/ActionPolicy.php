<?php

namespace App\Policies;

use App\Models\Action;
use App\Models\User;

class ActionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('actions.view');
    }

    public function view(User $user, Action $action): bool
    {
        return $user->hasPermission('actions.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('actions.create');
    }

    public function update(User $user, Action $action): bool
    {
        return $action->created_by === $user->id || $user->hasPermission('actions.update');
    }

    public function delete(User $user, Action $action): bool
    {
        return $action->created_by === $user->id || $user->hasPermission('actions.delete');
    }
}
