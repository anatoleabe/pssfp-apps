<?php

declare(strict_types=1);

namespace App\Services\Acma;

use App\Models\AcmaInscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Throwable;

/**
 * Import des décisions d'un PV signé (lot 15e, §5.3 ; décisions R2 et R5 du 01/12/2026).
 *
 * Un fichier tiré du PV (matricule, décision, moyenne) est lu, puis rangé ligne par ligne pour une année et un niveau
 * de l'archive. Seules les inscriptions sans décision dans ACMA et pas encore transcrites reçoivent la décision du PV ;
 * une décision d'ACMA n'est jamais remplacée (les écarts sont listés pour l'arbitrage à l'unité). L'aperçu est
 * recalculé à l'enregistrement : une transcription faite entre-temps n'est jamais écrasée.
 */
final class ImportDecisionsPv
{
    public const MAX_LIGNES = 2000;

    /** Catégories de l'aperçu, dans l'ordre d'affichage. */
    public const CATEGORIES = [
        'a_transcrire' => 'À transcrire',
        'identique' => 'Déjà la même décision dans ACMA',
        'differente' => 'Décision différente dans ACMA (rien n\'est changé)',
        'deja_transcrite' => 'Déjà transcrite (rien n\'est changé)',
        'inconnu' => 'Matricule inconnu pour cette année et ce niveau',
        'invalide' => 'Ligne illisible (matricule, décision ou moyenne)',
        'doublon' => 'Matricule en double dans le fichier',
    ];

    public function __construct(private readonly ArchivesAcma $archives) {}

