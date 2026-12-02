<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Models\AcmaBareme;
use App\Models\AcmaComplement;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaPaiement;
use App\Models\AcmaRapprochement;
use App\Models\AcmaResultatUe;
use App\Models\Auditeur;
use App\Models\DocumentDelivre;
use App\Models\User;
use App\Services\Lmd\DocumentsOfficiels;
use App\Support\Journaux;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Archives ACMA (lot 15d, spec §6.3, §7.4, §7.5, §7.7) : lecture des valeurs en vigueur et seuls gestes permis sur
 * l'archive.
 *
 * - La scolarité ne modifie jamais l'archive : elle la complète (`acma_complements`, en ajout seul) d'après une pièce.
 *   Le dernier complément d'un champ l'emporte ; tous restent visibles. Ce n'est pas une délibération (décision 1).
 * - L'arbitrage du rapprochement écrit d'abord sa décision (`acma_rapprochements`, ajout seul), puis le lien, puis le
 *   journal, dans une même transaction ; la base refuse un lien sans décision qui lui corresponde.
 * - Les lignes disparues de la source (`retire_de_la_source_at`) ne comptent jamais comme vivantes.
 * - Rien n'est envoyé à personne (décision 4). Le journal ne reçoit que des uuid, jamais d'identité ni de note.
 */
final class ArchivesAcma
{
    public const CONSULTER = 'archives.consulter';

    public const COMPLETER = 'archives.completer';

    public const RAPPROCHER = 'archives.rapprocher';

    public const MOTIF_MINIMUM = 10;

    /** Valeur du complément « moyenne » quand le PV n'en porte pas. */
    public const SANS_MOYENNE = 'sans_moyenne';

    public function completerDateNaissance(AcmaDossier $dossier, string $date, string $reference, string $motif, User $auteur): AcmaComplement
    {
        $this->autoriser($auteur, self::COMPLETER);
        $jour = CarbonImmutable::createFromFormat('!Y-m-d', $date) ?: null;
        if ($jour === null || $jour->format('Y-m-d') !== $date || $jour->year < 1920 || $jour->isFuture()) {
            throw new InvalidArgumentException('Date de naissance invalide.');
        }

        return DB::transaction(fn (): AcmaComplement => $this->ajouter($dossier, null, null, 'date_naissance', $date, $reference, $motif, $auteur));
    }

    /**
     * Décision transcrite d'un PV signé, pour une inscription sans décision enregistrée (Q3, Q4). La moyenne du PV, ou
     * son absence déclarée, s'écrit toujours avec la décision : jamais une moyenne périmée à côté d'une décision nouvelle.
     */
    public function transcrireDecision(AcmaInscription $inscription, string $decision, ?string $moyenne, bool $sansMoyenne, string $reference, string $motif, User $auteur): void
    {
        $this->autoriser($auteur, self::COMPLETER);
        if ($inscription->decision !== 'non_enregistree' || $inscription->retire_de_la_source_at !== null) {
            throw new InvalidArgumentException('La décision de cette inscription est enregistrée dans ACMA : rien à transcrire.');
        }
        $valeurMoyenne = self::valeursTranscription($decision, $moyenne, $sansMoyenne);

        DB::transaction(function () use ($inscription, $decision, $valeurMoyenne, $reference, $motif, $auteur): void {
            $dossier = $inscription->dossier;
            $this->ajouter($dossier, $inscription, null, 'decision', $decision, $reference, $motif, $auteur);
            $this->ajouter($dossier, $inscription, null, 'moyenne', $valeurMoyenne, $reference, $motif, $auteur);
        });
    }

