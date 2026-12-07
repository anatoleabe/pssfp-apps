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

    /** @var list<int> secondes avant le 2e puis le 3e essai : une panne passagère a le temps de passer */
    public array $backoff = [10, 30];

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
        if ($e !== null) {
            report($e);
        }
        app(ReleveSerie::class)->echouer($this->liasseId);
    }
}
