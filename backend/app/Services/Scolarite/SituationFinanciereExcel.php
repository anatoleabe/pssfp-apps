<?php

declare(strict_types=1);

namespace App\Services\Scolarite;

use App\Models\Auditeur;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Situation financière des auditeurs, une ligne par auditeur, sans téléphone.
 * Les textes sont écrits comme du texte, jamais interprétés comme une formule.
 * « Versé » est l'imputé de l'année ; l'avance du compte a sa colonne L (ADR-0013,
 * décision du 15/11/2026) : les colonnes A à K ne bougent pas.
 */
final class SituationFinanciereExcel
{
    private const AVANCE = 'Avance';

    public const ENTETES = ['Matricule', 'Nom', 'Prénom', 'Promotion', 'Niveau', 'Année', 'Dû', 'Remise', 'Versé', 'Reste', 'Situation', self::AVANCE, 'Dont à confirmer'];

    /** Colonnes ajoutées en fin de feuille sous un filtre par palier (07/12/2026). */
    private const PALIERS = [Palier::INSCRIPTION => 'Inscription', Palier::TRANCHE1 => '1re tranche', Palier::TRANCHE2 => '2e tranche'];

    /** @return list<string> */
    public static function entetes(bool $avecAvance = true, bool $parPalier = false): array
    {
        $entetes = $avecAvance ? self::ENTETES : array_values(array_diff(self::ENTETES, [self::AVANCE]));
        if (! $parPalier) {
            return $entetes;
        }
        foreach (self::PALIERS as $libelle) {
            array_push($entetes, $libelle.' dû', $libelle.' payé', $libelle.' reste');
        }

        return $entetes;
    }

    /**
     * Sans l'avance (listes par palier, 07/12/2026), « Dont à confirmer » vient en colonne L. Par palier, le dû,
     * le payé (argent confirmé, comme la situation) et le reste de l'inscription et des tranches suivent.
     *
     * @param  Collection<int, Auditeur>  $auditeurs
     */
    public function generer(Collection $auditeurs, bool $avecAvance = true, bool $parPalier = false): string
    {
        $entetes = self::entetes($avecAvance, $parPalier);
        $derniere = $avecAvance ? 'M' : 'L';
        $fin = Coordinate::stringFromColumnIndex(count($entetes));
        $classeur = new Spreadsheet;
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle('Situation');
        $feuille->fromArray($entetes, null, 'A1');
        $feuille->getStyle('A1:'.$fin.'1')->getFont()->setBold(true);
        // Une seule requête pour toutes les avances, quel que soit le chargement reçu.
        $avances = ! $avecAvance ? collect() : Auditeur::query()->whereKey($auditeurs->map(fn (Auditeur $a) => $a->getKey())->all())->avecAvance()->pluck('avance', 'id');

        $ligne = 2;
        foreach ($auditeurs as $auditeur) {
            $c = $auditeur->candidature;
            $i = $auditeur->inscriptionCourante;
            $s = $i?->situation();
            $textes = ['A' => $c?->matricule, 'B' => $c?->nom, 'C' => $c?->prenom, 'E' => $i?->niveau, 'F' => $i?->annee_academique, 'K' => LibelleSituation::libelle($i)];
            foreach ($textes as $colonne => $valeur) {
                $feuille->setCellValueExplicit($colonne.$ligne, (string) $valeur, DataType::TYPE_STRING);
            }
            $feuille->setCellValue('D'.$ligne, $c?->campagne?->promotion_numero);
            if ($s !== null) {
                $feuille->setCellValue('G'.$ligne, $s->duTotal);
                $feuille->setCellValue('H'.$ligne, $s->remise);
                $feuille->setCellValue('I'.$ligne, $s->verse);
                $feuille->setCellValue('J'.$ligne, $s->reste);
                // Part du versé à confirmer par la scolarité (15/11/2026) : la situation (K) ne la compte pas.
                $feuille->setCellValue($derniere.$ligne, $s->aConfirmer);
                if ($parPalier) {
                    $feuille->fromArray(self::montantsPaliers($s), null, Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString($derniere) + 1).$ligne, true);
                }
            }
            if ($avecAvance) {
                $feuille->setCellValue('L'.$ligne, (int) ($avances[$auditeur->getKey()] ?? 0));
            }
            $ligne++;
        }
        for ($k = 1; $k <= count($entetes); $k++) {
            $feuille->getColumnDimension(Coordinate::stringFromColumnIndex($k))->setAutoSize(true);
        }
        $feuille->getStyle('G2:J'.max(2, $ligne - 1))->getNumberFormat()->setFormatCode('#,##0');
        $feuille->getStyle('L2:'.$fin.max(2, $ligne - 1))->getNumberFormat()->setFormatCode('#,##0');

        ob_start();
        (new Xlsx($classeur))->save('php://output');

        return (string) ob_get_clean();
    }

    /** @return list<int> dû, payé, reste de l'inscription puis de chaque tranche */
    private static function montantsPaliers(SituationFinanciere $s): array
    {
        $montants = [];
        foreach ($s->paliersConfirmes() as $palier) {
            array_push($montants, $palier->du, $palier->paye, $palier->reste);
        }

        return $montants;
    }
}