    /**
     * Décisions d'un PV signé importées d'un fichier (lot 15e, §5.3) : mêmes contrôles et mêmes compléments que
     * transcrireDecision(), pour chaque ligne, en une transaction (tout ou rien). Une seule entrée de journal résume
     * l'import ($resume : année, niveau, comptes), sans identité (lot 15, §7.11). Une seule personne suffit (R5).
     *
     * @param  list<array{inscription: AcmaInscription, decision: string, moyenne: ?string}>  $lignes  moyenne null = le PV n'en porte pas
     * @param  array<string, mixed>  $resume
     * @return int décisions écrites
     */
    public function transcrireDecisionsPv(array $lignes, string $reference, string $motif, User $auteur, array $resume): int
    {
        $this->autoriser($auteur, self::COMPLETER);
        self::piece($reference, $motif);

        return DB::transaction(function () use ($lignes, $reference, $motif, $auteur, $resume): int {
            // Verrou puis contrôle dans la transaction : deux imports simultanés (ou un import et une transcription à
            // l'unité) n'écrivent jamais deux décisions, que l'ajout seul ne permettrait plus d'effacer.
            $ids = array_map(fn (array $l): int => (int) $l['inscription']->id, $lignes);
            $verrouillees = AcmaInscription::query()->whereKey($ids)->lockForUpdate()->with('dossier')->get()->keyBy('id');
            $dejaTranscrites = AcmaComplement::query()->whereIn('inscription_id', $ids)->where('champ', 'decision')->exists();
            foreach ($lignes as $ligne) {
                $inscription = $verrouillees->get($ligne['inscription']->id);
                if ($dejaTranscrites || $inscription === null || $inscription->decision !== 'non_enregistree' || $inscription->retire_de_la_source_at !== null) {
                    throw new InvalidArgumentException('Une inscription du fichier a changé depuis l\'aperçu (décision transcrite ou enregistrée dans ACMA) : relancez l\'import.');
                }
                $valeurMoyenne = self::valeursTranscription($ligne['decision'], $ligne['moyenne'], $ligne['moyenne'] === null);
                $dossier = $inscription->dossier;
                $this->ajouter($dossier, $inscription, null, 'decision', $ligne['decision'], $reference, $motif, $auteur, journaliser: false);
                $this->ajouter($dossier, $inscription, null, 'moyenne', $valeurMoyenne, $reference, $motif, $auteur, journaliser: false);
            }
            activity(Journaux::ARCHIVES)->causedBy($auteur)->event('decisions_pv_importees')
                ->withProperties([...$resume, 'reference' => trim($reference), 'ecrites' => count($lignes)])
                ->log('Décisions d\'un PV signé importées dans l\'archive ACMA');

            return count($lignes);
        });
    }

    /** Note retenue entre deux résultats en conflit (fiches fusionnées) : une seule par UE, la seule des relevés. */
    public function retenirNote(AcmaResultatUe $resultat, string $reference, string $motif, User $auteur): AcmaComplement
    {
        $this->autoriser($auteur, self::COMPLETER);
        if (! $resultat->en_conflit || $resultat->retire_de_la_source_at !== null) {
            throw new InvalidArgumentException('Cette note n\'est pas en conflit.');
        }

        return DB::transaction(function () use ($resultat, $reference, $motif, $auteur): AcmaComplement {
            // Sous verrou de ligne : deux agents ne retiennent pas deux notes du même conflit en même temps.
            $inscription = AcmaInscription::query()->whereKey($resultat->inscription_id)->lockForUpdate()->firstOrFail();
            $groupe = AcmaResultatUe::query()->where('inscription_id', $resultat->inscription_id)->where('unite_id', $resultat->unite_id)->pluck('id');
            if (AcmaComplement::query()->where('champ', 'note_retenue')->whereIn('resultat_id', $groupe)->exists()) {
                throw new InvalidArgumentException('Une note de ce conflit est déjà retenue.');
            }

            return $this->ajouter($inscription->dossier, $inscription, $resultat, 'note_retenue', 'retenue', $reference, $motif, $auteur);
        });
    }

