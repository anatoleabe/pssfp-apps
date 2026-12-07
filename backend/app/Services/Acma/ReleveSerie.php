<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Jobs\AssemblerLiasseReleves;
use App\Jobs\ProduireLotReleves;
use App\Models\AcmaInscription;
use App\Models\AcmaLiasseReleves;
use App\Models\DocumentDelivre;
use App\Models\User;
use App\Services\Lmd\DocumentsOfficiels;
use App\Support\CandidatureObjectStorage;
use App\Support\Journaux;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Throwable;

/**
 * Relevés d'une année et d'un niveau, en série (lot 15e, §5.5 ; R4, R7). Chaque inscription reçoit son relevé scellé
 * (ou garde celui déjà délivré) ; la liasse les réunit, dans l'ordre alphabétique, derrière une page de garde.
 *
 * La production tourne en file d'attente, par lots rejouables : un résultat déjà noté n'est jamais réécrit, et
 * `DocumentsHistoriques::obtenir()` rend le relevé déjà délivré sans nouveau numéro. Seul un préalable manquant est un
 * refus ; une panne passagère fait reprendre la tâche.
 */
final class ReleveSerie
{
    public const TAILLE_LOT = 25;

    public const NIVEAUX = ['M1', 'M2'];

    public const DOSSIER = 'liasses-releves';

    public const DELIVRE = 'delivre';

    public const REUTILISE = 'reutilise';

    public const REFUSE = 'refuse';

    /** Sans activité depuis ce délai, une liasse « en cours » est tenue pour perdue (file vidée, envoi raté). */
    public const INACTIVITE_MINUTES = 30;

    /** Page de garde imprimée : jamais la situation financière d'un auditeur en face de son matricule. */
    public const MOTIF_RETENU = 'Relevé retenu : situation administrative à régulariser (voir la fiche).';

    public const MOTIF_TECHNIQUE = 'Erreur technique : relevé non produit (voir « Erreurs techniques »). Relancez la série.';

    public const MOTIF_ILLISIBLE = 'Relevé délivré mais illisible dans le stockage. Relancez la série.';

    public const MOTIF_REVOQUE = 'Relevé révoqué depuis sa délivrance. Relancez la série.';

    public function __construct(private readonly DocumentsHistoriques $releves, private readonly DocumentsOfficiels $officiels) {}

    /** @return array<string, string> années de l'archive, la plus récente d'abord */
    public static function annees(): array
    {
        return AcmaInscription::query()->whereNull('retire_de_la_source_at')->distinct()->orderByDesc('annee')
            ->pluck('annee')->mapWithKeys(fn (string $a): array => [$a => $a])->all();
    }

    /**
     * Inscriptions vivantes de l'année et du niveau, par ordre alphabétique du nom. Le tri se fait ici, sans les accents :
     * la base de production trie en `C.UTF-8`, où « É » passerait après « Z ».
     *
     * @return Collection<int, AcmaInscription>
     */
    public function inscriptions(string $annee, string $niveau): Collection
    {
        return AcmaInscription::query()->select('acma_inscriptions.*')
            ->join('acma_dossiers', 'acma_dossiers.id', '=', 'acma_inscriptions.dossier_id')
            ->where('acma_inscriptions.annee', $annee)->where('acma_inscriptions.niveau', $niveau)
            ->whereNull('acma_inscriptions.retire_de_la_source_at')->whereNull('acma_dossiers.retire_de_la_source_at')
            ->with('dossier:id,matricule,nom_complet')->get()
            ->sortBy([
                fn (AcmaInscription $a, AcmaInscription $b): int => strcmp(self::cleTri($a), self::cleTri($b)),
                fn (AcmaInscription $a, AcmaInscription $b): int => strcmp((string) $a->dossier?->matricule, (string) $b->dossier?->matricule),
                fn (AcmaInscription $a, AcmaInscription $b): int => $a->id <=> $b->id,
            ])->values();
    }

    /**
     * Ce que donnerait la série : relevés possibles, refusés par motif.
     *
     * @return array{total: int, possibles: int, refus: array<string, int>}
     *
     * @throws AuthorizationException
     */
    public function apercu(string $annee, string $niveau, User $auteur): array
    {
        $this->autoriser($auteur);
        $refus = [];
        $inscriptions = $this->inscriptions($annee, $niveau);
        foreach ($inscriptions as $inscription) {
            $motif = $this->releves->indisponibilite($inscription);
            if ($motif !== null) {
                $refus[$motif] = ($refus[$motif] ?? 0) + 1;
            }
        }
        arsort($refus);

        return ['total' => $inscriptions->count(), 'possibles' => $inscriptions->count() - array_sum($refus), 'refus' => $refus];
    }

