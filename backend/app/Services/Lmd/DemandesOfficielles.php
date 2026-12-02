<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\AcmaInscription;
use App\Models\Auditeur;
use App\Models\Deliberation;
use App\Models\DocumentDelivre;
use App\Models\Requete;
use App\Models\ResultatAnnuel;
use App\Models\User;
use App\Services\Acma\DocumentsHistoriques;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Relevés et profils demandés par l'auditeur (spec du profil académique, étape 5 ; P2, P5). La demande attend
 * l'autorisation du titulaire de `lmd.releves_profils_delivrer`, qui délivre le document par les services existants
 * et leurs contrôles. Le document se télécharge ensuite par la requête, jamais autrement.
 */
final class DemandesOfficielles
{
    /** À partir de cette année, les résultats viennent de la plateforme (R1) : jamais de l'archive. */
    private const PREMIERE_ANNEE_PLATEFORME = '2026-2027';

    private const SORTI = 'Aucun document n\'est délivré à un auditeur sorti de la formation (abandon ou exclusion).';

    public function __construct(
        private readonly ResultatsAuditeur $resultats,
        private readonly DocumentsOfficiels $officiels,
        private readonly DocumentsHistoriques $historiques,
        private readonly DocumentsProfil $profils,
    ) {}

    /**
     * Documents que l'auditeur peut demander, et où en est chacun : `demandable`, `en_cours` ou `disponible`.
     *
     * @return list<array{type: string, reference: ?string, libelle: string, etat: string}>
     */
    public function demandables(Auditeur $auditeur): array
    {
        $resultats = $this->resultats->publies($auditeur);
        $archives = $this->archives($auditeur, $resultats);
        $requetes = Requete::query()->where('auditeur_id', $auditeur->id)->whereIn('type_document', array_keys(Requete::OFFICIELS))
            ->whereIn('statut', ['en_traitement', 'document_disponible'])->with('documentDelivre')->get();

        $documents = $resultats->map(fn (ResultatAnnuel $r): array => [
            'type' => Requete::RELEVE, 'reference' => (string) $r->deliberation->uuid, 'libelle' => $this->libelleReleve($auditeur, $r),
            'etat' => $this->etat($requetes->where('type_document', Requete::RELEVE)->where('deliberation_id', $r->deliberation_id), true),
        ])->concat($archives->map(fn (AcmaInscription $i): array => [
            'type' => Requete::RELEVE_ARCHIVE, 'reference' => (string) $i->uuid,
            'libelle' => Requete::OFFICIELS[Requete::RELEVE_ARCHIVE].' · '.$i->annee.' · '.$i->niveau.($i->niveau === 'M2' ? ' '.$i->parcours : ''),
            'etat' => $this->etat($requetes->where('type_document', Requete::RELEVE_ARCHIVE)->where('acma_inscription_id', $i->id), true),
        ]))->values()->all();

        if ($documents === []) {
            return [];
        }
        // Un profil se redemande : de nouveaux résultats donnent une nouvelle édition.
        foreach (DocumentDelivre::PROFILS as $type) {
            $documents[] = ['type' => $type, 'reference' => null, 'libelle' => Requete::OFFICIELS[$type],
                'etat' => $this->etat($requetes->where('type_document', $type), false)];
        }

        return $documents;
    }

    /**
     * Objet de la demande, contrôlé : seulement un document que cet auditeur peut demander aujourd'hui.
     *
     * @return array{type_document: string, deliberation_id?: int, acma_inscription_id?: int}
     *
     * @throws InvalidArgumentException
     */
    public function recevabilite(Auditeur $auditeur, string $type, ?string $reference): array
    {
        if (in_array($auditeur->statut, Auditeur::STATUTS_SORTIS, true)) {
            throw new InvalidArgumentException(self::SORTI);
        }
        $demande = collect($this->demandables($auditeur))->first(fn (array $d): bool => $d['type'] === $type && $d['reference'] === $reference);
        if ($demande === null) {
            throw new InvalidArgumentException('Ce document ne peut pas être demandé.');
        }
        if ($demande['etat'] === 'en_cours') {
            throw new InvalidArgumentException('Une demande de ce document est déjà en cours.');
        }
        if ($demande['etat'] === 'disponible' && ! in_array($type, DocumentDelivre::PROFILS, true)) {
            throw new InvalidArgumentException('Ce document est déjà disponible dans vos requêtes.');
        }

        return match ($type) {
            Requete::RELEVE => ['type_document' => $type, 'deliberation_id' => (int) Deliberation::query()->where('uuid', $reference)->value('id')],
            Requete::RELEVE_ARCHIVE => ['type_document' => $type, 'acma_inscription_id' => (int) AcmaInscription::query()->where('uuid', $reference)->value('id')],
            default => ['type_document' => $type],
        };
    }

