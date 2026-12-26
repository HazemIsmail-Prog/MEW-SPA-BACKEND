<?php

namespace App\Policies;

use App\Models\Meeting;
use App\Models\User;

class MeetingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('meetings.view');
    }

    public function view(User $user, Meeting $meeting): bool
    {
        return $user->hasPermission('meetings.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('meetings.create');
    }

    public function update(User $user, Meeting $meeting): bool
    {
        return $user->hasPermission('meetings.update');
    }

    public function delete(User $user, Meeting $meeting): bool
    {
        return $user->hasPermission('meetings.delete');
    }

    public function restore(User $user, Meeting $meeting): bool
    {
        return $user->hasPermission('meetings.delete');
    }

    public function forceDelete(User $user, Meeting $meeting): bool
    {
        return $user->hasPermission('meetings.delete');
    }
}
