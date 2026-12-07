<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcmaLiasseReleves;
use App\Services\Acma\ReleveSerie;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /admin/archives-acma/liasses/{uuid} : liasse des relevés d'une année (lot 15e, §5.5), envoyée par morceaux depuis
 * le stockage privé (une trentaine de Mo : trop pour un téléchargement Livewire sous la limite mémoire de PHP-FPM).
 *
 * Route du panneau Filament : authentification et 2FA de l'administration. Son auteur seul, avant expiration ; à tout
 * autre compte, la liasse n'existe pas (404).
 */
final class TelechargerLiasseController extends Controller
{
    public function __invoke(Request $request, AcmaLiasseReleves $liasse, ReleveSerie $serie): StreamedResponse
    {
        try {
            $flux = $serie->flux($liasse, $request->user());
        } catch (AuthorizationException) {
            abort(404);
        } catch (InvalidArgumentException $e) {
            abort(503, $e->getMessage());
        }

        return response()->stream(function () use ($flux): void {
            try {
                fpassthru($flux);
            } finally {
                fclose($flux);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="releves-'.$liasse->niveau.'-'.$liasse->annee.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
