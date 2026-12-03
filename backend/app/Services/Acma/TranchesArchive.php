<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Models\AcmaComplement;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Models\Parcours;
use App\Models\RegleEvaluation;
use App\Services\Lmd\CalculProfil;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;
use Illuminate\Support\Collection;

/**
 * Tranches du profil académique lues dans l'archive ACMA (spec du profil académique §3). Lecture seule et sans refus :
 * une donnée incomplète est signalée, jamais devinée. Les refus de délivrance restent dans DocumentsHistoriques.
 */
final class TranchesArchive
{
    /** L'archive ne fournit jamais d'année à partir de celle-ci : la plateforme en fait foi (R1). */
    public const PREMIERE_ANNEE_PLATEFORME = '2026-2027';

    private const DECISIONS = [
        Tranche::ADMIS => 'Admis',
        Tranche::AUTORISE_SOUTENIR => 'Autorisé à soutenir',
        Tranche::NON_ADMIS => 'Non admis',
    ];

    /**
     * Tranches de tous les dossiers d'archive donnés (fiches d'un même auditeur), par année croissante.
     *
     * @param  Collection<int, AcmaDossier>  $dossiers
     * @return list<Tranche>
     */
    public function pour(Collection $dossiers): array
    {
        $ids = $dossiers->filter(fn (AcmaDossier $d): bool => $d->retire_de_la_source_at === null)->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }
        // Lecture propre : les relations déjà chargées par l'appelant (fiche d'archive) ne sont pas remplacées.
        $dossiers = AcmaDossier::query()->whereKey($ids)->orderBy('id')->with([
            'inscriptions' => fn ($q) => $q->whereNull('retire_de_la_source_at'),
            'inscriptions.resultats' => fn ($q) => $q->whereNull('retire_de_la_source_at'),
            'inscriptions.resultats.unite',
            'complements',
        ])->get();
        $libelles = Parcours::query()->get(['code', 'niveau', 'libelle'])->mapWithKeys(fn (Parcours $p): array => [$p->niveau.'|'.$p->code => $p->libelle])->all();

        $tranches = [];
        foreach ($dossiers as $dossier) {
            foreach ($dossier->inscriptions as $inscription) {
                if (! preg_match('/^\d{4}-\d{4}$/', (string) $inscription->annee) || $inscription->annee >= self::PREMIERE_ANNEE_PLATEFORME) {
                    continue;
                }
                $tranche = $this->tranche($inscription, $dossier->complements, $libelles, $dossier->inscriptions);
                $cle = $tranche->annee.'|'.$tranche->diplome;
                if (isset($tranches[$cle])) {
                    // Même année, même diplôme dans deux fiches : rien n'est compté tant que l'archive n'est pas arbitrée.
                    $tranches[$cle] = self::enDouble($tranches[$cle]);

                    continue;
                }
                $tranches[$cle] = $tranche;
            }
        }
        ksort($tranches);

