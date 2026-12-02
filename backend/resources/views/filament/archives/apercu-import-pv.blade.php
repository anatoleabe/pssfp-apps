{{-- Aperçu de l'import des décisions d'un PV signé (lot 15e, §5.3). Rien n'est encore enregistré. --}}
@if ($apercu === null)
    <p class="text-sm text-gray-600 dark:text-gray-300">L'aperçu a expiré (30 minutes) ou appartient à un autre compte. Relancez l'import du fichier.</p>
@else
    <div class="space-y-4 text-sm">
        <p class="text-gray-600 dark:text-gray-300">Rien n'est encore enregistré. Seules les lignes « À transcrire » le seront ; les autres sont listées pour information.</p>

        <table class="w-full text-start">
            <caption class="sr-only">Lignes du fichier par catégorie</caption>
            <thead>
                <tr class="border-b border-gray-200 dark:border-white/10">
                    <th scope="col" class="py-1 text-start font-semibold">Catégorie</th>
                    <th scope="col" class="py-1 text-end font-semibold">Lignes</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($categories as $code => $libelle)
                    <tr class="border-b border-gray-100 dark:border-white/5">
                        <td class="py-1 {{ $code === 'a_transcrire' ? 'font-semibold' : '' }}">{{ $libelle }}</td>
                        <td class="py-1 text-end tabular-nums {{ $code === 'a_transcrire' ? 'font-semibold' : '' }}">{{ $apercu['comptes'][$code] }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td class="py-1">Sans décision dans ACMA et absentes du fichier (rien n'est changé)</td>
                    <td class="py-1 text-end tabular-nums">{{ count($apercu['sans_ligne']) }}</td>
                </tr>
            </tbody>
        </table>

        @foreach (array_diff_key($categories, ['a_transcrire' => true, 'identique' => true]) as $code => $libelle)
            @php($lignes = array_values(array_filter($apercu['lignes'], fn (array $l): bool => $l['categorie'] === $code)))
            @if ($lignes !== [])
                <div>
                    <h3 class="font-semibold">{{ $libelle }}</h3>
                    <ul role="list" class="flex flex-wrap gap-x-4 font-mono text-xs text-gray-700 dark:text-gray-200">
                        @foreach (array_slice($lignes, 0, $limite) as $l)
                            <li>ligne {{ $l['ligne'] }} : {{ $l['matricule'] !== '' ? $l['matricule'] : '(vide)' }}{{ $code === 'ambigu' ? ' (ACMA : '.implode(', ', $l['options']).')' : '' }}</li>
                        @endforeach
                        @if (count($lignes) > $limite)
                            <li>… et {{ count($lignes) - $limite }} autres</li>
                        @endif
                    </ul>
                </div>
            @endif
        @endforeach

        @if ($apercu['sans_ligne'] !== [])
            <div>
                <h3 class="font-semibold">Sans décision dans ACMA et absentes du fichier</h3>
                <ul role="list" class="flex flex-wrap gap-x-4 font-mono text-xs text-gray-700 dark:text-gray-200">
                    @foreach (array_slice($apercu['sans_ligne'], 0, $limite) as $matricule)
                        <li>{{ $matricule }}</li>
                    @endforeach
                    @if (count($apercu['sans_ligne']) > $limite)
                        <li>… et {{ count($apercu['sans_ligne']) - $limite }} autres</li>
                    @endif
                </ul>
            </div>
        @endif
    </div>
@endif
