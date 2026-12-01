<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\Auditeur;
use App\Models\Deliberation;
use App\Models\InscriptionAnnuelle;
use App\Models\ResultatAnnuel;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;
use Illuminate\Support\Collection;

/**
 * Tranches du profil académique lues sur la plateforme (spec du profil académique §3). Décision de l'année : la
 * délibération annuelle arrêtée et publiée de la session la plus avancée (jury d'admission, rattrapage, normale). Une
 * délibération arrêtée non publiée rend la tranche provisoire (R6) ; une simulation ou une délibération rectifiée
 * n'est jamais lue.
 */
final class TranchesPlateforme
{
    private const RANG_SESSION = ['normale' => 1, 'rattrapage' => 2, Deliberation::ADMISSION => 3];

    private const DECISIONS = ['AD' => Tranche::ADMIS, 'AS' => Tranche::AUTORISE_SOUTENIR, 'AJ' => Tranche::NON_ADMIS];

    private const LIBELLES = ['AD' => 'Admis', 'AS' => 'Autorisé à soutenir', 'AJ' => 'Non admis'];

    private const MODES = [
        ResultatsAuditeur::ACQUISE => LigneUe::ACQUISE,
        ResultatsAuditeur::JURY => LigneUe::JURY,
        ResultatsAuditeur::CAPITALISEE => LigneUe::CAPITALISEE,
        ResultatsAuditeur::NON_ACQUISE => LigneUe::NON_ACQUISE,
    ];

    public function __construct(private readonly ResultatsAuditeur $resultats, private readonly ParcoursAuditeur $parcours) {}

    /** @return list<Tranche> par année croissante */
    public function pour(Auditeur $auditeur): array
    {
        $inscriptions = $auditeur->inscriptions()->with(['parcours', 'auditeur.candidature'])->orderBy('annee_academique')->get();
        if ($inscriptions->isEmpty()) {
            return [];
        }
        $resultats = ResultatAnnuel::query()
            ->whereIn('inscription_annuelle_id', $inscriptions->pluck('id'))
            ->whereHas('deliberation', fn ($q) => $q->where('statut', Deliberation::ARRETEE))
            ->with(['deliberation', 'inscriptionAnnuelle.auditeur'])
            ->get()
            ->groupBy('inscription_annuelle_id');
        $promotion = NumerotationSemestres::promotionDeAuditeur($auditeur);

        return $inscriptions
            ->map(fn (InscriptionAnnuelle $i): Tranche => $this->tranche($i, $resultats->get($i->id, collect()), $promotion))
            ->values()->all();
    }

