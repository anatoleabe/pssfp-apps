<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Models\DocumentDelivre;
use App\Models\RegleEvaluation;
use App\Models\User;
use App\Services\Lmd\CalculProfil;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\PermissionsLmd;
use App\Services\Lmd\PresentationReleve;
use App\Services\Lmd\SceauDocuments;
use App\Support\Journaux;
use App\Support\Pdf\Filigrane;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Relevés de notes délivrés d'après l'archive ACMA (lot 15e, spec §5.4 ; décisions R3, R6, R7 du 01/12/2026).
 *
 * Même scellement que les documents officiels : numéro `RH-AAAA-NNNNNN`, code de vérification, fichier conservé et
 * son empreinte ; un second appel rend le même document. Délivrés seulement sur l'archive gelée : un relevé scellé ne
 * doit plus changer. Grades, MGP et mention selon la grille nationale (P1), jamais de moyenne recalculée.
 */
final class DocumentsHistoriques
{
    public const PERMISSION = PermissionsLmd::RELEVES_PROFILS;

    /** R6 : motif lisible à l'écran ; la série l'imprime sous une forme neutre (`ReleveSerie::MOTIF_RETENU`). */
    public const MOTIF_IMPAYE = 'Une échéance des frais de scolarité de cet auditeur est en retard : le relevé est retenu, sauf levée de la restriction depuis sa fiche.';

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
     * Aperçu du relevé, sans valeur : mêmes droits et mêmes contrôles que la délivrance, sauf le gel. Filigrane, ni numéro
     * ni code ; rien n'est conservé.
     *
     * @throws AuthorizationException sans la permission
     * @throws InvalidArgumentException préalable manquant (motif lisible)
     */
    public function apercu(AcmaInscription $inscription, User $auteur): string
    {
        if (! $auteur->can(self::PERMISSION)) {
            throw new AuthorizationException('Geste réservé : permission '.self::PERMISSION.' requise.');
        }
        $pdf = $this->pdf($this->donnees($inscription, true), null, null);
        activity(Journaux::ARCHIVES)->causedBy($auteur)->event('apercu_releve')
            ->withProperties(['inscription' => $inscription->uuid])->log('Aperçu d\'un relevé de notes d\'archive');
        $auditeur = $inscription->dossier?->auditeur;
        if ($auditeur !== null) {
            activity('lmd')->causedBy($auteur)->performedOn($auditeur)->event('apercu_releve')
                ->withProperties(['inscription' => $inscription->uuid])->log('Aperçu d\'un relevé de notes d\'archive');
        }

        return $pdf;
    }

    /**
     * Contenu du relevé, préalables contrôlés.
     *
     * @return array{dossier: AcmaDossier, inscription: AcmaInscription, naissance: string, ues: list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool}>, credits_acquis: ?int, credits_programme: ?int, moyenne: ?float, mgp: ?float, mention: ?string, decision: string, source_decision: string, reprise_le: string, releve: array<string, mixed>}
     *
     * @throws InvalidArgumentException
     */
    public function donnees(AcmaInscription $inscription, bool $apercu = false): array
    {
        return $this->verifier($inscription, $apercu);
    }

