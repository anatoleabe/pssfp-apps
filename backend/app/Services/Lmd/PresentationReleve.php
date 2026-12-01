<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\Candidature;
use App\Models\Deliberation;
use App\Models\InscriptionAnnuelle;
use App\Models\Parcours;
use App\Models\ResultatAnnuel;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;

/**
 * Présentation commune des relevés de notes (spec du profil académique, P7) : celle des relevés ACMA que connaissent
 * les auditeurs, pour la plateforme (RN-) comme pour l'archive (RH-). Rien n'est calculé ici sur la plateforme : les
 * valeurs viennent de la délibération ; seule la mise en forme est commune.
 *
 * @phpstan-type Releve array{titre: string, annee: string, identite: array<string, ?string>, ues: list<array{code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, grade: ?string, sem_ses: string, dec: string}>, totaux: array{credits: string, moyenne: ?float, mgp: ?float, mention: ?string, decision: string}, source: string}
 */
final class PresentationReleve
{
    /** Décision par UE (règle PSSFP : acquise à 12/20, pas de CANT). */
    public const LEGENDE = 'CA : capitalisée · NC : non capitalisée · (jury) : acquise par décision du jury · R : rattrapage';

    /**
     * Relevé de la plateforme, d'après une délibération publiée.
     *
     * @param  list<array<string, mixed>>  $ues  ResultatsAuditeur::ues()
     * @return array<string, mixed>
     */
    public static function plateforme(?Candidature $dossier, InscriptionAnnuelle $inscription, Deliberation $d, ResultatAnnuel $resultat, array $ues, mixed $promotion): array
    {
        $semestre = $d->estSemestrielle() ? NumerotationSemestres::libelle((int) $d->semestre, $promotion) : null;

        return [
            'titre' => 'Relevé de notes'.($semestre ? ' du '.mb_strtolower($semestre) : ''),
            'annee' => (string) $inscription->annee_academique,
            'identite' => self::identite(
                trim(mb_strtoupper((string) $dossier?->nom).' '.$dossier?->prenom),
                $dossier?->date_naissance?->format('d/m/Y'), $dossier?->lieu_naissance, $dossier?->paysNationalite?->nom ?? $dossier?->nationalite,
                $dossier?->matricule, (string) $inscription->niveau, $inscription->parcours?->libelle,
            ),
            'ues' => array_map(fn (array $ue): array => [
                'code' => (string) $ue['code'], 'intitule' => (string) $ue['intitule'], 'intitule_en' => null,
                'credits' => $ue['credits'] === null ? null : (int) $ue['credits'],
                'note' => $ue['note'] === null ? null : (float) $ue['note'], 'grade' => $ue['grade'] ?? null,
                'sem_ses' => NumerotationSemestres::libelleCourt((int) $ue['semestre'], $promotion),
                'dec' => match ($ue['mode']) {
                    ResultatsAuditeur::JURY => 'CA (jury)',
                    ResultatsAuditeur::CAPITALISEE => 'CA '.($ue['annee_acquisition'] ?? ''),
                    ResultatsAuditeur::NON_ACQUISE => 'NC',
                    default => 'CA',
                },
            ], $ues),
            'totaux' => [
                'credits' => (string) $resultat->credits_acquis, 'moyenne' => $resultat->moyenne === null ? null : (float) $resultat->moyenne,
                'mgp' => $resultat->mgp === null ? null : (float) $resultat->mgp, 'mention' => $resultat->mention,
                'decision' => (string) ($d->decisions()[$resultat->decision] ?? $resultat->decision),
            ],
            'source' => 'Délibération '.$d->numero_pv.' du '.$d->arretee_at?->timezone('Africa/Douala')->format('d/m/Y')
                .', publiée le '.$d->publiee_at?->timezone('Africa/Douala')->format('d/m/Y').'.',
        ];
    }

    /**
     * Corps du relevé d'une année du profil académique (profil détaillé), d'après sa tranche : décision du jury, jamais
     * de rang (P6). Seules les tranches définitives sont présentées ainsi.
     *
     * @param  array{nom: string, naissance: ?string, lieu: ?string, nationalite: ?string, matricule: ?string}  $identite
     * @return array<string, mixed>
     */
    public static function depuisTranche(array $identite, Tranche $t): array
    {
        $acquises = array_filter($t->ues, fn (LigneUe $u): bool => $u->acquise());

        return [
            'titre' => 'Relevé de notes',
            'annee' => $t->annee,
            'identite' => self::identite($identite['nom'], $identite['naissance'], $identite['lieu'], $identite['nationalite'], $identite['matricule'], $t->niveau, $t->optionLibelle),
            'ues' => array_map(fn (LigneUe $u): array => [
                'code' => $u->code, 'intitule' => $u->intitule, 'intitule_en' => $u->intituleEn, 'credits' => $u->credits,
                'note' => $u->note, 'grade' => $u->grade,
                'sem_ses' => $u->semestre.($u->session === 'Rattrapage' ? ' · R' : ''),
                'dec' => match ($u->mode) {
                    LigneUe::JURY => 'CA (jury)',
                    LigneUe::CAPITALISEE => 'CA '.($u->anneeAcquisition ?? ''),
                    LigneUe::ACQUISE => 'CA',
                    default => 'NC',
                },
            ], $t->ues),
            'totaux' => [
                'credits' => (string) ($t->creditsAcquis ?? array_sum(array_map(fn (LigneUe $u): int => (int) $u->credits, $acquises))),
                'moyenne' => $t->moyenne, 'mgp' => $t->mgp, 'mention' => $t->mention, 'decision' => (string) $t->decisionLibelle,
            ],
            'source' => $t->provenance.'.',
        ];
    }

    /** @return array<string, ?string> */
    public static function identite(string $nom, ?string $naissance, ?string $lieu, ?string $nationalite, ?string $matricule, string $niveau, ?string $option): array
    {
        return [
            'nom' => $nom, 'naissance' => $naissance, 'lieu' => filled($lieu) ? $lieu : null,
            'nationalite' => filled($nationalite) ? mb_strtoupper((string) $nationalite) : null, 'matricule' => $matricule,
            'niveau' => $niveau === 'M1' ? '1' : ($niveau === 'M2' ? '2' : $niveau),
            // Nomenclature des attestations de la FSEG : « Spécialité » = Finances publiques, « Option » = le parcours.
            'specialite' => (string) config('formation.specialite'), 'option' => $option,
        ];
    }

    /** Libellé de l'option (parcours) d'après son code, ACMA ou plateforme : TC, ACFP, FFCP… */
    public static function option(?string $code, string $niveau): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return Parcours::query()->where('code', $code)->where('niveau', $niveau)->value('libelle') ?? $code;
    }
}
