<?php

declare(strict_types=1);

namespace App\Support\Profil;

/**
 * Profil académique individuel (spec du profil académique) : consolidation en lecture seule de la plateforme et de
 * l'archive ACMA. L'écran et les PDF le présentent ; ils ne calculent rien.
 */
final readonly class Profil
{
    /**
     * @param  array{nom: string, naissance: ?string, lieu: ?string, nationalite: ?string, matricule: ?string, premiere_inscription: ?string}  $identite
     * @param  list<Tranche>  $tranches  par année croissante, M1 avant M2 la même année
     * @param  list<Diplome>  $diplomes  le M1 d'abord, puis chaque M2 dans l'ordre où il a été commencé
     * @param  array<string, float>  $moyennesCycle  par clé de diplôme de M2 (P3)
     * @param  array{passage_m2: bool, soutenance: array<string, bool>, diplome: array<string, bool>}  $eligibilites  indicatives (R8)
     */
    public function __construct(
        public array $identite,
        public array $tranches,
        public array $diplomes,
        public array $moyennesCycle,
        public array $eligibilites,
    ) {}

    public function vide(): bool
    {
        return $this->tranches === [];
    }
}
