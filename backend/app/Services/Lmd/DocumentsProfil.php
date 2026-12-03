<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Models\DocumentDelivre;
use App\Models\User;
use App\Services\Acma\DocumentsHistoriques;
use App\Support\Journaux;
use App\Support\Pdf\Filigrane;
use App\Support\Profil\Diplome;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Profil;
use App\Support\Profil\Tranche;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Profils académiques délivrés (spec du profil académique, étape 4) : synthétique (PS-) et détaillé (PD-), scellés comme
 * les relevés. Seules les décisions de jury définitives y figurent ; jamais le rang (P6). Un profil en vigueur aux
 * mêmes données est rendu tel quel ; des données nouvelles donnent une nouvelle édition, qui révoque la précédente
 * (« remplacée par… ») : une seule édition en vigueur par type et par titulaire, la base y veille.
 */
final class DocumentsProfil
{
    public const PERMISSION = PermissionsLmd::RELEVES_PROFILS;

    public function __construct(
        private readonly ProfilAcademique $profils,
        private readonly SceauDocuments $sceau,
        private readonly DocumentsOfficiels $officiels,
    ) {}

    /** Motif pour lequel le profil ne peut pas être délivré, ou null. */
    public function indisponibilite(Auditeur|AcmaDossier $titulaire): ?string
    {
        try {
            $this->donnees($titulaire);

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Profil en vigueur aux mêmes données, sinon nouvelle édition.
     *
     * @throws AuthorizationException sans la permission
     * @throws InvalidArgumentException préalable manquant (motif lisible)
     */
    public function obtenir(string $type, Auditeur|AcmaDossier $titulaire, User $auteur): DocumentDelivre
    {
        if (! in_array($type, DocumentDelivre::PROFILS, true)) {
            throw new InvalidArgumentException('Type de profil inconnu.');
        }
        if (! $auteur->can(self::PERMISSION)) {
            throw new AuthorizationException('Geste réservé : permission '.self::PERMISSION.' requise.');
        }
        // Un dossier d'archive lié délivre le profil de son auditeur (les deux sources).
        if ($titulaire instanceof AcmaDossier && $titulaire->auditeur !== null) {
            $titulaire = $titulaire->auditeur;
        }

        return DB::transaction(function () use ($type, $titulaire, $auteur): DocumentDelivre {
            $cle = $titulaire instanceof Auditeur ? 'a'.$titulaire->id : 'd'.$titulaire->id;
            DB::select('SELECT pg_advisory_xact_lock(?)', [crc32('profil_'.$type.'_'.$cle)]);
            $donnees = $this->donnees($titulaire);
            $empreinte = hash('sha256', json_encode($donnees, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $proprietaire = $titulaire instanceof Auditeur ? ['auditeur_id' => $titulaire->id] : ['acma_dossier_id' => $titulaire->id];
            // Éditions en vigueur, y compris celle délivrée à un dossier d'archive avant son lien avec l'auditeur.
            $enVigueur = DocumentDelivre::query()->where('type', $type)->whereNull('revoque_at')
                ->where(fn ($q) => $titulaire instanceof Auditeur
                    ? $q->where('auditeur_id', $titulaire->id)->orWhereIn('acma_dossier_id', AcmaDossier::query()->where('auditeur_id', $titulaire->id)->select('id'))
                    : $q->where('acma_dossier_id', $titulaire->id))
                ->lockForUpdate()->get();
            $identique = $enVigueur->firstWhere('empreinte_donnees', $empreinte);
            if ($identique !== null) {
                return $identique;
            }

            $annee = (int) now('Africa/Douala')->format('Y');
            $numero = $this->sceau->numero(DocumentDelivre::PREFIXES[$type], $annee, 'document_'.$type.'_'.$annee);
            $code = $this->sceau->code();
            $fichier = $this->sceau->conserver($this->pdf($type, $donnees, $numero, $code), 'Le profil n\'a pas pu être enregistré : réessayez dans quelques minutes.');
            // Les données ont changé : l'édition précédente est remplacée, elle reste vérifiable comme révoquée.
            foreach ($enVigueur as $ancienne) {
                $this->officiels->revoquer($ancienne, 'Remplacée par l\'édition '.$numero.' (données mises à jour).', null);
            }
            $document = DocumentDelivre::query()->create([
                'type' => $type, 'numero' => $numero, 'code_verification' => $code, ...$proprietaire,
                'titulaire' => mb_substr($donnees['identite']['nom'], 0, 255), 'chemin' => $fichier['chemin'], 'sha256' => $fichier['sha256'],
                'empreinte_donnees' => $empreinte, 'delivre_par' => $auteur->id,
            ]);
            $journal = $titulaire instanceof Auditeur ? activity('lmd')->performedOn($titulaire) : activity(Journaux::ARCHIVES);
            $journal->causedBy($auteur)->event('document_delivre')
                ->withProperties(['type' => $type, 'numero' => $numero, 'dossier' => $titulaire instanceof AcmaDossier ? $titulaire->uuid : null])
                ->log('Profil académique délivré');

            return $document;
        });
    }

    /**
     * Aperçu du profil, sans valeur : mêmes droits et mêmes contrôles que la délivrance, sauf le gel de l'archive.
     * Filigrane, ni numéro ni code ; rien n'est conservé ni révoqué.
     *
     * @throws AuthorizationException sans la permission
     * @throws InvalidArgumentException préalable manquant (motif lisible)
     */
    public function apercu(string $type, Auditeur|AcmaDossier $titulaire, User $auteur): string
    {
        if (! in_array($type, DocumentDelivre::PROFILS, true)) {
            throw new InvalidArgumentException('Type de profil inconnu.');
        }
        if (! $auteur->can(self::PERMISSION)) {
            throw new AuthorizationException('Geste réservé : permission '.self::PERMISSION.' requise.');
        }
        // Comme la délivrance : un dossier d'archive lié est celui de son auditeur, journal compris.
        if ($titulaire instanceof AcmaDossier && $titulaire->auditeur !== null) {
            $titulaire = $titulaire->auditeur;
        }
        $pdf = $this->pdf($type, $this->donnees($titulaire, true), null, null);
        $journal = $titulaire instanceof Auditeur ? activity('lmd')->performedOn($titulaire) : activity(Journaux::ARCHIVES);
        $journal->causedBy($auteur)->event('apercu_profil')
            ->withProperties(['type' => $type, 'dossier' => $titulaire instanceof AcmaDossier ? $titulaire->uuid : null])
            ->log('Aperçu d\'un profil académique');

        return $pdf;
    }

    /**
     * Motifs d'indisponibilité de la délivrance et de l'aperçu (null : disponible), sur un profil déjà calculé.
     *
     * @return array{delivrance: ?string, apercu: ?string}
     */
    public function disponibilites(Auditeur|AcmaDossier $titulaire, Profil $profil): array
    {
        try {
            $this->donnees($titulaire, true, $profil);
            $apercu = null;
        } catch (InvalidArgumentException $e) {
            $apercu = $e->getMessage();
        }

        return ['delivrance' => self::attenteDuGel($profil) ?? $apercu, 'apercu' => $apercu];
    }

    /**
     * Données imprimées, préalables contrôlés. Leur empreinte décide d'une nouvelle édition.
     *
     * @return array{identite: array{nom: string, naissance: ?string, lieu: ?string, nationalite: ?string, matricule: ?string, premiere_inscription: ?string}, lignes: list<array<string, mixed>>, diplomes: list<array<string, mixed>>, pages: list<array<string, mixed>>}
     *
     * @throws InvalidArgumentException
     */
    public function donnees(Auditeur|AcmaDossier $titulaire, bool $apercu = false, ?Profil $profil = null): array
    {
        if ($titulaire instanceof AcmaDossier && $titulaire->auditeur !== null) {
            $titulaire = $titulaire->auditeur;
        }
        $profil ??= $titulaire instanceof Auditeur ? $this->profils->pourAuditeur($titulaire) : $this->profils->pourDossierArchive($titulaire);
        $this->verifier($profil, $apercu);
        $identite = $profil->identite;
        if ($titulaire instanceof Auditeur) {
            if ($identite['naissance'] === null) {
                throw new InvalidArgumentException('Date de naissance absente du dossier : complétez-la avant de délivrer le profil.');
            }
            if (in_array($titulaire->statut, Auditeur::STATUTS_SORTIS, true)) {
                throw new InvalidArgumentException('Aucun document n\'est délivré à un auditeur sorti de la formation (abandon ou exclusion).');
            }
            $this->enRegle($titulaire);
        } else {
            [$identite['naissance'], $identite['lieu']] = DocumentsHistoriques::naissance($titulaire->loadMissing('complements'));
        }

        $definitives = array_values(array_filter($profil->tranches, fn (Tranche $t): bool => $t->definitive()));

        return [
            'identite' => $identite,
            'lignes' => array_map(fn (Tranche $t): array => $t->definitive() ? [
                'annee' => $t->annee, 'niveau' => self::niveau($t), 'moyenne' => $t->moyenne, 'mgp' => $t->mgp,
                'credits' => $t->creditsAcquis, 'mention' => $t->mention, 'decision' => $t->decisionLibelle,
                'source' => $t->source === Tranche::PLATEFORME ? 'Plateforme' : 'Archives ACMA',
            ] : [
                // Année en cours ou délibération non publiée : rien de provisoire n'est imprimé (R6).
                'annee' => $t->annee, 'niveau' => self::niveau($t), 'moyenne' => null, 'mgp' => null, 'credits' => null,
                'mention' => null, 'decision' => 'En cours', 'source' => 'Plateforme',
            ], $profil->tranches),
            'diplomes' => array_map(fn (Diplome $d): array => [
                'libelle' => $d->niveau === 'M1' ? 'Master 1 · Tronc commun' : 'Master 2 · '.($d->optionLibelle ?? $d->option ?? 'option inconnue'),
                'capitalises' => $d->creditsCapitalises, 'requis' => $d->creditsRequis, 'des_ues' => $d->creditsDesUes,
                'moyenne_cycle' => $profil->moyennesCycle[$d->cle] ?? null,
                'decision' => $d->derniereDecision()?->decisionLibelle,
            ], self::diplomesDecides($profil)),
            'pages' => array_map(fn (Tranche $t): array => PresentationReleve::depuisTranche($identite, $t), $definitives),
        ];
    }

    /** @throws InvalidArgumentException */
    private function verifier(Profil $profil, bool $apercu = false): void
    {
        $attente = $apercu ? null : self::attenteDuGel($profil);
        if ($attente !== null) {
            throw new InvalidArgumentException($attente);
        }
        foreach (self::tranchesArchive($profil) as $t) {
            if (! $t->definitive()) {
                $double = array_filter($t->signalements, fn (string $m): bool => str_contains($m, 'en double')) !== [];
                throw new InvalidArgumentException('L\'année '.$t->annee.' ('.self::niveau($t).') '.($double
                    ? 'figure dans deux fiches d\'archive : arbitrez le rapprochement avant de délivrer le profil.'
                    : 'n\'a pas de décision dans l\'archive : transcrivez celle du PV signé depuis la fiche d\'archive.'));
            }
            if (array_filter($t->ues, fn (LigneUe $u): bool => $u->mode === LigneUe::CONFLIT) !== []) {
                throw new InvalidArgumentException('Des notes de '.$t->annee.' sont en conflit (fiches fusionnées) : retenez une note par UE depuis la fiche d\'archive.');
            }
        }
        if (array_filter($profil->tranches, fn (Tranche $t): bool => $t->definitive()) === []) {
            throw new InvalidArgumentException('Aucune année décidée par un jury : il n\'y a pas encore de profil à délivrer.');
        }
    }

    /** Motif d'attente du gel : seul un profil qui a des années d'archive l'attend. */
    private static function attenteDuGel(Profil $profil): ?string
    {
        return self::tranchesArchive($profil) !== [] && DB::table('acma_reprises')->where('statut', 'gelee')->doesntExist()
            ? 'L\'archive ACMA n\'est pas encore gelée : le profil se délivre après la reprise finale.' : null;
    }

    /** @return array<int, Tranche> */
    private static function tranchesArchive(Profil $profil): array
    {
        return array_filter($profil->tranches, fn (Tranche $t): bool => $t->source === Tranche::ACMA);
    }

    /** R6 du lot 15e : un auditeur non en règle n'a pas ses documents, sauf levée de restriction. */
    private function enRegle(Auditeur $auditeur): void
    {
        $inscription = $auditeur->inscriptionCourante()->first();
        if ($inscription !== null && ! $this->officiels->enRegle($inscription)) {
            throw new InvalidArgumentException('Une échéance des frais de scolarité de cet auditeur est en retard : le profil est retenu, sauf levée de la restriction depuis sa fiche.');
        }
    }

    /** @return list<Diplome> les diplômes qui ont au moins une décision de jury */
    private static function diplomesDecides(Profil $profil): array
    {
        return array_values(array_filter($profil->diplomes, fn (Diplome $d): bool => $d->derniereDecision() !== null));
    }

    private static function niveau(Tranche $t): string
    {
        return $t->niveau.($t->optionLibelle ? ' · '.$t->optionLibelle : '');
    }

    /**
     * Sans numéro ni code : aperçu filigrané, sans vérification possible.
     *
     * @param  array<string, mixed>  $donnees
     */
    private function pdf(string $type, array $donnees, ?string $numero, ?string $code): string
    {
        $url = $code === null ? null : config('pssfp.candidature_app_url').'/verifier/'.$code;
        $numero ??= '(aperçu)';
        $pdf = Pdf::loadView($type === DocumentDelivre::PROFIL_DETAILLE ? 'pdf.lmd.profil-detaille' : 'pdf.lmd.profil-synthetique', [
            'profil' => $donnees, 'numero' => $numero, 'code' => $code, 'url' => $url,
            'qr' => $url === null ? null : 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(110)->margin(0)->generate($url)),
            'edite_le' => CarbonImmutable::now('Africa/Douala'),
        ])->setPaper('a4', 'portrait');
        $pdf->render();
        if ($type === DocumentDelivre::PROFIL_DETAILLE) {
            $dompdf = $pdf->getDomPDF();
            $canvas = $dompdf->getCanvas();
            $police = $dompdf->getFontMetrics()->getFont('Source Sans 3', 'normal') ?: $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
            $canvas->page_text($canvas->get_width() - 150, $canvas->get_height() - 28, $numero.' · page {PAGE_NUM} / {PAGE_COUNT}', $police, 7, [0.37, 0.37, 0.37]);
        }

        if ($code === null) {
            Filigrane::apercu($pdf->getDomPDF());
        }

        return $pdf->output();
    }
}
