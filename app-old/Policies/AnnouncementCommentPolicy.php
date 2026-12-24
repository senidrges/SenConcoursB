<?php

namespace App\Policies;

use App\Models\AnnouncementComment;
use App\Models\User;

class AnnouncementCommentPolicy
{
    public function view(User $user, AnnouncementComment $comment): bool
    {
        return $user->can('view', $comment->announcement);
    }

    public function delete(User $user, AnnouncementComment $comment): bool
    {
        return $user->id === $comment->user_id
            || $user->canManageCompany($comment->announcement->company_id);
    }
}
