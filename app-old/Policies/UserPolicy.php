<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function view(User $user, User $target): bool
    {
        return $user->is($target) || $user->canManageCompany($target->company_id);
    }

    public function update(User $user, User $target): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return ! $target->isSuperAdmin() && $user->canManageCompany($target->company_id);
    }

    public function delete(User $user, User $target): bool
    {
        return ! $user->is($target) && $this->update($user, $target);
    }
}