    /** @param  Collection<int, ResultatAnnuel>  $resultats  résultats arrêtés de l'inscription */
    private function tranche(InscriptionAnnuelle $inscription, Collection $resultats, mixed $promotion): Tranche
    {
        $annuels = $resultats->filter(fn (ResultatAnnuel $r): bool => ! $r->deliberation->estSemestrielle())
            ->sortBy(fn (ResultatAnnuel $r): string => (self::RANG_SESSION[$r->deliberation->session] ?? 0).'|'.$r->deliberation->arretee_at?->format('YmdHis'));
        $publies = $annuels->filter(fn (ResultatAnnuel $r): bool => $r->deliberation->publiee_at !== null);
        $retenu = $publies->last() ?? $annuels->last();
        $parcours = $this->parcours->pour($inscription);
        $niveau = (string) $inscription->niveau;

        $signalements = [];
        $suivant = $retenu === null ? null : $annuels->last(fn (ResultatAnnuel $r): bool => $r->deliberation->publiee_at === null
            && (self::RANG_SESSION[$r->deliberation->session] ?? 0) > (self::RANG_SESSION[$retenu->deliberation->session] ?? 0));
        if ($suivant !== null && $retenu->deliberation->publiee_at !== null) {
            $signalements[] = 'Délibération '.(Deliberation::SESSIONS[$suivant->deliberation->session] ?? $suivant->deliberation->session).' arrêtée, pas encore publiée.';
        }
        if ($retenu === null) {
            $signalements[] = 'Aucune délibération arrêtée pour cette année.';
        }
        $ues = $retenu === null ? [] : $this->lignes($retenu);
        $decision = $retenu === null ? null : (self::DECISIONS[$retenu->decision] ?? null);

        return new Tranche(
            annee: (string) $inscription->annee_academique,
            niveau: $niveau,
            option: $parcours?->code,
            optionLibelle: $parcours?->libelle,
            diplome: CalculProfil::cleDiplome($niveau, $parcours?->code),
            source: Tranche::PLATEFORME,
            statut: $retenu === null ? Tranche::SANS_DECISION : ($retenu->deliberation->publiee_at !== null ? Tranche::DEFINITIVE : Tranche::PROVISOIRE),
            ues: $ues,
            moyenne: $retenu?->moyenne === null ? null : (float) $retenu->moyenne,
            mgp: $retenu?->mgp === null ? null : (float) $retenu->mgp,
            mention: $retenu === null ? null : (filled($retenu->mention) ? (string) $retenu->mention : CalculProfil::mention($retenu->moyenne === null ? null : (float) $retenu->moyenne, $decision)),
            decision: $decision,
            decisionLibelle: $retenu === null ? null : (self::LIBELLES[$retenu->decision] ?? $retenu->decision),
            creditsAcquis: $retenu?->credits_acquis === null ? null : (int) $retenu->credits_acquis,
            provenance: $retenu === null ? 'Plateforme, aucune délibération arrêtée' : self::provenance($retenu->deliberation),
            reference: (string) $inscription->uuid,
            semestres: $this->semestres($resultats, $promotion),
            signalements: $signalements,
            rang: $retenu?->rang === null ? null : (int) $retenu->rang,
        );
    }

    /** @return list<LigneUe> */
    private function lignes(ResultatAnnuel $resultat): array
    {
        $session = $resultat->deliberation->session === 'rattrapage' ? 'Rattrapage' : 'Normale';

        return array_map(fn (array $u): LigneUe => new LigneUe(
            $u['code'], $u['intitule'], null, $u['credits'], $u['note'], $u['grade'], 'S'.$u['semestre_affiche'], $session,
            self::MODES[$u['mode']] ?? LigneUe::NON_ACQUISE, $u['annee_acquisition'],
        ), $this->resultats->ues($resultat));
    }

    /**
     * Semestres délibérés et publiés (une ligne par semestre, session la plus avancée).
     *
     * @param  Collection<int, ResultatAnnuel>  $resultats
     * @return list<array{semestre: string, moyenne: ?float, decision: string}>
     */
    private function semestres(Collection $resultats, mixed $promotion): array
    {
        return $resultats
            ->filter(fn (ResultatAnnuel $r): bool => $r->deliberation->estSemestrielle() && $r->deliberation->publiee_at !== null)
            ->sortBy(fn (ResultatAnnuel $r): string => $r->deliberation->semestre.'|'.(self::RANG_SESSION[$r->deliberation->session] ?? 0))
            ->keyBy(fn (ResultatAnnuel $r): int => (int) $r->deliberation->semestre)
            ->map(fn (ResultatAnnuel $r): array => [
                'semestre' => NumerotationSemestres::libelleCourt((int) $r->deliberation->semestre, $promotion),
                'moyenne' => $r->moyenne === null ? null : (float) $r->moyenne,
                'decision' => (string) (Deliberation::DECISIONS_SEMESTRE[$r->decision] ?? $r->decision),
            ])->values()->all();
    }

    private static function provenance(Deliberation $d): string
    {
        $date = fn ($t): string => (string) $t?->timezone('Africa/Douala')->format('d/m/Y');

        return 'Délibération '.$d->numero_pv.' du '.$date($d->arretee_at)
            .($d->publiee_at !== null ? ', publiée le '.$date($d->publiee_at) : ', non publiée');
    }
}
