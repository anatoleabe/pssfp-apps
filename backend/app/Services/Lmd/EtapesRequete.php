<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\Requete;
use App\Models\RequeteEvenement;
use App\Models\User;

/** Changement d'étape d'une requête, avec son événement (ajout seul). Réservé aux services des requêtes. */
final class EtapesRequete
{
    public static function passer(Requete $requete, string $statut, string $libelle, ?string $detail, ?User $auteur): void
    {
        $requete->forceFill(['statut' => $statut])->save();
        self::evenement($requete, $statut, $libelle, $detail, $auteur);
    }

    public static function evenement(Requete $requete, string $statut, string $libelle, ?string $detail, ?User $auteur): void
    {
        RequeteEvenement::query()->create(['requete_id' => $requete->id, 'statut' => $statut, 'libelle' => mb_substr($libelle, 0, 255),
            'detail' => $detail === null ? null : mb_substr($detail, 0, 1000), 'visible_auditeur' => true, 'auteur_id' => $auteur?->id]);
    }
}
