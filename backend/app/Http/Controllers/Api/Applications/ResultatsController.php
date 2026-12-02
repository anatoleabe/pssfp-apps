<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Applications;

use App\Http\Controllers\Controller;
use App\Models\Auditeur;
use App\Models\Deliberation;
use App\Models\DocumentDelivre;
use App\Models\Requete;
use App\Models\ResultatAnnuel;
use App\Services\Lmd\DemandesOfficielles;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\NumerotationSemestres;
use App\Services\Lmd\ResultatsAuditeur;
use App\Services\Scolarite\DossierAuditeurConnecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * « Mes résultats » et documents officiels de l'auditeur connecté (spec module 4, lot 7).
 * Propriété stricte : l'auditeur est toujours celui du jeton ; seuls les résultats
 * publiés et non rectifiés sont servis.
 */
final class ResultatsController extends Controller
{
    private const SANS_CACHE = ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache'];

    public function __construct(
        private readonly DossierAuditeurConnecte $dossiers,
        private readonly ResultatsAuditeur $resultats,
        private readonly DocumentsOfficiels $documents,
        private readonly DemandesOfficielles $demandes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $auditeur = $this->auditeur($request);
        if ($auditeur === null) {
            return $this->absent();
        }

        // Spec lot 25 : le certificat est délivré par la scolarité ; l'auditeur ne retrouve que celui qui l'a été.
        $certificat = $this->documents->certificatDelivre($auditeur) === null ? self::CERTIFICAT_SUR_DEMANDE : null;

        $etats = collect($this->demandes->demandables($auditeur))->where('type', Requete::RELEVE)->pluck('etat', 'reference');

        return response()->json(['data' => [
            'resultats' => $this->resultats->publies($auditeur)->map(fn (ResultatAnnuel $r): array => [
                'deliberation' => $r->deliberation->uuid,
                'annee_academique' => $r->deliberation->annee_academique,
                'niveau' => $r->inscriptionAnnuelle->niveau,
                'parcours' => $r->inscriptionAnnuelle->parcours?->libelle,
                'session' => $r->deliberation->session,
                // Délibération de semestre (lot 17a) : numéro affiché selon la promotion, null pour l'année.
                'semestre' => $r->deliberation->semestre === null ? null
                    : NumerotationSemestres::numero($r->deliberation->semestre, NumerotationSemestres::promotionDeAuditeur($auditeur)),
                'publie_le' => $r->deliberation->publiee_at?->timezone('Africa/Douala')->toDateString(),
                'requetes_jusqu_au' => $r->deliberation->requetes_jusqu_au?->toDateString(),
                'decision' => $r->decision,
                'credits' => $r->credits_acquis,
                'moyenne' => $r->moyenne === null ? null : (float) $r->moyenne,
                'mgp' => $r->mgp === null ? null : (float) $r->mgp,
                'mention' => $r->mention,
                'ues' => $this->resultats->ues($r),
                // Publié et en règle : le portail propose la demande, ou dit qu'elle est en cours.
                'releve_demande' => $this->documents->indisponibilite(DocumentDelivre::RELEVE, $auditeur, $r->deliberation) === null
                    ? ($etats[$r->deliberation->uuid] ?? null) : null,
                'documents' => [
                    'releve_notes' => $this->documents->indisponibilite(DocumentDelivre::RELEVE, $auditeur, $r->deliberation)
                        ?? ($this->demandes->releveAutorise($auditeur, $r->deliberation) === null ? self::RELEVE_SUR_DEMANDE : null),
                    'attestation_reussite' => $this->documents->indisponibilite(DocumentDelivre::ATTESTATION, $auditeur, $r->deliberation),
                ],
            ])->values()->all(),
            'certificat_scolarite' => $certificat,
        ]], Response::HTTP_OK, self::SANS_CACHE);
    }

    /** P5 : le relevé se demande, l'administration l'autorise ; il n'est plus délivré au premier téléchargement. */
    private const RELEVE_SUR_DEMANDE = 'Le relevé de notes se demande dans « Mes requêtes » : il apparaîtra ici après autorisation.';

    /** PDF d'un document officiel : délivré à la première demande, puis toujours le même fichier. */
    private const CERTIFICAT_SUR_DEMANDE = 'Le certificat de scolarité est délivré par la scolarité : faites-en la demande, il apparaîtra ici.';

    public function document(Request $request, string $type): HttpResponse|JsonResponse
    {
        $auditeur = $this->auditeur($request);
        if ($auditeur === null) {
            return $this->absent();
        }
        $d = $type === DocumentDelivre::CERTIFICAT ? null
            : Deliberation::query()->where('uuid', (string) $request->query('deliberation'))->first();

        try {
            $document = match ($type) {
                DocumentDelivre::CERTIFICAT => $this->documents->certificatDelivre($auditeur) ?? throw new InvalidArgumentException(self::CERTIFICAT_SUR_DEMANDE),
                DocumentDelivre::RELEVE => $this->releve($auditeur, $d),
                default => $this->documents->obtenir($type, $auditeur, $d),
            };
            $pdf = $this->documents->contenu($document);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'document_indisponible'], Response::HTTP_CONFLICT, self::SANS_CACHE);
        }

        return response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.mb_strtolower($document->numero).'.pdf"',
        ] + self::SANS_CACHE);
    }

    /** Relevé autorisé et encore en vigueur, aux mêmes conditions que sa délivrance. */
    private function releve(Auditeur $auditeur, ?Deliberation $d): DocumentDelivre
    {
        $motif = $this->documents->indisponibilite(DocumentDelivre::RELEVE, $auditeur, $d);
        $requete = $motif === null && $d !== null ? $this->demandes->releveAutorise($auditeur, $d) : null;
        if ($requete === null) {
            throw new InvalidArgumentException($motif ?? self::RELEVE_SUR_DEMANDE);
        }

        return $this->demandes->document($requete);
    }

    private function auditeur(Request $request): ?Auditeur
    {
        return $this->dossiers->pour($request->user())?->auditeur;
    }

    private function absent(): JsonResponse
    {
        return response()->json(['message' => 'Aucune scolarité ouverte pour ce compte.', 'code' => 'auditeur_missing'], Response::HTTP_NOT_FOUND);
    }
}
