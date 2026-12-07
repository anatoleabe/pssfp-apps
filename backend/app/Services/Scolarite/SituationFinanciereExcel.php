<?php

declare(strict_types=1);

namespace App\Services\Scolarite;

use App\Models\Auditeur;
use Illuminate\Support\Collection;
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

    /** @return list<string> */
    public static function entetes(bool $avecAvance = true): array
    {
        return $avecAvance ? self::ENTETES : array_values(array_diff(self::ENTETES, [self::AVANCE]));
    }

    /**
     * Sans l'avance (liste des droits d'inscription soldés, 07/12/2026), « Dont à confirmer » vient en colonne L.
     *
     * @param  Collection<int, Auditeur>  $auditeurs
     */
    public function generer(Collection $auditeurs, bool $avecAvance = true): string
    {
        $entetes = self::entetes($avecAvance);
        $derniere = $avecAvance ? 'M' : 'L';
        $classeur = new Spreadsheet;
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle('Situation');
        $feuille->fromArray($entetes, null, 'A1');
        $feuille->getStyle('A1:L1')->getFont()->setBold(true);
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
            }
            if ($avecAvance) {
                $feuille->setCellValue('L'.$ligne, (int) ($avances[$auditeur->getKey()] ?? 0));
            }
            $ligne++;
        }
        foreach (range('A', $derniere) as $colonne) {
            $feuille->getColumnDimension($colonne)->setAutoSize(true);
        }
        $feuille->getStyle('G2:J'.max(2, $ligne - 1))->getNumberFormat()->setFormatCode('#,##0');
        $feuille->getStyle('L2:'.$derniere.max(2, $ligne - 1))->getNumberFormat()->setFormatCode('#,##0');

        ob_start();
        (new Xlsx($classeur))->save('php://output');

        return (string) ob_get_clean();
    }
}
