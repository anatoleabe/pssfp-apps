<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\TranchesArchive;
use App\Support\Profil\Profil;
use App\Support\Profil\Tranche;

/**
 * Assembleur du profil académique individuel (spec du profil académique, étape 2) : lecture seule, deux sources.
 *
 * R1 : une année vient d'une seule source. La plateforme fait foi dès qu'elle a délibéré l'année, et toujours à partir
 * de 2026-2027 ; sinon l'archive, quand elle a l'année (les inscriptions de 2025-2026 reprises sur la plateforme pour
 * la scolarité n'y ont ni notes ni délibération : leurs résultats sont dans ACMA).
 */
final class ProfilAcademique
{
    public function __construct(private readonly TranchesPlateforme $plateforme, private readonly TranchesArchive $archive) {}

    public function pourAuditeur(Auditeur $auditeur): Profil
    {
        $auditeur->loadMissing('candidature.paysNationalite');
        $dossiers = AcmaDossier::query()->where('auditeur_id', $auditeur->id)->orderBy('id')->get();
        $tranches = self::fusionner($this->plateforme->pour($auditeur), $this->archive->pour($dossiers));
        $c = $auditeur->candidature;

        return self::profil([
            'nom' => trim(mb_strtoupper((string) $c?->nom).' '.$c?->prenom),
            'naissance' => $c?->date_naissance?->format('d/m/Y'),
            'lieu' => filled($c?->lieu_naissance) ? (string) $c->lieu_naissance : null,
            'nationalite' => $c?->paysNationalite?->nom ?? (filled($c?->nationalite) ? (string) $c->nationalite : null),
            'matricule' => $c?->matricule,
        ], $tranches);
    }

    /** Profil d'un ancien depuis sa fiche d'archive ; s'il a un compte, celui de son auditeur (les deux sources). */
    public function pourDossierArchive(AcmaDossier $dossier): Profil
    {
        if ($dossier->auditeur !== null) {
            return $this->pourAuditeur($dossier->auditeur);
        }

        return self::profil([
            'nom' => mb_strtoupper((string) $dossier->nom_complet),
            'naissance' => explode(' — ', ArchivesAcma::dateNaissance($dossier))[0],
            'lieu' => filled($dossier->lieu_naissance) ? (string) $dossier->lieu_naissance : null,
            'nationalite' => filled($dossier->nationalite) ? (string) $dossier->nationalite : null,
            'matricule' => $dossier->matricule,
        ], $this->archive->pour(collect([$dossier])));
    }

    /**
     * @param  list<Tranche>  $plateforme
     * @param  list<Tranche>  $archive
     * @return list<Tranche> par année croissante, M1 avant M2
     */
    public static function fusionner(array $plateforme, array $archive): array
    {
        // Clé année, niveau, diplôme : deux options de M2 la même année restent deux tranches.
        $retenues = [];
        foreach ($archive as $t) {
            $retenues[$t->annee.'|'.$t->niveau.'|'.$t->diplome] = $t;
        }
        foreach ($plateforme as $t) {
            $memeAnnee = array_filter(array_keys($retenues), fn (string $cle): bool => str_starts_with($cle, $t->annee.'|'.$t->niveau.'|'));
            $prime = $t->statut !== Tranche::SANS_DECISION || $t->annee >= TranchesArchive::PREMIERE_ANNEE_PLATEFORME || $memeAnnee === [];
            if ($prime) {
                foreach ($memeAnnee as $cle) {
                    unset($retenues[$cle]);
                }
                $retenues[$t->annee.'|'.$t->niveau.'|'.$t->diplome] = $t;
            }
        }
        ksort($retenues);

        return array_values($retenues);
    }

    /**
     * @param  array{nom: string, naissance: ?string, lieu: ?string, nationalite: ?string, matricule: ?string}  $identite
     * @param  list<Tranche>  $tranches
     */
    private static function profil(array $identite, array $tranches): Profil
    {
        $diplomes = CalculProfil::diplomes($tranches);

        return new Profil(
            $identite + ['premiere_inscription' => $tranches === [] ? null : $tranches[0]->annee],
            $tranches,
            $diplomes,
            CalculProfil::moyennesCycle($diplomes),
            CalculProfil::eligibilites($diplomes),
        );
    }
}