    /** Arbitrage du rapprochement (§6.3) : lier, ne pas lier (personnes différentes) ou écarter le dossier. */
    public function arbitrer(AcmaDossier $dossier, string $decision, ?Auditeur $auditeur, string $motif, User $auteur): void
    {
        $this->autoriser($auteur, self::RAPPROCHER);
        $motif = trim($motif);
        if (! array_key_exists($decision, AcmaRapprochement::DECISIONS)) {
            throw new InvalidArgumentException('Décision d\'arbitrage inconnue.');
        }
        if (mb_strlen($motif) < self::MOTIF_MINIMUM) {
            throw new InvalidArgumentException('Le motif doit compter au moins '.self::MOTIF_MINIMUM.' caractères.');
        }
        if ($decision === 'lie' && $auditeur === null) {
            throw new InvalidArgumentException('Choisissez l\'auditeur à lier.');
        }
        if ($decision === 'lie' && ! $auteur->can('view_auditeur')) {
            throw new AuthorizationException('Lier un dossier exige aussi l\'accès aux auditeurs (module Scolarité).');
        }
        $proposition = AcmaRapprochement::query()->where('dossier_id', $dossier->id)->whereNull('decide_par')->latest('id')->first();
        $statut = ['lie' => 'lie_arbitre', 'non_lie' => 'sans_auditeur', 'ecarte' => 'ecarte'][$decision];

        DB::transaction(function () use ($dossier, $decision, $auditeur, $motif, $auteur, $proposition, $statut): void {
            DB::table('acma_rapprochements')->insert([
                'dossier_id' => $dossier->id,
                'auditeur_id' => $decision === 'lie' ? $auditeur?->id : ($proposition?->auditeur_id ?? $auditeur?->id),
                'cas' => $proposition?->cas,
                'score' => $proposition?->score,
                'decision' => $decision,
                'motif' => $motif,
                'decide_par' => $auteur->getKey(),
                'reprise_id' => null,
                'created_at' => now(),
            ]);
            // Hors mode reprise, le déclencheur n'accepte que ce geste sur un dossier : le lien et son statut, conformes
            // à la décision qui vient d'être écrite.
            $ancien = AcmaDossier::query()->whereKey($dossier->id)->lockForUpdate()->value('auditeur_id');
            DB::table('acma_dossiers')->where('id', $dossier->id)->update([
                'auditeur_id' => $decision === 'lie' ? $auditeur?->id : null,
                'statut_rapprochement' => $statut,
                'updated_at' => now(),
            ]);
            activity(Journaux::ARCHIVES)->causedBy($auteur)->event('rapprochement_decide')
                ->withProperties(['dossier' => $dossier->uuid, 'decision' => $decision, 'cas' => $proposition?->cas, 'auditeur' => $decision === 'lie' ? $auditeur?->uuid : null])
                ->log('Rapprochement d\'un dossier d\'archive ACMA arbitré');
            // L'ancien auditeur perd ces années : ses profils en vigueur, qui les portent, sont révoqués.
            if ($ancien !== null && $ancien !== ($decision === 'lie' ? $auditeur?->id : null)) {
                DocumentDelivre::query()->whereIn('type', DocumentDelivre::PROFILS)->where('auditeur_id', $ancien)->whereNull('revoque_at')->get()
                    ->each(fn (DocumentDelivre $d) => app(DocumentsOfficiels::class)->revoquer($d, 'Rapprochement d\'un dossier d\'archive corrigé.', null));
            }
        });
    }

    /** Compléments d'un dossier, lus une fois par affichage (relation du modèle). @return Collection<int, AcmaComplement> */
    public static function complements(AcmaDossier $dossier): Collection
    {
        return $dossier->loadMissing(['complements.auteur:id,name'])->complements;
    }

    /** Date de naissance en vigueur : le dernier complément, sinon ACMA. */
    public static function dateNaissance(AcmaDossier $dossier): string
    {
        $complement = self::dernier(self::complements($dossier), 'date_naissance');
        if ($complement !== null) {
            return CarbonImmutable::parse($complement->valeur)->format('d/m/Y').' — '.self::source($complement, 'd\'après');
        }
        if ($dossier->date_naissance !== null) {
            return $dossier->date_naissance->format('d/m/Y');
        }
        if ($dossier->date_naissance_precision === 'vers' && $dossier->annee_naissance !== null) {
            return 'vers '.$dossier->annee_naissance;
        }

        return 'À vérifier (ACMA : '.($dossier->date_naissance_source ?? 'vide').')';
    }

    /**
     * Décision d'archive en vigueur : transcrite d'un PV, sinon celle d'ACMA. $complements : ceux du dossier, déjà lus.
     *
     * @param  Collection<int, AcmaComplement>|null  $complements
     * @return array{code: string, libelle: string}
     */
    public static function decision(AcmaInscription $inscription, ?Collection $complements = null): array
    {
        $complement = self::dernier($complements ?? self::complements($inscription->dossier), 'decision', $inscription->id);
        if ($complement !== null) {
            return ['code' => $complement->valeur, 'libelle' => AcmaInscription::DECISIONS[$complement->valeur].' — décision '.self::source($complement, 'transcrite du')];
        }
        $code = (string) ($inscription->decision ?? 'non_enregistree');
        $libelle = AcmaInscription::DECISIONS[$code] ?? $code;

        return ['code' => $code, 'libelle' => $code === 'non_enregistree'
            ? $libelle.' ('.(AcmaInscription::MOTIFS_DECISION[(string) $inscription->decision_motif] ?? 'ACMA').')'
            : $libelle.' (enregistrée par ACMA)'];
    }

