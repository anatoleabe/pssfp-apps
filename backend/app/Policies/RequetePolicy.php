<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Requete;
use App\Models\User;
use App\Services\Lmd\PermissionsLmd;

/** Requêtes : vues par la scolarité et la commission ; jamais créées ni supprimées depuis l'administration. */
final class RequetePolicy
{
    public function viewAny(User $user): bool
    {
        return self::accesComplet($user) || $user->can(PermissionsLmd::RELEVES_PROFILS);
    }

    /** Le titulaire de la seule permission « relevés et profils » ne voit que ces demandes. */
    public function view(User $user, Requete $requete): bool
    {
        return self::accesComplet($user) || ($requete->estOfficielle() && $user->can(PermissionsLmd::RELEVES_PROFILS));
    }

    public function create(): bool
    {
        return false;
    }

    public function update(): bool
    {
        return false;
    }

    public function delete(): bool
    {
        return false;
    }

    public function deleteAny(): bool
    {
        return false;
    }

    public static function accesComplet(User $user): bool
    {
        return $user->can(PermissionsLmd::REQUETES_TRAITER) || $user->can(PermissionsLmd::REQUETES_COTER)
            || $user->can(PermissionsLmd::REQUETES_JURY) || $user->can(PermissionsLmd::REQUETES_VALIDER);
    }
}
