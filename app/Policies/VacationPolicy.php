<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Vacation;

class VacationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('vacations.view');
    }

    public function view(User $user, Vacation $vacation): bool
    {
        return $user->hasPermission('vacations.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('vacations.create');
    }

    public function update(User $user, Vacation $vacation): bool
    {
        return $user->hasPermission('vacations.update');
    }

    public function delete(User $user, Vacation $vacation): bool
    {
        return $user->hasPermission('vacations.delete');
    }

    public function restore(User $user, Vacation $vacation): bool
    {
        return $user->hasPermission('vacations.delete');
    }

    public function forceDelete(User $user, Vacation $vacation): bool
    {
        return $user->hasPermission('vacations.delete');
    }
}
