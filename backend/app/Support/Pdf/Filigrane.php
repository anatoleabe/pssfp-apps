<?php

declare(strict_types=1);

namespace App\Support\Pdf;

use Dompdf\Dompdf;

/** Filigrane des aperçus, sur chaque page d'un PDF déjà rendu. */
final class Filigrane
{
    public const APERCU = 'APERÇU SANS VALEUR';

    private const TAILLE = 46;

    private const ANGLE = -45.0;

    private const OPACITE = 0.16;

    private const COULEUR = [0.54, 0.11, 0.11];

    public static function apercu(Dompdf $dompdf): void
    {
        $canvas = $dompdf->getCanvas();
        $metriques = $dompdf->getFontMetrics();
        $police = $metriques->getFont('Source Sans 3', 'bold') ?: $metriques->getFont('DejaVu Sans', 'bold');
        // Le texte tourne autour de son origine : recul de la moitié de sa longueur, pour le centrer sur la page.
        $recul = $metriques->getTextWidth(self::APERCU, $police, self::TAILLE) / 2 * M_SQRT1_2;
        $x = $canvas->get_width() / 2 - $recul;
        $y = $canvas->get_height() / 2 + $recul - self::TAILLE / 2;
        $canvas->page_script(function () use ($canvas, $police, $x, $y): void {
            $canvas->set_opacity(self::OPACITE);
            $canvas->text($x, $y, self::APERCU, $police, self::TAILLE, self::COULEUR, 0.0, 0.0, self::ANGLE);
            $canvas->set_opacity(1.0);
        });
    }
}
