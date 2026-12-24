<?php

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;

class AnnouncementPolicy
{
    public function view(User $user, Announcement $announcement): bool
    {
        if ($user->isStaffOf($announcement->company_id)) {
            return true;
        }

        return $announcement->is_active && $user->canViewCompanyContent($announcement->company_id);
    }

    public function update(User $user, Announcement $announcement): bool
    {
        return $user->canManageCompany($announcement->company_id);
    }

    public function delete(User $user, Announcement $announcement): bool
    {
        return $user->canManageCompany($announcement->company_id);
    }
}
