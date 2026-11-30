<?php

namespace App\Policies;

use App\Models\CampusPhoto;
use App\Models\User;

class CampusPhotoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAuthenticate() && $user->hasRole(User::StaffRoleSystemSuperAdmin)
            && $user->can('manage-public-notices');
    }

    public function view(User $user, CampusPhoto $photo): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, CampusPhoto $photo): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, CampusPhoto $photo): bool
    {
        return $this->viewAny($user);
    }

    public function reorder(User $user): bool
    {
        return $this->viewAny($user);
    }
}
