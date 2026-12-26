<?php

namespace App\Policies;

use App\Models\Letter;
use App\Models\User;

class LetterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('letters.view');
    }

    public function view(User $user, Letter $letter): bool
    {
        return $this->isOwner($user, $letter) || $user->hasPermission('letters.viewAll');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('letters.create');
    }

    public function update(User $user, Letter $letter): bool
    {
        return $this->isOwner($user, $letter) || $user->hasPermission('letters.update');
    }

    public function delete(User $user, Letter $letter): bool
    {
        return $this->isOwner($user, $letter) || $user->hasPermission('letters.delete');
    }

    public function duplicate(User $user, Letter $letter): bool
    {
        return $user->hasPermission('letters.duplicate')
            && ($this->isOwner($user, $letter) || $user->hasPermission('letters.viewAll'));
    }

    public function restore(User $user, Letter $letter): bool
    {
        return $this->isOwner($user, $letter) || $user->hasPermission('letters.delete');
    }

    public function forceDelete(User $user, Letter $letter): bool
    {
        return $this->isOwner($user, $letter) || $user->hasPermission('letters.delete');
    }

    protected function isOwner(User $user, Letter $letter): bool
    {
        return $letter->user_id === $user->id;
    }
}
