<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AcmaLiasseReleves;
use App\Services\Acma\ReleveSerie;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Dernière tâche d'une liasse (lot 15e, §5.5) : page de garde et relevés scellés en un seul PDF. Rejouable. */
final class AssemblerLiasseReleves implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public function __construct(public readonly int $liasseId) {}

    public function handle(ReleveSerie $serie): void
    {
        $liasse = AcmaLiasseReleves::query()->find($this->liasseId);
        if ($liasse === null || in_array($liasse->statut, [AcmaLiasseReleves::ECHEC, AcmaLiasseReleves::PRETE], true)) {
            return;
        }
        $serie->assembler($liasse);
    }

    public function failed(?Throwable $e): void
    {
        app(ReleveSerie::class)->echouer($this->liasseId);
    }
}
