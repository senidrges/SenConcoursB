<?php

namespace App\Policies;

use App\Enums\CompanyValidationStatus;
use App\Models\Company;
use App\Models\User;

class CompanyPolicy
{
    public function view(User $user, Company $company): bool
    {
        if ($user->isStaffOf($company->id)) {
            return true;
        }

        return $company->is_active && (
            $company->validation_status === CompanyValidationStatus::Validated
            || $user->canViewCompanyContent($company->id)
        );
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(User $user, Company $company): bool
    {
        return $user->isSuperAdmin();
    }

    public function delete(User $user, Company $company): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Consulter le catalogue, les annonces et les numéros de paiement.
     */
    public function viewContent(User $user, Company $company): bool
    {
        return $user->canViewCompanyContent($company->id);
    }

    /**
     * Administrer le contenu, le personnel et les paiements.
     */
    public function manage(User $user, Company $company): bool
    {
        return $user->canManageCompany($company->id);
    }
}