    /**
     * Autorise la demande : le document est délivré, scellé et mis à disposition de l'auditeur, en une fois.
     *
     * @throws InvalidArgumentException étape dépassée, ou préalable manquant (motif lisible) : rien n'est écrit
     */
    public function autoriser(Requete $requete, User $auteur): DocumentDelivre
    {
        abort_unless($auteur->can(PermissionsLmd::RELEVES_PROFILS), 403);

        return DB::transaction(function () use ($requete, $auteur): DocumentDelivre {
            $r = $this->enAttente($requete);
            if (in_array($r->auditeur->statut, Auditeur::STATUTS_SORTIS, true)) {
                throw new InvalidArgumentException(self::SORTI);
            }
            // Une rectification arrêtée au même moment attend : elle révoquera ce relevé, ou nous verrons la délibération rectifiée.
            if ($r->deliberation_id !== null) {
                $r->setRelation('deliberation', Deliberation::query()->lockForUpdate()->findOrFail($r->deliberation_id));
            }
            $document = match ($r->type_document) {
                Requete::RELEVE => $this->officiels->obtenir(DocumentDelivre::RELEVE, $r->auditeur, $r->deliberation, $auteur),
                Requete::RELEVE_ARCHIVE => $this->releveArchive($r, $auteur),
                default => $this->profils->obtenir((string) $r->type_document, $r->auditeur, $auteur),
            };
            $r->forceFill(['document_delivre_id' => $document->id]);
            EtapesRequete::passer($r, 'document_disponible', 'Demande autorisée : document disponible dans votre espace', 'Document '.$document->numero, $auteur);
            $requete->refresh();

            return $document;
        });
    }

    public function refuser(Requete $requete, string $motif, User $auteur): void
    {
        abort_unless($auteur->can(PermissionsLmd::RELEVES_PROFILS), 403);
        if (mb_strlen(trim($motif)) < 10) {
            throw new InvalidArgumentException('Motivez le refus (10 caractères au moins).');
        }
        DB::transaction(function () use ($requete, $motif, $auteur): void {
            $r = $this->enAttente($requete);
            $r->forceFill(['decision_motif' => mb_substr(trim($motif), 0, 1000)]);
            EtapesRequete::passer($r, 'rejetee', 'Demande refusée : '.trim($motif), null, $auteur);
            $requete->refresh();
        });
    }

    /**
     * Document délivré sur cette demande, aux mêmes conditions que la délivrance : ni révoqué, auditeur présent et en règle.
     *
     * @throws InvalidArgumentException motif lisible par l'auditeur
     */
    public function document(Requete $requete): DocumentDelivre
    {
        $document = $requete->documentDelivre;
        if ($requete->statut !== 'document_disponible' || $document === null) {
            throw new InvalidArgumentException('Ce document n\'est pas disponible.');
        }
        if ($document->estRevoque()) {
            throw new InvalidArgumentException('Ce document a été remplacé ou révoqué : faites une nouvelle demande.');
        }
        $motif = $this->motifRetenue($requete);
        if ($motif !== null) {
            throw new InvalidArgumentException($motif);
        }

        return $document;
    }