    /**
     * @return array{dossier: AcmaDossier, inscription: AcmaInscription, naissance: string, ues: list<array{semestre: string, code: string, intitule: string, intitule_en: ?string, credits: ?int, note: ?float, session: string, acquise: bool}>, credits_acquis: ?int, credits_programme: ?int, moyenne: ?float, mgp: ?float, mention: ?string, decision: string, source_decision: string, reprise_le: string, releve: array<string, mixed>}
     *
     * @throws InvalidArgumentException
     */
    private function verifier(AcmaInscription $inscription, bool $apercu = false): array
    {
        $reprise = DB::table('acma_reprises')->where('statut', 'gelee')->orderByDesc('id')->first(['fin_at', 'gelee_at']);
        if ($reprise === null && $apercu) {
            $reprise = DB::table('acma_reprises')->where('statut', 'appliquee')->orderByDesc('id')->first(['fin_at', 'gelee_at']);
        }
        if ($reprise === null) {
            throw new InvalidArgumentException($apercu ? 'Aucune reprise d\'ACMA appliquée : il n\'y a rien à montrer.'
                : 'L\'archive ACMA n\'est pas encore gelée : les relevés se délivrent après la reprise finale.');
        }
        $this->verifierPresence($inscription);
        $dossier = $inscription->dossier()->with(['complements.auteur:id,name', 'auditeur', 'inscriptions.resultats.unite'])->firstOrFail();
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

        $ues = TranchesArchive::ues($resultats, $retenus);
        $reunies = TranchesArchive::avecCapitalisees($inscription, $dossier->inscriptions, $dossier->complements, $ues);
        // Le relevé scellé ne changera plus : il attend ce qui manque aux années précédentes du même M2.
        if ($reunies === null && TranchesArchive::avecCapitalisees($inscription, $dossier->inscriptions, $dossier->complements, $ues, true) !== null) {
            throw new InvalidArgumentException('Ce M2 se complète d\'une année précédente sans décision ou aux notes en conflit : transcrivez son PV ou arbitrez ses notes depuis la fiche d\'archive.');
        }
        $ues = $reunies ?? $ues;
        $moyenne = TranchesArchive::moyenne($inscription, $dossier->complements);
        $libelleDecision = match ($decision['code']) {
            'admis' => 'Admis',
            'autorise_soutenir' => 'Autorisé à soutenir',
            default => 'Non admis',
        };
        $source = TranchesArchive::sourceDecision($inscription, $dossier->complements);
        $repriseLe = CarbonImmutable::parse($reprise->fin_at ?? $reprise->gelee_at)->timezone('Africa/Douala')->format('d/m/Y');
        $creditsAcquis = $reunies !== null ? CalculProfil::CREDITS_DIPLOME : ($inscription->credits_acquis === null ? null : (int) $inscription->credits_acquis);
        $creditsProgramme = $reunies !== null ? CalculProfil::CREDITS_DIPLOME : ($inscription->credits_programme === null ? null : (int) $inscription->credits_programme);
        // Grille nationale (P1) : grade de chaque UE ; MGP et mention calculées comme au profil académique.
        $mgp = CalculProfil::mgp(TranchesArchive::lignes($ues));
        $mention = CalculProfil::mention($moyenne, $decision['code']);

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
                    'sem_ses' => $u['semestre'].($u['session'] === 'Rattrapage' ? ' · R' : ''), 'dec' => isset($u['annee_acquisition']) ? 'CA '.$u['annee_acquisition'] : ($u['acquise'] ? 'CA' : 'NC'),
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
     * Date et lieu de naissance sûrs : complément, sinon date complète d'ACMA ni « vers » ni « à vérifier ». Partagée avec
     * le profil académique délivré d'un ancien sans compte.
     *
     * @return array{0: string, 1: ?string} date, lieu
     */
    public static function naissance(AcmaDossier $dossier): array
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
            throw new InvalidArgumentException(self::MOTIF_IMPAYE);
        }
    }

    /**
     * Sans numéro ni code : aperçu filigrané, sans vérification possible.
     *
     * @param  array<string, mixed>  $donnees
     */
    private function pdf(array $donnees, ?string $numero, ?string $code): string
    {
        $url = $code === null ? null : config('pssfp.candidature_app_url').'/verifier/'.$code;
        $pdf = Pdf::loadView('pdf.lmd.releve-historique', [
            'releve' => $donnees['releve'], 'numero' => $numero ?? '(aperçu)', 'code' => $code, 'url' => $url,
            'qr' => $url === null ? null : 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(110)->margin(0)->generate($url)),
            'edite_le' => now('Africa/Douala'),
        ])->setPaper('a4', 'portrait');
        if ($code === null) {
            $pdf->render();
            Filigrane::apercu($pdf->getDomPDF());
        }

        return $pdf->output();
    }
}
