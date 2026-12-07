{{-- Aperçu des relevés d'une année (lot 15e, §5.5). Rien n'est encore délivré. --}}
<div class="space-y-4 text-sm">
    <p class="text-gray-600 dark:text-gray-300">Rien n'est encore délivré. La production se lance en arrière-plan ; les inscriptions refusées figureront sur la page de garde, avec leur motif.</p>

    <table class="w-full text-start">
        <caption class="sr-only">Relevés possibles et refusés</caption>
        <tbody>
            <tr class="border-b border-gray-100 dark:border-white/5">
                <th scope="row" class="py-1 text-start font-normal">Inscriptions de l'année et du niveau</th>
                <td class="py-1 text-end tabular-nums">{{ $apercu['total'] }}</td>
            </tr>
            <tr class="border-b border-gray-100 dark:border-white/5">
                <th scope="row" class="py-1 text-start font-semibold">Relevés possibles (nouveaux ou déjà délivrés)</th>
                <td class="py-1 text-end font-semibold tabular-nums">{{ $apercu['possibles'] }}</td>
            </tr>
            <tr>
                <th scope="row" class="py-1 text-start font-normal">Refusés</th>
                <td class="py-1 text-end tabular-nums">{{ $apercu['total'] - $apercu['possibles'] }}</td>
            </tr>
        </tbody>
    </table>

    @if ($apercu['refus'] !== [])
        <div>
            <h3 class="font-semibold">Motifs de refus</h3>
            <table class="w-full text-start">
                <caption class="sr-only">Refusés par motif</caption>
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <th scope="col" class="py-1 text-start font-semibold">Motif</th>
                        <th scope="col" class="py-1 text-end font-semibold">Inscriptions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($apercu['refus'] as $motif => $nombre)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="py-1 pe-4">{{ $motif }}</td>
                            <td class="py-1 text-end tabular-nums">{{ $nombre }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
