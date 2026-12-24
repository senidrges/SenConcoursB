<?php

namespace App\Policies;

use App\Models\Paiement;
use App\Models\User;

class PaiementPolicy
{
    public function view(User $user, Paiement $paiement): bool
    {
        return $user->id === $paiement->user_id || $user->canManageCompany($paiement->company_id);
    }

    /**
     * Le candidat agit sur sa propre session (preuve, annulation, masquage).
     */
    public function act(User $user, Paiement $paiement): bool
    {
        return $user->id === $paiement->user_id;
    }

    /**
     * Valider ou rejeter.
     */
    public function review(User $user, Paiement $paiement): bool
    {
        return $user->canManageCompany($paiement->company_id);
    }

    public function delete(User $user, Paiement $paiement): bool
    {
        return $user->isSuperAdmin();
    }
}
