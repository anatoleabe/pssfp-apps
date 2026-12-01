<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Models\AcmaComplement;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Models\DocumentDelivre;
use App\Models\RegleEvaluation;
use App\Models\User;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\PermissionsLmd;
use App\Services\Lmd\PresentationReleve;
use App\Services\Lmd\SceauDocuments;
use App\Support\Journaux;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Relevés de notes délivrés d'après l'archive ACMA (lot 15e, spec §5.4 ; décisions R3, R6, R7 du 01/12/2026).
 *
 * Même scellement que les documents officiels : numéro `RH-AAAA-NNNNNN`, code de vérification, fichier conservé et
 * son empreinte ; un second appel rend le même document. Délivrés seulement sur l'archive gelée : un relevé scellé ne
 * doit plus changer. Pas de grade ni de mention (Q12), jamais de moyenne recalculée.
 */
final class DocumentsHistoriques
{
    public const PERMISSION = PermissionsLmd::RELEVES_PROFILS;

    public function __construct(private readonly SceauDocuments $sceau, private readonly DocumentsOfficiels $officiels) {}

    /** Motif d'indisponibilité, ou null si le relevé peut être délivré. */
    public function indisponibilite(AcmaInscription $inscription): ?string
    {
        try {
            $this->verifier($inscription);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Verrou de la délivrance et des compléments d'un dossier, pour la transaction en cours (toujours ouverte par
     * l'appelant) : un complément et une délivrance du même dossier ne se croisent jamais.
     */
    public static function verrouillerDossier(int $dossierId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [crc32('releve_historique_dossier_'.$dossierId)]);
    }

    /** Relevé en vigueur de cette inscription, s'il existe. */
    public static function releve(AcmaInscription $inscription): ?DocumentDelivre
    {
        return DocumentDelivre::query()->where('type', DocumentDelivre::RELEVE_HISTORIQUE)
            ->where('acma_inscription_id', $inscription->id)->whereNull('revoque_at')->first();
    }

    /**
     * Relevé en vigueur, sinon délivrance.
     *
     * @throws AuthorizationException sans la permission
     * @throws InvalidArgumentException préalable manquant (motif lisible)
     */
    public function obtenir(AcmaInscription $inscription, User $auteur): DocumentDelivre
    {
        if (! $auteur->can(self::PERMISSION)) {
            throw new AuthorizationException('Geste réservé : permission '.self::PERMISSION.' requise.');
        }

        return DB::transaction(function () use ($inscription, $auteur): DocumentDelivre {
            self::verrouillerDossier((int) $inscription->dossier_id);
            $existant = self::releve($inscription);
            if ($existant !== null) {
                // Comme le relevé officiel : un relevé déjà délivré n'est rendu qu'aux mêmes conditions (en règle, présent).
                $this->verifierPresence($inscription);
                $this->enRegle($inscription->dossier()->with('auditeur')->firstOrFail());

                return $existant;
            }
            $donnees = $this->verifier($inscription);
            $annee = (int) substr($inscription->annee, 0, 4);
            $numero = $this->sceau->numero(DocumentDelivre::PREFIXES[DocumentDelivre::RELEVE_HISTORIQUE], $annee, 'document_releve_historique_'.$annee);
            $code = $this->sceau->code();
            $fichier = $this->sceau->conserver($this->pdf($donnees, $numero, $code), 'Le relevé n\'a pas pu être enregistré : réessayez dans quelques minutes.');
            $dossier = $inscription->dossier;
            $document = DocumentDelivre::query()->create([
                'type' => DocumentDelivre::RELEVE_HISTORIQUE, 'numero' => $numero, 'code_verification' => $code,
                'auditeur_id' => $dossier->auditeur_id, 'acma_inscription_id' => $inscription->id,
                'titulaire' => mb_substr((string) $dossier->nom_complet, 0, 255), 'chemin' => $fichier['chemin'], 'sha256' => $fichier['sha256'],
                'delivre_par' => $auteur->id,
            ]);
            activity(Journaux::ARCHIVES)->causedBy($auteur)->event('releve_historique_delivre')
                ->withProperties(['inscription' => $inscription->uuid, 'numero' => $numero])->log('Relevé de notes délivré d\'après l\'archive ACMA');
            if ($dossier->auditeur !== null) {
                activity('lmd')->causedBy($auteur)->performedOn($dossier->auditeur)->event('document_delivre')
                    ->withProperties(['type' => DocumentDelivre::RELEVE_HISTORIQUE, 'numero' => $numero])->log('Document officiel délivré');
            }

            return $document;
        });
    }

    /**
     * Contenu du relevé, préalables contrôlés.
     *
     * @return array{dossier: AcmaDossier, inscription: AcmaInscription, naissance: string, ues: list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool}>, credits_acquis: ?int, credits_programme: ?int, moyenne: ?float, mgp: ?float, mention: ?string, decision: string, source_decision: string, reprise_le: string, releve: array<string, mixed>}
     *
     * @throws InvalidArgumentException
     */
    public function donnees(AcmaInscription $inscription): array
    {
        return $this->verifier($inscription);
    }

    /**
     * @return array{dossier: AcmaDossier, inscription: AcmaInscription, naissance: string, ues: list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool}>, credits_acquis: ?int, credits_programme: ?int, moyenne: ?float, mgp: ?float, mention: ?string, decision: string, source_decision: string, reprise_le: string, releve: array<string, mixed>}
     *
     * @throws InvalidArgumentException
     */
    private function verifier(AcmaInscription $inscription): array
    {
        $gel = DB::table('acma_reprises')->where('statut', 'gelee')->orderByDesc('id')->first(['fin_at', 'gelee_at']);
        if ($gel === null) {
            throw new InvalidArgumentException('L\'archive ACMA n\'est pas encore gelée : les relevés se délivrent après la reprise finale.');
        }
        $this->verifierPresence($inscription);
        $dossier = $inscription->dossier()->with(['complements.auteur:id,name', 'auditeur'])->firstOrFail();
        $resultats = $inscription->resultats()->whereNull('retire_de_la_source_at')->with('unite')->get();
        if ($resultats->isEmpty()) {
            throw new InvalidArgumentException('Aucune note dans ACMA pour '.$inscription->annee.' '.$inscription->niveau.'.');
        }
        $retenus = $dossier->complements->where('champ', 'note_retenue')->pluck('resultat_id')->map(fn ($id): int => (int) $id)->all();
        $retenues = $resultats->filter(fn (AcmaResultatUe $r): bool => in_array($r->id, $retenus, true))->pluck('unite_id')->all();
        $enConflit = $resultats->filter(fn (AcmaResultatUe $r): bool => $r->en_conflit && ! in_array($r->unite_id, $retenues, true));
        if ($enConflit->isNotEmpty()) {
            throw new InvalidArgumentException('Des notes sont en conflit (fiches fusionnées) : retenez une note par UE depuis la fiche d\'archive.');
        }
        [$neLe, $lieu] = self::naissance($dossier);
        $decision = ArchivesAcma::decision($inscription, $dossier->complements);
        if (! in_array($decision['code'], ['admis', 'non_admis', 'autorise_soutenir'], true)) {
            throw new InvalidArgumentException('Aucune décision pour '.$inscription->annee.' '.$inscription->niveau.' : transcrivez celle du PV signé.');
        }
        $this->enRegle($dossier);

        $ues = self::ues($resultats, $retenus);
        $moyenne = self::moyenne($inscription, $dossier->complements);
        $libelleDecision = match ($decision['code']) {
            'admis' => 'Admis',
            'autorise_soutenir' => 'Autorisé à soutenir',
            default => 'Non admis',
        };
        $source = self::sourceDecision($inscription, $dossier->complements);
        $repriseLe = CarbonImmutable::parse($gel->fin_at ?? $gel->gelee_at)->timezone('Africa/Douala')->format('d/m/Y');
        $creditsAcquis = $inscription->credits_acquis === null ? null : (int) $inscription->credits_acquis;
        $creditsProgramme = $inscription->credits_programme === null ? null : (int) $inscription->credits_programme;
        // Grille nationale (P1) : grade de chaque UE, MGP sur les UE acquises pondérée par leurs crédits (comme
        // CalculScenario), mention d'après la moyenne quand l'année est admise.
        $acquises = array_filter($ues, fn (array $u): bool => $u['acquise'] && $u['note'] !== null && (int) $u['credits'] > 0);
        $creditsNotes = array_sum(array_map(fn (array $u): int => (int) $u['credits'], $acquises));
        $mgp = $creditsNotes === 0 ? null
            : round(array_sum(array_map(fn (array $u): float => (RegleEvaluation::gradeNational((float) $u['note'])['points'] ?? 0.0) * (int) $u['credits'], $acquises)) / $creditsNotes, 2);
        $mention = in_array($decision['code'], ['admis', 'autorise_soutenir'], true) && $moyenne !== null ? (RegleEvaluation::gradeNational($moyenne)['appreciation'] ?? null) : null;

        return [
            'dossier' => $dossier, 'inscription' => $inscription, 'naissance' => $neLe.($lieu !== null ? ' à '.$lieu : ''),
            'ues' => $ues, 'credits_acquis' => $creditsAcquis, 'credits_programme' => $creditsProgramme,
            'moyenne' => $moyenne, 'mgp' => $mgp, 'mention' => $mention,
            'decision' => $libelleDecision, 'source_decision' => $source, 'reprise_le' => $repriseLe,
            'releve' => [
                'titre' => 'Relevé de notes', 'annee' => (string) $inscription->annee,
                'identite' => PresentationReleve::identite(mb_strtoupper((string) $dossier->nom_complet), $neLe, $lieu, $dossier->nationalite,
                    $dossier->matricule, (string) $inscription->niveau, PresentationReleve::option($inscription->parcours, (string) $inscription->niveau)),
                'ues' => array_map(fn (array $u): array => [
                    'code' => $u['code'], 'intitule' => $u['intitule'], 'intitule_en' => $u['intitule_en'], 'credits' => $u['credits'],
                    'note' => $u['note'], 'grade' => $u['note'] === null ? null : (RegleEvaluation::gradeNational($u['note'])['grade'] ?? null),
                    'sem_ses' => $u['semestre'].($u['session'] === 'Rattrapage' ? ' · R' : ''), 'dec' => $u['acquise'] ? 'CA' : 'NC',
                ], $ues),
                'totaux' => ['credits' => $creditsAcquis === null ? '—' : $creditsAcquis.($creditsProgramme ? ' / '.$creditsProgramme : ''),
                    'moyenne' => $moyenne, 'mgp' => $mgp, 'mention' => $mention, 'decision' => $libelleDecision],
                'source' => 'Établi d\'après les archives du logiciel ACMA (reprise du '.$repriseLe.'). Décision : '.$source.'.',
            ],
        ];
    }

    /** L'inscription et son dossier figurent toujours dans l'archive (pas disparus du dernier export). */
    private function verifierPresence(AcmaInscription $inscription): void
    {
        if ($inscription->retire_de_la_source_at !== null || $inscription->dossier()->whereNull('retire_de_la_source_at')->doesntExist()) {
            throw new InvalidArgumentException('Cette inscription a disparu du dernier export d\'ACMA.');
        }
    }

    /**
     * Date et lieu de naissance sûrs : complément, sinon date complète d'ACMA ni « vers » ni « à vérifier ».
     *
     * @return array{0: string, 1: ?string} date, lieu
     */
    private static function naissance(AcmaDossier $dossier): array
    {
        $complement = $dossier->complements->where('champ', 'date_naissance')->sortByDesc('id')->first();
        $date = $complement !== null ? CarbonImmutable::parse($complement->valeur)
            : ($dossier->date_naissance !== null && ! $dossier->date_naissance_a_verifier && $dossier->date_naissance_precision !== 'vers' ? $dossier->date_naissance : null);
        if ($date === null) {
            throw new InvalidArgumentException('Date de naissance incertaine dans ACMA : complétez-la d\'après le dossier papier depuis la fiche d\'archive.');
        }

        return [$date->format('d/m/Y'), filled($dossier->lieu_naissance) ? (string) $dossier->lieu_naissance : null];
    }

    /** R6 : un auditeur de la plateforme non en règle n'a pas son relevé, sauf levée de restriction. */
    private function enRegle(AcmaDossier $dossier): void
    {
        $inscription = $dossier->auditeur?->inscriptionCourante()->first();
        if ($inscription !== null && ! $this->officiels->enRegle($inscription)) {
            throw new InvalidArgumentException('Une échéance des frais de scolarité de cet auditeur est en retard : le relevé est retenu, sauf levée de la restriction depuis sa fiche.');
        }
    }

    /**
     * @param  Collection<int, AcmaResultatUe>  $resultats
     * @param  list<int>  $retenus  résultats retenus en cas de conflit
     * @return list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool}>
     */
    private static function ues(Collection $resultats, array $retenus): array
    {
        return $resultats
            ->filter(fn (AcmaResultatUe $r): bool => ! $r->en_conflit || in_array($r->id, $retenus, true))
            ->sortBy(fn (AcmaResultatUe $r): string => sprintf('%02d|%s', (int) $r->unite?->semestre, $r->unite?->code_ue))
            ->map(fn (AcmaResultatUe $r): array => [
                'semestre' => $r->unite?->semestre ? 'S'.$r->unite->semestre : '—',
                'code' => (string) ($r->unite?->code_ue ?? '—'),
                'intitule' => (string) ($r->unite?->intitule_fr ?? '—'),
                'intitule_en' => filled($r->unite?->intitule_en) ? (string) $r->unite->intitule_en : null,
                'credits' => $r->credits === null ? null : (int) $r->credits,
                'note' => $r->moyenne === null ? null : (float) $r->moyenne,
                'session' => $r->session === 'rattrapage' ? 'Rattrapage' : 'Normale',
                'acquise' => (bool) $r->acquise,
            ])->values()->all();
    }

    /**
     * Moyenne du PV transcrit, sinon celle enregistrée dans ACMA, sinon aucune : jamais la moyenne recalculée.
     *
     * @param  Collection<int, AcmaComplement>  $complements
     */
    private static function moyenne(AcmaInscription $inscription, Collection $complements): ?float
    {
        $pv = $complements->where('champ', 'moyenne')->where('inscription_id', $inscription->id)->sortByDesc('id')->first();
        if ($pv !== null && $pv->valeur !== ArchivesAcma::SANS_MOYENNE) {
            return (float) $pv->valeur;
        }

        return $inscription->moyenneEnregistree();
    }

    /** @param  Collection<int, AcmaComplement>  $complements */
    private static function sourceDecision(AcmaInscription $inscription, Collection $complements): string
    {
        $pv = $complements->where('champ', 'decision')->where('inscription_id', $inscription->id)->sortByDesc('id')->first();

        return $pv === null ? 'décision enregistrée dans ACMA' : 'décision transcrite du '.$pv->piece_reference;
    }

    /** @param  array<string, mixed>  $donnees */
    private function pdf(array $donnees, string $numero, string $code): string
    {
        $url = config('pssfp.candidature_app_url').'/verifier/'.$code;

        return Pdf::loadView('pdf.lmd.releve-historique', [
            'releve' => $donnees['releve'], 'numero' => $numero, 'code' => $code, 'url' => $url,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(110)->margin(0)->generate($url)),
            'edite_le' => now('Africa/Douala'),
        ])->setPaper('a4', 'portrait')->output();
    }
}