    /** @param  Collection<int, AcmaComplement>|null  $complements */
    public static function moyenne(AcmaInscription $inscription, ?Collection $complements = null): string
    {
        $complement = self::dernier($complements ?? self::complements($inscription->dossier), 'moyenne', $inscription->id);
        if ($complement !== null) {
            return ($complement->valeur === self::SANS_MOYENNE ? 'Non portée au PV' : self::note((float) $complement->valeur))
                .' — '.self::source($complement, 'transcrite du');
        }
        $m = $inscription->moyenneEnregistree();

        return $m === null ? 'Non enregistrée' : self::note($m).' (enregistrée par ACMA)';
    }

    /**
     * Paiements par année (§7.7) : dû du barème (niveau le plus élevé de l'année), total versé selon ACMA, et l'écart,
     * qui n'est **pas** un arriéré. Les lignes disparues de la source n'y comptent pas.
     *
     * @return list<array{annee: string, niveau: string, du: int|null, verse: int, ecart: int|null, lignes: int, signalees: int}>
     */
    public static function paiementsParAnnee(AcmaDossier $dossier): array
    {
        $niveaux = [];
        foreach ($dossier->inscriptions->whereNull('retire_de_la_source_at') as $i) {
            $actuel = $niveaux[$i->annee] ?? null;
            if ($actuel === null || ($actuel === 'FPTC4' && $i->niveau_acma !== 'FPTC4')) {
                $niveaux[$i->annee] = $i->niveau_acma;
            }
        }
        $parAnnee = [];
        foreach ($dossier->paiements->whereNull('retire_de_la_source_at') as $p) {
            /** @var AcmaPaiement $p */
            $parAnnee[$p->annee]['verse'] = ($parAnnee[$p->annee]['verse'] ?? 0) + (int) $p->total;
            $parAnnee[$p->annee]['lignes'] = ($parAnnee[$p->annee]['lignes'] ?? 0) + 1;
            $parAnnee[$p->annee]['signalees'] = ($parAnnee[$p->annee]['signalees'] ?? 0) + (int) ($p->drapeaux() !== []);
        }
        $annees = array_unique(array_merge(array_keys($niveaux), array_keys($parAnnee)));
        sort($annees);
        $baremes = AcmaBareme::query()->whereIn('annee', $annees)->whereNull('retire_de_la_source_at')->get()
            ->keyBy(fn (AcmaBareme $b): string => $b->annee.'|'.$b->niveau_acma);
        $lignes = [];
        foreach ($annees as $annee) {
            $niveau = $niveaux[$annee] ?? '';
            $du = $baremes->get($annee.'|'.$niveau)?->du_total;
            $verse = (int) ($parAnnee[$annee]['verse'] ?? 0);
            $lignes[] = ['annee' => (string) $annee, 'niveau' => $niveau, 'du' => $du === null ? null : (int) $du, 'verse' => $verse,
                'ecart' => $du === null ? null : (int) $du - $verse, 'lignes' => (int) ($parAnnee[$annee]['lignes'] ?? 0), 'signalees' => (int) ($parAnnee[$annee]['signalees'] ?? 0)];
        }

        return $lignes;
    }

    public static function note(float $n): string
    {
        return number_format($n, 2, ',', ' ');
    }

    /**
     * Décision et moyenne d'une transcription, contrôlées : rend la valeur du complément « moyenne ».
     *
     * @throws InvalidArgumentException
     */
    private static function valeursTranscription(string $decision, ?string $moyenne, bool $sansMoyenne): string
    {
        if (! in_array($decision, ['admis', 'non_admis', 'autorise_soutenir'], true)) {
            throw new InvalidArgumentException('Décision inconnue.');
        }
        $saisie = $moyenne === null ? '' : str_replace(',', '.', trim($moyenne));
        if (($saisie === '') === ! $sansMoyenne) {
            throw new InvalidArgumentException('Indiquez la moyenne portée au PV, ou cochez « Le PV ne porte pas de moyenne ».');
        }
        if (! $sansMoyenne && (! is_numeric($saisie) || (float) $saisie < 0 || (float) $saisie > 20)) {
            throw new InvalidArgumentException('La moyenne doit être comprise entre 0 et 20.');
        }

        return $sansMoyenne ? self::SANS_MOYENNE : number_format((float) $saisie, 2, '.', '');
    }