    /**
     * Lignes du fichier, en-têtes en première ligne (matricule, décision, moyenne facultative). Les lignes vides sont
     * ignorées ; les valeurs sont rendues telles quelles, nettoyées des espaces.
     *
     * @return list<array{ligne: int, matricule: string, decision: string, moyenne: string}>
     *
     * @throws InvalidArgumentException message destiné à l'utilisateur
     */
    public function lire(string $chemin, string $nomOriginal): array
    {
        $lecteur = match (mb_strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION))) {
            'xlsx' => new Xlsx,
            'csv' => (new Csv)->setInputEncoding(Csv::GUESS_ENCODING),
            default => throw new InvalidArgumentException('Fichier attendu : Excel (.xlsx) ou CSV.'),
        };
        $lecteur->setReadDataOnly(true);
        try {
            $cellules = $lecteur->load($chemin)->getSheet(0)->toArray(null, true, false, false);
        } catch (Throwable $e) {
            report($e);
            throw new InvalidArgumentException('Le fichier n\'a pas pu être lu : vérifiez qu\'il s\'agit bien d\'un classeur Excel ou d\'un CSV.');
        }
        $colonnes = $this->colonnes((array) ($cellules[0] ?? []));
        $lignes = [];
        foreach (array_slice($cellules, 1, null, true) as $index => $cellule) {
            $valeur = fn (?int $colonne): string => $colonne === null ? '' : trim((string) ($cellule[$colonne] ?? ''));
            $ligne = ['ligne' => $index + 1, 'matricule' => $valeur($colonnes['matricule']), 'decision' => $valeur($colonnes['decision']), 'moyenne' => $valeur($colonnes['moyenne'])];
            if ($ligne['matricule'] === '' && $ligne['decision'] === '' && $ligne['moyenne'] === '') {
                continue;
            }
            $lignes[] = $ligne;
            if (count($lignes) > self::MAX_LIGNES) {
                throw new InvalidArgumentException('Le fichier dépasse '.self::MAX_LIGNES.' lignes : découpez-le par année et par niveau.');
            }
        }

        return $lignes;
    }

    /**
     * Rangement de chaque ligne, sans rien écrire.
     *
     * @param  list<array{ligne: int, matricule: string, decision: string, moyenne: string}>  $lignes
     * @return array{lignes: list<array{ligne: int, matricule: string, categorie: string, decision: ?string, moyenne: ?string, inscription_id: ?int}>, comptes: array<string, int>, sans_ligne: list<string>}
     */
    public function apercu(string $annee, string $niveau, array $lignes): array
    {
        $inscriptions = $this->inscriptions($annee, $niveau);
        $occurrences = collect($lignes)->countBy(fn (array $l): string => self::matricule($l['matricule']));
        $rangees = [];
        foreach ($lignes as $ligne) {
            $rangees[] = $this->ranger($ligne, $inscriptions, $occurrences);
        }
        $comptes = array_map(fn (): int => 0, self::CATEGORIES);
        foreach ($rangees as $r) {
            $comptes[$r['categorie']]++;
        }
        $sansLigne = $inscriptions
            ->filter(fn (AcmaInscription $i, string $m): bool => $i->decision === 'non_enregistree' && ! self::transcrite($i) && ! $occurrences->has($m))
            ->keys()->sort()->values()->all();

        return ['lignes' => $rangees, 'comptes' => $comptes, 'sans_ligne' => $sansLigne];
    }

    /**
     * Écrit les décisions « à transcrire », après un nouveau rangement (tout ou rien).
     *
     * @param  list<array{ligne: int, matricule: string, decision: string, moyenne: string}>  $lignes
     * @return array<string, int> comptes par catégorie au moment de l'écriture
     */
    public function enregistrer(string $annee, string $niveau, array $lignes, string $reference, string $motif, User $auteur): array
    {
        $apercu = $this->apercu($annee, $niveau, $lignes);
        $parId = $this->inscriptions($annee, $niveau)->keyBy('id');
        $aEcrire = collect($apercu['lignes'])->where('categorie', 'a_transcrire')
            ->map(fn (array $l): array => ['inscription' => $parId[$l['inscription_id']], 'decision' => (string) $l['decision'], 'moyenne' => $l['moyenne']])
            ->values()->all();
        $this->archives->transcrireDecisionsPv($aEcrire, $reference, $motif, $auteur, [
            'annee' => $annee, 'niveau' => $niveau, 'comptes' => $apercu['comptes'], 'sans_ligne' => count($apercu['sans_ligne']),
        ]);

        return $apercu['comptes'];
    }

    /**
     * @param  array{ligne: int, matricule: string, decision: string, moyenne: string}  $ligne
     * @param  Collection<string, AcmaInscription>  $inscriptions
     * @param  Collection<string, int>  $occurrences
     * @return array{ligne: int, matricule: string, categorie: string, decision: ?string, moyenne: ?string, inscription_id: ?int}
     */
    private function ranger(array $ligne, Collection $inscriptions, Collection $occurrences): array
    {
        $matricule = self::matricule($ligne['matricule']);
        $decision = self::decision($ligne['decision']);
        $moyenne = self::moyenne($ligne['moyenne']);
        $inscription = $inscriptions->get($matricule);
        $categorie = match (true) {
            $matricule !== '' && $occurrences->get($matricule, 0) > 1 => 'doublon',
            $matricule === '' || $decision === null || $moyenne === false => 'invalide',
            $inscription === null => 'inconnu',
            self::transcrite($inscription) => 'deja_transcrite',
            $inscription->decision === 'non_enregistree' => 'a_transcrire',
            $inscription->decision === $decision => 'identique',
            default => 'differente',
        };

        return ['ligne' => $ligne['ligne'], 'matricule' => $matricule, 'categorie' => $categorie, 'decision' => $decision,
            'moyenne' => $moyenne === false ? null : $moyenne, 'inscription_id' => $inscription?->id];
    }

    /** @return Collection<string, AcmaInscription> par matricule */
    private function inscriptions(string $annee, string $niveau): Collection
    {
        return AcmaInscription::query()->where('annee', $annee)->where('niveau', $niveau)->whereNull('retire_de_la_source_at')
            ->whereHas('dossier', fn ($d) => $d->whereNull('retire_de_la_source_at'))
            ->with(['dossier:id,uuid,matricule', 'complements' => fn ($c) => $c->where('champ', 'decision')])
            ->orderBy('id')->get()
            ->keyBy(fn (AcmaInscription $i): string => self::matricule((string) $i->dossier->matricule));
    }

    private static function transcrite(AcmaInscription $inscription): bool
    {
        return $inscription->complements->contains('champ', 'decision');
    }

    /** @param  array<int, mixed>  $entetes @return array{matricule: int, decision: int, moyenne: ?int} */
    private function colonnes(array $entetes): array
    {
        $index = [];
        foreach ($entetes as $i => $entete) {
            $index[Str::of((string) $entete)->ascii()->lower()->trim()->toString()] ??= (int) $i;
        }
        foreach (['matricule', 'decision'] as $obligatoire) {
            if (! isset($index[$obligatoire])) {
                throw new InvalidArgumentException('Le fichier n\'a pas de colonne « '.$obligatoire.' » sur sa première ligne. Colonnes attendues : matricule, décision, moyenne.');
            }
        }

        return ['matricule' => $index['matricule'], 'decision' => $index['decision'], 'moyenne' => $index['moyenne'] ?? null];
    }

    private static function matricule(string $valeur): string
    {
        return mb_strtoupper(trim($valeur));
    }

    /** « admis », « non admis » (ou non_admis, ajourné) ; null si illisible. */
    private static function decision(string $valeur): ?string
    {
        return match (Str::of($valeur)->ascii()->lower()->replaceMatches('/[\s_\-]+/', '')->toString()) {
            'admis', 'admise' => 'admis',
            'nonadmis', 'nonadmise', 'ajourne', 'ajournee' => 'non_admis',
            default => null,
        };
    }

    /** Moyenne normalisée (« 12.50 »), null si absente, false si illisible ou hors de 0 à 20. */
    private static function moyenne(string $valeur): string|false|null
    {
        $saisie = str_replace(',', '.', trim($valeur));
        if ($saisie === '') {
            return null;
        }
        if (! is_numeric($saisie) || (float) $saisie < 0 || (float) $saisie > 20) {
            return false;
        }

        return number_format((float) $saisie, 2, '.', '');
    }
}