    /**
     * Crée la liasse et lance sa production : lots de 25 relevés au plus, puis l'assemblage.
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException rien à produire, ou une liasse de la même année déjà en cours
     */
    public function lancer(string $annee, string $niveau, User $auteur): AcmaLiasseReleves
    {
        $this->autoriser($auteur);
        if (! in_array($niveau, self::NIVEAUX, true)) {
            throw new InvalidArgumentException('Niveau inconnu : '.$niveau.'.');
        }
        $ids = $this->inscriptions($annee, $niveau)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            throw new InvalidArgumentException('Aucune inscription '.$niveau.' en '.$annee.' dans l\'archive.');
        }
        // Une liasse restée « en cours » sans activité (file vidée, tâche perdue) ne bloque pas une nouvelle demande.
        AcmaLiasseReleves::query()->where('auteur_id', $auteur->id)->where('annee', $annee)->where('niveau', $niveau)
            ->whereIn('statut', [AcmaLiasseReleves::EN_ATTENTE, AcmaLiasseReleves::EN_COURS])
            ->where('updated_at', '<', now()->subMinutes(self::INACTIVITE_MINUTES))
            ->update(['statut' => AcmaLiasseReleves::ECHEC, 'termine_at' => now()]);
        try {
            // Point de sauvegarde : le refus de l'index unique n'annule pas la transaction de l'appelant.
            $liasse = DB::transaction(fn (): AcmaLiasseReleves => AcmaLiasseReleves::query()->create([
                'uuid' => (string) Str::uuid(), 'auteur_id' => $auteur->id, 'annee' => $annee, 'niveau' => $niveau,
                'statut' => AcmaLiasseReleves::EN_ATTENTE, 'inscriptions' => $ids, 'expire_at' => now()->addDays(AcmaLiasseReleves::DUREE_JOURS),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('Une liasse '.$niveau.' '.$annee.' est déjà en cours : attendez qu\'elle soit prête.');
        }
        $taches = array_map(fn (array $lot): ProduireLotReleves => new ProduireLotReleves($liasse->id, $lot), array_chunk($ids, self::TAILLE_LOT));
        try {
            Bus::chain([...$taches, new AssemblerLiasseReleves($liasse->id)])->dispatch();
        } catch (Throwable $e) {
            $this->echouer($liasse->id);

            throw $e;
        }

        return $liasse;
    }

    /**
     * Délivre (ou reprend) le relevé de chaque inscription du lot ; un résultat déjà noté n'est pas refait.
     *
     * @param  list<int>  $ids
     */
    public function traiterLot(AcmaLiasseReleves $liasse, array $ids): void
    {
        AcmaLiasseReleves::query()->whereKey($liasse->id)->where('statut', AcmaLiasseReleves::EN_ATTENTE)
            ->update(['statut' => AcmaLiasseReleves::EN_COURS, 'updated_at' => now()]);
        $auteur = $liasse->auteur()->firstOrFail();
        $dejaNotes = $liasse->fresh()?->resultats ?? [];
        foreach ($ids as $id) {
            if (isset($dejaNotes[(string) $id])) {
                continue;
            }
            $this->noter($liasse, (int) $id, $this->produire($liasse, (int) $id, $auteur));
        }
    }

    /** Page de garde et relevés scellés, dans l'ordre de la liasse ; journal sans nom. */
    public function assembler(AcmaLiasseReleves $liasse): void
    {
        $liasse->refresh();
        $bilan = $this->bilan($liasse);
        // Un relevé illisible (stockage, empreinte) rejoint les refusés au lieu de faire échouer toute la liasse.
        $documents = [];
        foreach ($bilan['documents'] as $i => $document) {
            try {
                $this->officiels->contenu($document);
                $documents[] = $document;
            } catch (Throwable $e) {
                report($e);
                $bilan['refuses'][] = ['matricule' => $bilan['matricules'][$i], 'motif' => self::MOTIF_ILLISIBLE];
                $bilan['nombres'][$bilan['resultats'][$i] === self::DELIVRE ? 'nb_delivres' : 'nb_reutilises']--;
                $bilan['nombres']['nb_refuses']++;
            }
        }
        $chemin = self::DOSSIER.'/'.$liasse->uuid.'.pdf';
        $pdf = $this->fusionner($this->garde($liasse, $bilan['nombres'], $bilan['refuses'], $bilan['a_verifier']), $documents);
        if (! Storage::disk(CandidatureObjectStorage::DISK)->put($chemin, $pdf)) {
            throw new InvalidArgumentException('La liasse n\'a pas pu être enregistrée.');
        }
        $nombres = $bilan['nombres'];
        $liasse->forceFill([...$nombres, 'chemin' => $chemin, 'statut' => AcmaLiasseReleves::PRETE, 'termine_at' => now()])->save();
        activity(Journaux::ARCHIVES)->causedBy($liasse->auteur)->event('liasse_releves')
            ->withProperties(['annee' => $liasse->annee, 'niveau' => $liasse->niveau, 'delivres' => $nombres['nb_delivres'],
                'reutilises' => $nombres['nb_reutilises'], 'refuses' => $nombres['nb_refuses']])
            ->log('Relevés d\'une année produits en série d\'après l\'archive ACMA');
    }

    /**
     * Ce que porte la liasse, dans son ordre : relevés en vigueur, refusés (matricule et motif), « admis sans toutes les
     * UE » à vérifier (R7, matricule seul), et les nombres, comptés sur ce qui est réellement imprimé.
     *
     * @return array{nombres: array{nb_delivres: int, nb_reutilises: int, nb_refuses: int}, refuses: list<array{matricule: string, motif: string}>, a_verifier: list<string>, documents: list<DocumentDelivre>, matricules: list<string>, resultats: list<string>}
     */
    public function bilan(AcmaLiasseReleves $liasse): array
    {
        $resultats = $liasse->resultats;
        $inscriptions = AcmaInscription::query()->with('dossier:id,matricule')->whereKey($liasse->inscriptions)->get()->keyBy('id');
        $releves = DocumentDelivre::query()->where('type', DocumentDelivre::RELEVE_HISTORIQUE)->whereNull('revoque_at')
            ->whereIn('acma_inscription_id', $liasse->inscriptions)->get()->keyBy('acma_inscription_id');
        $bilan = ['nombres' => ['nb_delivres' => 0, 'nb_reutilises' => 0, 'nb_refuses' => 0], 'refuses' => [], 'a_verifier' => [],
            'documents' => [], 'matricules' => [], 'resultats' => []];
        foreach ($liasse->inscriptions as $id) {
            $inscription = $inscriptions->get($id);
            $resultat = $resultats[(string) $id] ?? ['r' => self::REFUSE, 'm' => 'Non traitée.'];
            $matricule = (string) ($inscription?->dossier?->matricule ?? '—');
            $document = $inscription === null || $resultat['r'] === self::REFUSE ? null : $releves->get($id);
            if ($document === null) {
                $bilan['refuses'][] = ['matricule' => $matricule, 'motif' => $resultat['m'] ?? self::MOTIF_REVOQUE];
                $bilan['nombres']['nb_refuses']++;

                continue;
            }
            $bilan['documents'][] = $document;
            $bilan['matricules'][] = $matricule;
            $bilan['resultats'][] = $resultat['r'];
            $bilan['nombres'][$resultat['r'] === self::DELIVRE ? 'nb_delivres' : 'nb_reutilises']++;
            if (in_array('admis_sans_toutes_les_ue', $inscription->signalements ?? [], true)) {
                $bilan['a_verifier'][] = $matricule;
            }
        }

        return $bilan;
    }

    public function echouer(int $liasseId): void
    {
        AcmaLiasseReleves::query()->whereKey($liasseId)->whereIn('statut', [AcmaLiasseReleves::EN_ATTENTE, AcmaLiasseReleves::EN_COURS])
            ->update(['statut' => AcmaLiasseReleves::ECHEC, 'termine_at' => now()]);
    }

    /**
     * Flux du fichier, pour un envoi par morceaux : une liasse de 300 relevés pèse une trentaine de Mo. Chaque
     * téléchargement est journalisé (année et niveau, sans nom) : la liasse porte les données de centaines de personnes.
     *
     * @return resource
     *
     * @throws AuthorizationException ni auteur, ni droit, ni prête, ou expirée
     * @throws InvalidArgumentException fichier illisible
     */
    public function flux(AcmaLiasseReleves $liasse, ?User $user)
    {
        if ($user === null || ! $liasse->telechargeablePar($user)) {
            throw new AuthorizationException('Cette liasse n\'est pas disponible.');
        }
        try {
            $flux = Storage::disk(CandidatureObjectStorage::DISK)->readStream((string) $liasse->chemin);
        } catch (Throwable $e) {
            report($e);
            $flux = null;
        }
        if (! is_resource($flux)) {
            throw new InvalidArgumentException('La liasse est momentanément indisponible : réessayez plus tard.');
        }
        activity(Journaux::ARCHIVES)->causedBy($user)->performedOn($liasse)->event('liasse_releves_telechargee')
            ->withProperties(['annee' => $liasse->annee, 'niveau' => $liasse->niveau])->log('Liasse de relevés d\'archive téléchargée');

        return $flux;
    }

    /** @return array{r: string, m?: string} */
    private function produire(AcmaLiasseReleves $liasse, int $id, User $auteur): array
    {
        $inscription = AcmaInscription::query()->find($id);
        if ($inscription === null) {
            return ['r' => self::REFUSE, 'm' => 'Inscription introuvable.'];
        }
        try {
            $document = $this->releves->obtenir($inscription, $auteur);
        } catch (AuthorizationException $e) {
            return ['r' => self::REFUSE, 'm' => $e->getMessage()];
        } catch (InvalidArgumentException $e) {
            // Préalables remplis : l'échec est passager (stockage indisponible), la tâche est reprise.
            if ($this->releves->indisponibilite($inscription) === null) {
                throw $e;
            }

            return ['r' => self::REFUSE, 'm' => $e->getMessage() === DocumentsHistoriques::MOTIF_IMPAYE ? self::MOTIF_RETENU : $e->getMessage()];
        } catch (QueryException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Anomalie propre à ce dossier : elle ne bloque pas toute la série.
            report($e);

            return ['r' => self::REFUSE, 'm' => self::MOTIF_TECHNIQUE];
        }

        // Délivré par cette liasse, même si la tâche a été reprise après sa délivrance.
        return ['r' => $document->created_at->greaterThanOrEqualTo($liasse->created_at) && $document->delivre_par === $auteur->id
            ? self::DELIVRE : self::REUTILISE];
    }

    /** @param  array{r: string, m?: string}  $resultat */
    private function noter(AcmaLiasseReleves $liasse, int $id, array $resultat): void
    {
        // SQL brut, ADR-0011 (opérateurs jsonb) : le résultat déjà noté l'emporte (à droite de ||), une tâche rejouée ne
        // le réécrit pas ; requête paramétrée.
        DB::update('UPDATE acma_liasses_releves SET resultats = jsonb_build_object(?::text, ?::jsonb) || resultats, updated_at = now() WHERE id = ?',
            [(string) $id, json_encode($resultat, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $liasse->id]);
    }

    /**
     * @param  array{nb_delivres: int, nb_reutilises: int, nb_refuses: int}  $nombres
     * @param  list<array{matricule: string, motif: string}>  $refuses
     * @param  list<string>  $aVerifier
     */
    private function garde(AcmaLiasseReleves $liasse, array $nombres, array $refuses, array $aVerifier): string
    {
        return Pdf::loadView('pdf.acma.liasse-garde', [
            'liasse' => $liasse, 'nombres' => $nombres, 'refuses' => $refuses, 'a_verifier' => $aVerifier, 'edite_le' => now('Africa/Douala'),
        ])->setPaper('a4', 'portrait')->output();
    }

    /**
     * FPDI garde chaque source jusqu'à l'écriture finale : la mémoire croît avec la liasse (184 Mo au plus pour 292
     * relevés à l'essai du 07/12/2026). La tâche tourne en ligne de commande, sans limite de mémoire en production.
     *
     * @param  list<DocumentDelivre>  $documents  fichiers scellés eux-mêmes : la liasse imprime ce que vérifie le QR code
     */
    private function fusionner(string $garde, array $documents): string
    {
        $fpdi = new Fpdi;
        $this->ajouterPages($fpdi, $garde);
        foreach ($documents as $document) {
            $this->ajouterPages($fpdi, $this->officiels->contenu($document));
        }

        return $fpdi->Output('S');
    }

    private function ajouterPages(Fpdi $fpdi, string $pdf): void
    {
        $pages = $fpdi->setSourceFile(StreamReader::createByString($pdf));
        for ($page = 1; $page <= $pages; $page++) {
            $gabarit = $fpdi->importPage($page);
            $taille = $fpdi->getTemplateSize($gabarit);
            $fpdi->AddPage($taille['orientation'], [$taille['width'], $taille['height']]);
            $fpdi->useTemplate($gabarit);
        }
    }

    private static function cleTri(AcmaInscription $inscription): string
    {
        return mb_strtoupper(Str::ascii((string) $inscription->dossier?->nom_complet));
    }

    private function autoriser(User $auteur): void
    {
        if (! $auteur->can(DocumentsHistoriques::PERMISSION)) {
            throw new AuthorizationException('Geste réservé : permission '.DocumentsHistoriques::PERMISSION.' requise.');
        }
    }
}
