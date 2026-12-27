<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case SuperAdminEntreprise = 'super_admin_entreprise';
    case Admin = 'admin';
    case Formateur = 'formateur';
    case Collaborateur = 'collaborateur';
    case User = 'user';
    case Candidat = 'candidat';

    /**
     * Rôles rattachés à une entreprise (personnel).
     *
     * @return list<self>
     */
    public static function staff(): array
    {
        return [self::SuperAdminEntreprise, self::Admin, self::Formateur, self::Collaborateur];
    }

    /**
     * Rôles qu'un centre peut attribuer lui-même. Celui du responsable est
     * posé à la création du centre et ne change que par le super admin.
     *
     * @return list<self>
     */
    public static function assignableByCompany(): array
    {
        return [self::Admin, self::Formateur, self::Collaborateur];
    }

    /**
     * Rôles qui administrent le contenu et les paiements d'une entreprise.
     *
     * @return list<self>
     */
    public static function managers(): array
    {
        return [self::SuperAdminEntreprise, self::Admin];
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    public function isManager(): bool
    {
        return in_array($this, self::managers(), true);
    }
}