    /**
     * Pièce d'un complément : référence et motif, nettoyés et contrôlés.
     *
     * @return array{0: string, 1: string} référence, motif
     *
     * @throws InvalidArgumentException
     */
    private static function piece(string $reference, string $motif): array
    {
        $motif = trim($motif);
        $reference = trim($reference);
        if (mb_strlen($motif) < self::MOTIF_MINIMUM) {
            throw new InvalidArgumentException('Le motif doit compter au moins '.self::MOTIF_MINIMUM.' caractères.');
        }
        if ($reference === '' || mb_strlen($reference) > 100) {
            throw new InvalidArgumentException('Indiquez la référence de la pièce (PV signé ou dossier papier).');
        }

        return [$reference, $motif];
    }

    private function ajouter(AcmaDossier $dossier, ?AcmaInscription $inscription, ?AcmaResultatUe $resultat, string $champ, string $valeur, string $reference, string $motif, User $auteur, bool $journaliser = true): AcmaComplement
    {
        [$reference, $motif] = self::piece($reference, $motif);
        // Même verrou que la délivrance d'un relevé du dossier : un relevé ne se scelle jamais sur des données périmées.
        DocumentsHistoriques::verrouillerDossier($dossier->id);
        self::refuserSiReleveDelivre($dossier, $inscription ?? $resultat?->inscription);
        $complement = AcmaComplement::query()->create([
            'dossier_id' => $dossier->id, 'inscription_id' => $inscription?->id, 'resultat_id' => $resultat?->id,
            'champ' => $champ, 'valeur' => $valeur, 'motif' => $motif, 'piece_reference' => $reference, 'auteur_id' => $auteur->getKey(),
        ]);
        $dossier->unsetRelation('complements');
        if (! $journaliser) {
            return $complement;
        }
        activity(Journaux::ARCHIVES)->causedBy($auteur)->event('complement_ajoute')
            ->withProperties(['dossier' => $dossier->uuid, 'inscription' => $inscription?->uuid, 'champ' => $champ, 'complement' => $complement->uuid])
            ->log('Complément ajouté à un dossier d\'archive ACMA');

        return $complement;
    }

    /**
     * Un relevé délivré (lot 15e) ne doit plus changer : tout complément de son inscription, ou du dossier (date de
     * naissance), attend sa révocation.
     *
     * @throws InvalidArgumentException
     */
    private static function refuserSiReleveDelivre(AcmaDossier $dossier, ?AcmaInscription $inscription): void
    {
        $numero = DocumentDelivre::query()->where('type', DocumentDelivre::RELEVE_HISTORIQUE)->whereNull('revoque_at')
            ->when($inscription !== null,
                fn ($q) => $q->where('acma_inscription_id', $inscription?->id),
                fn ($q) => $q->whereIn('acma_inscription_id', AcmaInscription::query()->where('dossier_id', $dossier->id)->select('id')))
            ->value('numero');
        if ($numero !== null) {
            throw new InvalidArgumentException('Le relevé '.$numero.' a été délivré sur ces données : révoquez-le d\'abord (registre des documents), puis complétez.');
        }
    }

    /** @param  Collection<int, AcmaComplement>  $complements */
    private static function dernier(Collection $complements, string $champ, ?int $inscriptionId = null): ?AcmaComplement
    {
        return $complements->where('champ', $champ)
            ->when($inscriptionId !== null, fn (Collection $c) => $c->where('inscription_id', $inscriptionId))
            ->sortByDesc('id')->first();
    }

    private static function source(AcmaComplement $c, string $verbe): string
    {
        return "{$verbe} {$c->piece_reference}, le ".$c->created_at->timezone('Africa/Douala')->format('d/m/Y').' par '.($c->auteur?->name ?? 'un compte supprimé');
    }

    private function autoriser(User $auteur, string $permission): void
    {
        if (! $auteur->can($permission)) {
            throw new AuthorizationException('Geste réservé : permission '.$permission.' requise.');
        }
    }
}
