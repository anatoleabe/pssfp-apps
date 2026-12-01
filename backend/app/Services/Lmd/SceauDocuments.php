<?php

declare(strict_types=1);

namespace App\Services\Lmd;

use App\Models\DocumentDelivre;
use App\Support\CandidatureObjectStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Scellement commun des documents délivrés (RG-059) : numéro par type et par année, code de vérification, fichier
 * conservé dans le stockage privé et son empreinte SHA-256. Utilisé par DocumentsOfficiels et DocumentsHistoriques.
 */
final class SceauDocuments
{
    public const DOSSIER = 'lmd/documents';

    /**
     * Prochain numéro « PREFIXE-AAAA-NNNNNN ». À appeler dans la transaction qui crée le document : le verrou
     * consultatif sérialise les délivrances du même type et de la même année.
     */
    public function numero(string $prefixe, int $annee, string $verrou): string
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [crc32($verrou)]);
        $debut = $prefixe.'-'.$annee.'-';
        $rang = (int) DocumentDelivre::query()->where('numero', 'like', $debut.'%')->count() + 1;

        return $debut.str_pad((string) $rang, 6, '0', STR_PAD_LEFT);
    }

    public function code(): string
    {
        return Str::upper(Str::random(12));
    }

    /**
     * Range le PDF et rend son chemin et son empreinte.
     *
     * @return array{chemin: string, sha256: string}
     *
     * @throws InvalidArgumentException $erreur, si le stockage refuse le fichier
     */
    public function conserver(string $pdf, string $erreur): array
    {
        $chemin = self::DOSSIER.'/'.Str::ulid().'.pdf';
        if (! Storage::disk(CandidatureObjectStorage::DISK)->put($chemin, $pdf)) {
            throw new InvalidArgumentException($erreur);
        }

        return ['chemin' => $chemin, 'sha256' => hash('sha256', $pdf)];
    }
}
