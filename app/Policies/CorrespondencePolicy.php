<?php

namespace App\Policies;

use App\Models\Correspondence;
use App\Models\User;

class CorrespondencePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('correspondences.view');
    }

    public function view(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.view');
    }

    public function viewSteps(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.steps.view');
    }

    public function viewAttachments(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.attachments.view');
    }

    public function downloadAttachments(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.attachments.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('correspondences.create');
    }

    public function createSteps(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.steps.create');
    }

    public function createAttachments(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.attachments.create');
    }

    public function update(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.update');
    }

    public function updateSteps(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.steps.update');
    }

    public function updateAttachments(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.attachments.update');
    }

    public function assignParent(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.assign-parent');
    }

    public function delete(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.delete');
    }

    public function deleteSteps(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.steps.delete');
    }

    public function deleteAttachments(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.attachments.delete');
    }

    public function restore(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.delete');
    }

    public function forceDelete(User $user, Correspondence $correspondence): bool
    {
        return $user->hasPermission('correspondences.delete');
    }
}
