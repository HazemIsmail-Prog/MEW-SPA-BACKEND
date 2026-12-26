<?php

namespace App\Policies;

use App\Models\Party;
use App\Models\User;

class PartyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('parties.view');
    }

    public function view(User $user, Party $party): bool
    {
        return $user->hasPermission('parties.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('parties.create');
    }

    public function update(User $user, Party $party): bool
    {
        return $user->hasPermission('parties.update');
    }

    public function delete(User $user, Party $party): bool
    {
        return $user->hasPermission('parties.delete');
    }

    public function restore(User $user, Party $party): bool
    {
        return $user->hasPermission('parties.delete');
    }

    public function forceDelete(User $user, Party $party): bool
    {
        return $user->hasPermission('parties.delete');
    }
}
