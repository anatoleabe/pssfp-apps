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

/**
 * Un lot de 25 relevés au plus d'une liasse (lot 15e, §5.5). Rejouable : un résultat déjà noté n'est pas refait.
 * `timeout` sous le `retry_after` de 90 s de Redis, qui relancerait sinon une tâche encore en cours.
 */
final class ProduireLotReleves implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    /** @var list<int> secondes avant le 2e puis le 3e essai : une panne passagère a le temps de passer */
    public array $backoff = [10, 30];

    /** @param  list<int>  $inscriptions */
    public function __construct(public readonly int $liasseId, public readonly array $inscriptions) {}

    public function handle(ReleveSerie $serie): void
    {
        $liasse = AcmaLiasseReleves::query()->find($this->liasseId);
        if ($liasse === null || $liasse->statut === AcmaLiasseReleves::ECHEC) {
            return;
        }
        $serie->traiterLot($liasse, $this->inscriptions);
    }

    public function failed(?Throwable $e): void
    {
        if ($e !== null) {
            report($e);
        }
        app(ReleveSerie::class)->echouer($this->liasseId);
    }
}
