{{-- Liasses de relevés de l'utilisateur (lot 15e, §5.5) : statut, nombres, téléchargement une fois prête. --}}
@if ($liasses->isEmpty())
    <p class="text-sm text-gray-600 dark:text-gray-300">Aucune liasse en cours ni disponible.</p>
@else
    <table class="w-full text-start text-sm">
        <caption class="sr-only">Mes liasses de relevés</caption>
        <thead>
            <tr class="border-b border-gray-200 dark:border-white/10">
                <th scope="col" class="py-1 text-start font-semibold">Relevés</th>
                <th scope="col" class="py-1 text-start font-semibold">Demandée le</th>
                <th scope="col" class="py-1 text-start font-semibold">État</th>
                <th scope="col" class="py-1 text-end font-semibold">Délivrés · repris · refusés</th>
                <th scope="col" class="py-1"><span class="sr-only">Action</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($liasses as $liasse)
                <tr class="border-b border-gray-100 dark:border-white/5" wire:key="liasse-{{ $liasse->uuid }}">
                    <td class="py-2">{{ $liasse->niveau }} · {{ $liasse->annee }}</td>
                    <td class="py-2 tabular-nums">{{ $liasse->created_at->timezone('Africa/Douala')->format('d/m/Y H:i') }}</td>
                    <td class="py-2">{{ \App\Models\AcmaLiasseReleves::STATUTS[$liasse->statut] ?? $liasse->statut }}</td>
                    <td class="py-2 text-end tabular-nums">
                        @if ($liasse->statut === \App\Models\AcmaLiasseReleves::PRETE)
                            {{ $liasse->nb_delivres }} · {{ $liasse->nb_reutilises }} · {{ $liasse->nb_refuses }}
                        @else
                            {{ count($liasse->resultats) }} sur {{ count($liasse->inscriptions) }} traitées
                        @endif
                    </td>
                    <td class="py-2 text-end">
                        @if ($liasse->statut === \App\Models\AcmaLiasseReleves::PRETE)
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-o-arrow-down-tray"
                                :href="route('filament.admin.archives-acma.liasse', $liasse)"
                                aria-label="Télécharger la liasse {{ $liasse->niveau }} {{ $liasse->annee }}">
                                Télécharger
                            </x-filament::button>
                        @elseif ($liasse->statut === \App\Models\AcmaLiasseReleves::ECHEC)
                            <span class="text-xs text-gray-600 dark:text-gray-300">Relancez la production.</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
