<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Autorisations des éléments du catalogue d'une entreprise (types, ministères,
 * niveaux, concours, matières, sujets, formations, numéros Mobile Money).
 *
 * Lecture : personnel de l'entreprise ou candidat inscrit (éléments actifs).
 * Écriture : administrateurs de l'entreprise et super admin.
 */
class CompanyContentPolicy
{
    public function view(User $user, Model $item): bool
    {
        if ($user->isStaffOf($item->company_id)) {
            return true;
        }

        return ($item->is_active ?? true) && $user->canViewCompanyContent($item->company_id);
    }

    public function update(User $user, Model $item): bool
    {
        return $user->canManageCompany($item->company_id);
    }

    public function delete(User $user, Model $item): bool
    {
        return $user->canManageCompany($item->company_id);
    }
}
