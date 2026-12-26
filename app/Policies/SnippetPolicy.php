<?php

namespace App\Policies;

use App\Models\Snippet;
use App\Models\User;

class SnippetPolicy
{
    /**
     * Personal snippets stay private to their owner; global snippets are
     * visible to every user and manageable by users holding the
     * snippets.global permission. There is no superAdmin bypass for
     * other users' personal snippets.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('snippets.view');
    }

    public function view(User $user, Snippet $snippet): bool
    {
        return ($snippet->user_id === $user->id || $snippet->is_global)
            && $user->hasPermission('snippets.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('snippets.create');
    }

    public function update(User $user, Snippet $snippet): bool
    {
        if (! $user->hasPermission('snippets.update')) {
            return false;
        }

        return $snippet->user_id === $user->id
            || ($snippet->is_global && $user->hasPermission('snippets.global'));
    }

    public function delete(User $user, Snippet $snippet): bool
    {
        if (! $user->hasPermission('snippets.delete')) {
            return false;
        }

        return $snippet->user_id === $user->id
            || ($snippet->is_global && $user->hasPermission('snippets.global'));
    }
}