    /** Motif pour lequel le document autorisé n'est plus remis, ou null. Null aussi pour une demande non autorisée. */
    public function motifIndisponible(Requete $requete): ?string
    {
        if (! $requete->estOfficielle() || $requete->statut !== 'document_disponible') {
            return null;
        }
        try {
            $this->document($requete);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** Demande autorisée du relevé de cette délibération, au document encore en vigueur. */
    public function releveAutorise(Auditeur $auditeur, Deliberation $d): ?Requete
    {
        return Requete::query()->where('auditeur_id', $auditeur->id)->where('type_document', Requete::RELEVE)->where('deliberation_id', $d->id)
            ->where('statut', 'document_disponible')->whereHas('documentDelivre', fn ($q) => $q->whereNull('revoque_at'))
            ->with('documentDelivre')->latest('id')->first();
    }

    /** Mêmes conditions qu'à la délivrance : le relevé suit l'inscription de son année, les autres l'inscription en cours. */
    private function motifRetenue(Requete $requete): ?string
    {
        $auditeur = $requete->auditeur;
        if ($requete->type_document === Requete::RELEVE) {
            return $this->officiels->indisponibilite(DocumentDelivre::RELEVE, $auditeur, $requete->deliberation);
        }
        if (in_array($auditeur->statut, Auditeur::STATUTS_SORTIS, true)) {
            return self::SORTI;
        }
        // Un rapprochement corrigé depuis la délivrance retire à l'auditeur l'année d'un autre.
        if ($requete->type_document === Requete::RELEVE_ARCHIVE && ! $this->archiveRattachee($requete)) {
            return 'Ce document n\'est plus disponible : rapprochez-vous de la scolarité.';
        }
        $inscription = $auditeur->inscriptionCourante()->first();

        return $inscription !== null && ! $this->officiels->enRegle($inscription)
            ? 'Une échéance de vos frais de scolarité est en retard : rapprochez-vous de la scolarité.' : null;
    }

    private function archiveRattachee(Requete $requete): bool
    {
        $inscription = $requete->acmaInscription;

        return $inscription !== null && $inscription->retire_de_la_source_at === null
            && $inscription->dossier?->retire_de_la_source_at === null && $inscription->dossier?->auditeur_id === $requete->auditeur_id;
    }

    private function enAttente(Requete $requete): Requete
    {
        $r = Requete::query()->lockForUpdate()->with(['auditeur', 'deliberation', 'acmaInscription.dossier'])->findOrFail($requete->id);
        if (! $r->estOfficielle() || $r->statut !== 'en_traitement') {
            throw new InvalidArgumentException('Seule une demande de relevé ou de profil en attente s\'autorise ou se refuse.');
        }

        return $r;
    }

    private function releveArchive(Requete $r, User $auteur): DocumentDelivre
    {
        // Le rapprochement a pu être arbitré depuis le dépôt : l'année doit toujours être celle de cet auditeur.
        if (! $this->archiveRattachee($r)) {
            throw new InvalidArgumentException('Cette année d\'archive n\'est plus rattachée à cet auditeur : refusez la demande.');
        }

        return $this->historiques->obtenir($r->acmaInscription, $auteur);
    }

    /**
     * Années d'archive des dossiers liés, hors celles que la plateforme a publiées (une seule source par année, R1).
     *
     * @param  Collection<int, ResultatAnnuel>  $resultats
     * @return Collection<int, AcmaInscription>
     */
    private function archives(Auditeur $auditeur, Collection $resultats): Collection
    {
        return AcmaInscription::query()->whereNull('retire_de_la_source_at')->where('annee', '<', self::PREMIERE_ANNEE_PLATEFORME)
            ->whereNotIn('annee', $resultats->map(fn (ResultatAnnuel $r): string => $r->deliberation->annee_academique)->unique()->all())
            ->whereHas('dossier', fn ($d) => $d->where('auditeur_id', $auditeur->id)->whereNull('retire_de_la_source_at'))
            ->whereHas('resultats', fn ($q) => $q->whereNull('retire_de_la_source_at'))
            ->orderByDesc('annee')->orderBy('niveau')->orderBy('id')->get();
    }

    /** @param  Collection<int, Requete>  $requetes */
    private function etat(Collection $requetes, bool $seulEnVigueur): string
    {
        if ($requetes->contains('statut', 'en_traitement')) {
            return 'en_cours';
        }
        $enVigueur = $requetes->contains(fn (Requete $r): bool => $r->statut === 'document_disponible' && $r->documentDelivre?->estRevoque() === false);

        return $enVigueur && $seulEnVigueur ? 'disponible' : 'demandable';
    }

    private function libelleReleve(Auditeur $auditeur, ResultatAnnuel $r): string
    {
        $d = $r->deliberation;
        $semestre = $d->semestre === null ? '' : ' · semestre '.NumerotationSemestres::numero($d->semestre, NumerotationSemestres::promotionDeAuditeur($auditeur));

        return Requete::OFFICIELS[Requete::RELEVE].' · '.$d->annee_academique.' · '.$r->inscriptionAnnuelle->niveau.$semestre.' · '.$d->libelleSession();
    }
}