        return array_values($tranches);
    }

    /**
     * @param  Collection<int, AcmaComplement>  $complements  ceux du dossier
     * @param  array<string, string>  $libelles  libellés des parcours, par « niveau|code »
     * @param  Collection<int, AcmaInscription>|null  $inscriptions  celles du dossier, pour les UE capitalisées
     */
    public function tranche(AcmaInscription $inscription, Collection $complements, array $libelles = [], ?Collection $inscriptions = null): Tranche
    {
        $retenus = $complements->where('champ', 'note_retenue')->pluck('resultat_id')->map(fn ($id): int => (int) $id)->all();
        $ues = self::ues($inscription->resultats, $retenus, true);
        $reunies = self::avecCapitalisees($inscription, $inscriptions ?? collect(), $complements, $ues);
        $lignes = self::lignes($reunies ?? $ues);
        $decision = ArchivesAcma::decision($inscription, $complements);
        $code = array_key_exists($decision['code'], self::DECISIONS) ? $decision['code'] : null;
        $moyenne = self::moyenne($inscription, $complements);
        $niveau = (string) $inscription->niveau;
        $option = filled($inscription->parcours) ? (string) $inscription->parcours : null;

        $signalements = [];
        if ($lignes === []) {
            $signalements[] = 'Aucune note dans ACMA pour cette année.';
        }
        if (array_filter($lignes, fn (LigneUe $u): bool => $u->mode === LigneUe::CONFLIT) !== []) {
            $signalements[] = 'Notes en conflit (fiches fusionnées) : à arbitrer depuis la fiche d\'archive.';
        }
        if ($code === null) {
            $signalements[] = 'Décision non enregistrée : à transcrire du PV signé.';
        }

        return new Tranche(
            annee: (string) $inscription->annee,
            niveau: $niveau,
            option: $option,
            optionLibelle: $option === null ? null : ($libelles[$niveau.'|'.$option] ?? $option),
            diplome: CalculProfil::cleDiplome($niveau, $option),
            source: Tranche::ACMA,
            statut: $code === null ? Tranche::SANS_DECISION : Tranche::DEFINITIVE,
            ues: $lignes,
            moyenne: $moyenne,
            mgp: CalculProfil::mgp($lignes),
            mention: CalculProfil::mention($moyenne, $code),
            decision: $code,
            decisionLibelle: $code === null ? null : self::DECISIONS[$code],
            creditsAcquis: $reunies !== null ? CalculProfil::CREDITS_DIPLOME : ($inscription->credits_acquis === null ? null : (int) $inscription->credits_acquis),
            provenance: 'Archive ACMA, '.self::sourceDecision($inscription, $complements),
            reference: (string) $inscription->uuid,
            signalements: $signalements,
        );
    }

    /**
     * UE d'une inscription d'archive. En conflit non arbitré : exclues ($avecConflits = false, relevé) ou signalées.
     *
     * @param  Collection<int, AcmaResultatUe>  $resultats
     * @param  list<int>  $retenus  résultats retenus en cas de conflit
     * @return list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool, conflit?: bool}>
     */
    public static function ues(Collection $resultats, array $retenus, bool $avecConflits = false): array
    {
        $unitesRetenues = $resultats->filter(fn (AcmaResultatUe $r): bool => in_array($r->id, $retenus, true))->pluck('unite_id')->all();

        return $resultats
            ->filter(fn (AcmaResultatUe $r): bool => ! $r->en_conflit || in_array($r->id, $retenus, true)
                || ($avecConflits && ! in_array($r->unite_id, $unitesRetenues, true)))
            // Ordre du relevé : semestre puis code, comme toujours ; l'identifiant ne départage que les doublons.
            ->sortBy([
                fn (AcmaResultatUe $a, AcmaResultatUe $b): int => sprintf('%02d|%s', (int) $a->unite?->semestre, $a->unite?->code_ue) <=> sprintf('%02d|%s', (int) $b->unite?->semestre, $b->unite?->code_ue),
                fn (AcmaResultatUe $a, AcmaResultatUe $b): int => $a->id <=> $b->id,
            ])
            ->map(fn (AcmaResultatUe $r): array => [
                'semestre' => $r->unite?->semestre ? 'S'.$r->unite->semestre : '—',
                'code' => (string) ($r->unite?->code_ue ?? '—'),
                'intitule' => (string) ($r->unite?->intitule_fr ?? '—'),
                'intitule_en' => filled($r->unite?->intitule_en) ? (string) $r->unite->intitule_en : null,
                'credits' => $r->credits === null ? null : (int) $r->credits,
                'note' => $r->moyenne === null ? null : (float) $r->moyenne,
                'session' => $r->session === 'rattrapage' ? 'Rattrapage' : 'Normale',
                'acquise' => (bool) $r->acquise,
            ] + ($avecConflits ? ['conflit' => $r->en_conflit && ! in_array($r->id, $retenus, true)] : []))
            ->values()->all();
    }

    /**
     * UE d'un M2 admis réunies avec celles acquises les années précédentes (même dossier, même option, décision connue),
     * quand l'ensemble fait exactement 60 crédits (chef de projet, 03/12/2026 : M2 fait sur deux années) ; null sinon. Une UE n'y
     * figure qu'une fois : l'acquise de l'année l'emporte, la non acquise cède la place à la capitalisée. $potentielles : sans
     * attendre la décision des années précédentes ni l'arbitrage de leurs conflits (ce que la réunion donnerait alors).
     *
     * @param  Collection<int, AcmaInscription>  $inscriptions  du dossier, résultats chargés
     * @param  Collection<int, AcmaComplement>  $complements
     * @param  list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool, conflit?: bool}>  $ues  celles de l'année
     * @return list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool, conflit?: bool, annee_acquisition?: string}>|null
     */
    public static function avecCapitalisees(AcmaInscription $inscription, Collection $inscriptions, Collection $complements, array $ues, bool $potentielles = false): ?array
    {
        if ($inscription->niveau !== 'M2' || blank($inscription->parcours) || ArchivesAcma::decision($inscription, $complements)['code'] !== Tranche::ADMIS) {
            return null;
        }
        $reunies = [];
        foreach ($ues as $u) {
            // Ni note en conflit (comptée nulle part avant son arbitrage), ni UE sans code (confondue avec une autre).
            if (($u['conflit'] ?? false) || $u['code'] === '—') {
                return null;
            }
            if ($u['acquise']) {
                $reunies[$u['code']] = $u;
            }
        }
        if (array_sum(array_column($reunies, 'credits')) >= CalculProfil::CREDITS_DIPLOME) {
            return null;
        }
        $retenus = $complements->where('champ', 'note_retenue')->pluck('resultat_id')->map(fn ($id): int => (int) $id)->all();
        $precedentes = $inscriptions->filter(fn (AcmaInscription $i): bool => $i->id !== $inscription->id && $i->retire_de_la_source_at === null
            && $i->niveau === 'M2' && $i->parcours === $inscription->parcours && $i->annee < $inscription->annee
            && ($potentielles || array_key_exists(ArchivesAcma::decision($i, $complements)['code'], self::DECISIONS)))->sortBy('annee');
        foreach ($precedentes as $precedente) {
            foreach (self::ues($precedente->resultats->whereNull('retire_de_la_source_at'), $retenus, $potentielles) as $u) {
                if ($u['acquise'] && $u['code'] !== '—' && ! isset($reunies[$u['code']])) {
                    $reunies[$u['code']] = $u + ['annee_acquisition' => (string) $precedente->annee];
                }
            }
        }
        if (array_sum(array_column($reunies, 'credits')) !== CalculProfil::CREDITS_DIPLOME || array_filter($reunies, fn (array $u): bool => isset($u['annee_acquisition'])) === []) {
            return null;
        }
        foreach ($ues as $u) {
            $reunies[$u['code']] ??= $u;
        }
        usort($reunies, fn (array $a, array $b): int => [$a['semestre'], $a['code']] <=> [$b['semestre'], $b['code']]);

        return $reunies;
    }

    /**
     * @param  list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool, conflit?: bool, annee_acquisition?: string}>  $ues
     * @return list<LigneUe>
     */
    public static function lignes(array $ues): array
    {
        return array_map(fn (array $u): LigneUe => new LigneUe(
            $u['code'], $u['intitule'], $u['intitule_en'], $u['credits'], $u['note'],
            $u['note'] === null ? null : (RegleEvaluation::gradeNational($u['note'])['grade'] ?? null),
            $u['semestre'], $u['session'],
            match (true) {
                $u['conflit'] ?? false => LigneUe::CONFLIT,
                isset($u['annee_acquisition']) => LigneUe::CAPITALISEE,
                $u['acquise'] => LigneUe::ACQUISE,
                default => LigneUe::NON_ACQUISE,
            },
            $u['annee_acquisition'] ?? null,
        ), $ues);
    }

    /**
     * Moyenne du PV transcrit, sinon celle enregistrée dans ACMA, sinon aucune : jamais la moyenne recalculée.
     *
     * @param  Collection<int, AcmaComplement>  $complements
     */
    public static function moyenne(AcmaInscription $inscription, Collection $complements): ?float
    {
        $pv = $complements->where('champ', 'moyenne')->where('inscription_id', $inscription->id)->sortByDesc('id')->first();
        if ($pv !== null && $pv->valeur !== ArchivesAcma::SANS_MOYENNE) {
            return (float) $pv->valeur;
        }

        return $inscription->moyenneEnregistree();
    }

    /** @param  Collection<int, AcmaComplement>  $complements */
    public static function sourceDecision(AcmaInscription $inscription, Collection $complements): string
    {
        $pv = $complements->where('champ', 'decision')->where('inscription_id', $inscription->id)->sortByDesc('id')->first();

        return $pv === null ? 'décision enregistrée dans ACMA' : 'décision transcrite du '.$pv->piece_reference;
    }

    private const EN_DOUBLE = 'Année en double dans l\'archive (deux fiches) : rien n\'est compté avant arbitrage.';

    private static function enDouble(Tranche $t): Tranche
    {
        return new Tranche($t->annee, $t->niveau, $t->option, $t->optionLibelle, $t->diplome, $t->source, Tranche::SANS_DECISION, $t->ues,
            $t->moyenne, $t->mgp, null, null, null, $t->creditsAcquis, $t->provenance, $t->reference, $t->semestres,
            array_values(array_unique([...$t->signalements, self::EN_DOUBLE])));
    }
}
