<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\RegleEvaluation;
use App\Support\Profil\Diplome;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;

/**
 * Calculs du profil académique (spec du profil académique §3), en fonctions pures : rien n'est lu en base. Les
 * éligibilités sont indicatives (R8) : la décision du jury prime toujours.
 */
final class CalculProfil
{
    /** Crédits requis par diplôme : 60 de M1, 60 de M2 de l'option (R3). */
    public const CREDITS_DIPLOME = 60;

    /** Crédits de M2 qui ouvrent la soutenance (« autorisé à soutenir »). */
    public const CREDITS_SOUTENANCE = 44;

    /**
     * MGP sur 4 (P1) : points de la grille nationale des UE acquises, pondérés par leurs crédits, comme CalculScenario.
     * Les UE sans note, sans crédits ou non acquises n'y entrent pas (R7).
     *
     * @param  list<LigneUe>  $ues
     */
    public static function mgp(array $ues): ?float
    {
        $retenues = array_filter($ues, fn (LigneUe $u): bool => $u->acquise() && $u->note !== null && (int) $u->credits > 0);
        $credits = array_sum(array_map(fn (LigneUe $u): int => (int) $u->credits, $retenues));
        if ($credits === 0) {
            return null;
        }

        return round(array_sum(array_map(
            fn (LigneUe $u): float => (RegleEvaluation::gradeNational((float) $u->note)['points'] ?? 0.0) * (int) $u->credits,
            $retenues,
        )) / $credits, 2);
    }

    /** Mention de l'année : appréciation de la grille pour la moyenne du jury, si admis ou autorisé à soutenir. */
    public static function mention(?float $moyenne, ?string $decision): ?string
    {
        if ($moyenne === null || ! in_array($decision, [Tranche::ADMIS, Tranche::AUTORISE_SOUTENIR], true)) {
            return null;
        }

        return RegleEvaluation::gradeNational($moyenne)['appreciation'] ?? null;
    }

    /** Le M1 est unique ; chaque option de M2 prépare un diplôme distinct (R2). */
    public static function cleDiplome(string $niveau, ?string $option): string
    {
        return $niveau === 'M1' ? 'M1' : $niveau.'-'.($option === null || $option === '' ? '?' : $option);
    }

    /**
     * Diplômes suivis et crédits capitalisés (R3) : une UE (même code) ne compte qu'une fois par diplôme, dans l'année
     * où elle est acquise, et seulement d'une tranche définitive.
     *
     * @param  list<Tranche>  $tranches  par année croissante
     * @return list<Diplome>
     */
    public static function diplomes(array $tranches): array
    {
        $groupes = [];
        foreach ($tranches as $t) {
            $groupes[$t->diplome][] = $t;
        }
        uksort($groupes, fn (string $a, string $b): int => ($a === 'M1' ? 0 : 1) <=> ($b === 'M1' ? 0 : 1));

        $diplomes = [];
        foreach ($groupes as $cle => $groupe) {
            $comptees = [];
            $credits = 0;
            foreach ($groupe as $t) {
                if (! $t->definitive()) {
                    continue;
                }
                foreach ($t->ues as $u) {
                    if ($u->acquiseCetteAnnee() && ! isset($comptees[$u->code])) {
                        $comptees[$u->code] = true;
                        $credits += (int) $u->credits;
                    }
                }
            }
            $derniere = $groupe[count($groupe) - 1];
            // La décision du jury prime (R4, R8) : admis, le diplôme est complet ; autorisé à soutenir, 44 crédits au moins
            // (lot 15e, R7 : « admis sans toutes les UE »). Les crédits comptés sur les UE restent la base sinon.
            $decision = self::derniereDefinitive($groupe)?->decision;
            $plancher = match ($decision) {
                Tranche::ADMIS => self::CREDITS_DIPLOME,
                Tranche::AUTORISE_SOUTENIR => self::CREDITS_SOUTENANCE,
                default => 0,
            };
            $parJury = $credits < $plancher;
            $avecUes = array_values(array_filter($groupe, fn (Tranche $t): bool => $t->ues !== []));
            $reference = $avecUes === [] ? $derniere : $avecUes[count($avecUes) - 1];
            $restantes = $decision === Tranche::ADMIS ? [] : array_values(array_filter($reference->ues,
                fn (LigneUe $u): bool => ! isset($comptees[$u->code]) && $u->mode !== LigneUe::CAPITALISEE));
            $diplomes[] = new Diplome((string) $cle, $derniere->niveau, $derniere->option, $derniere->optionLibelle, max($credits, $plancher),
                self::CREDITS_DIPLOME, $groupe, $restantes, $parJury ? $credits : null);
        }

        return $diplomes;
    }

    /**
     * Moyenne de cycle du diplôme (P3) : M1 et M2 de l'option, pondérés par leurs crédits. Seulement quand les deux
     * années sont admises par une décision définitive.
     */
    public static function moyenneCycle(?Tranche $m1, int $creditsM1, ?Tranche $m2, int $creditsM2): ?float
    {
        if ($m1 === null || $m2 === null || ! $m1->admise() || ! $m2->admise() || $m1->moyenne === null || $m2->moyenne === null || $creditsM1 + $creditsM2 === 0) {
            return null;
        }

        return round(($m1->moyenne * $creditsM1 + $m2->moyenne * $creditsM2) / ($creditsM1 + $creditsM2), 2);
    }

    /**
     * Éligibilités indicatives (R8), sur les crédits capitalisés.
     *
     * @param  list<Diplome>  $diplomes
     * @return array{passage_m2: bool, soutenance: array<string, bool>, diplome: array<string, bool>}
     */
    public static function eligibilites(array $diplomes): array
    {
        $m1 = self::m1($diplomes);
        $m1Complet = $m1 !== null && $m1->creditsCapitalises >= self::CREDITS_DIPLOME;
        $resultat = ['passage_m2' => $m1Complet, 'soutenance' => [], 'diplome' => []];
        foreach ($diplomes as $d) {
            if ($d->niveau !== 'M2') {
                continue;
            }
            $resultat['soutenance'][$d->cle] = $d->creditsCapitalises >= self::CREDITS_SOUTENANCE;
            $resultat['diplome'][$d->cle] = $m1Complet && $d->creditsCapitalises >= self::CREDITS_DIPLOME;
        }

        return $resultat;
    }

    /**
     * Moyennes de cycle par option de M2 (P3).
     *
     * @param  list<Diplome>  $diplomes
     * @return array<string, float>
     */
    public static function moyennesCycle(array $diplomes): array
    {
        $m1 = self::m1($diplomes);
        $moyennes = [];
        foreach ($diplomes as $d) {
            if ($d->niveau !== 'M2') {
                continue;
            }
            // Chaque année compte pour les 60 crédits de son diplôme (P3), même admise sans toutes ses UE.
            $moyenne = self::moyenneCycle($m1?->derniereDecision(), self::CREDITS_DIPLOME, $d->derniereDecision(), self::CREDITS_DIPLOME);
            if ($moyenne !== null) {
                $moyennes[$d->cle] = $moyenne;
            }
        }

        return $moyennes;
    }

    /** @param  list<Tranche>  $tranches */
    private static function derniereDefinitive(array $tranches): ?Tranche
    {
        $definitives = array_values(array_filter($tranches, fn (Tranche $t): bool => $t->definitive()));

        return $definitives === [] ? null : $definitives[count($definitives) - 1];
    }

    /** @param  list<Diplome>  $diplomes */
    private static function m1(array $diplomes): ?Diplome
    {
        foreach ($diplomes as $d) {
            if ($d->cle === 'M1') {
                return $d;
            }
        }

        return null;
    }
}
