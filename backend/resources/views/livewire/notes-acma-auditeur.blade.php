{{-- Notes d'ACMA par année et par UE (lot 15e, §5.2). Note sur 20 : moyenne de l'UE recalculée selon ACMA. --}}
<div class="space-y-6 text-sm">
    @forelse ($dossiers as $dossier)
        @foreach ($dossier->inscriptions as $inscription)
            @php
                $resultats = $inscription->resultats->sortBy(fn ($r) => sprintf('%02d|%s', (int) $r->unite?->semestre, $r->unite?->code_ue));
            @endphp
            <section aria-labelledby="notes-acma-{{ $inscription->uuid }}">
                <h4 id="notes-acma-{{ $inscription->uuid }}" class="font-semibold">
                    {{ $inscription->annee }} · {{ $inscription->niveau }} ({{ $inscription->niveau_acma }}){{ $inscription->parcours ? ' · '.$inscription->parcours : '' }}
                </h4>
                @if ($peutDelivrer && $resultats->isNotEmpty())
                    <div class="mt-1 flex flex-wrap gap-2">
                        <x-filament::button size="xs" color="gray" icon="heroicon-o-document-arrow-down" wire:click="releve('{{ $inscription->uuid }}')"
                            wire:loading.attr="disabled" wire:target="releve('{{ $inscription->uuid }}')">
                            Relevé de notes {{ $inscription->annee }} {{ $inscription->niveau }}
                        </x-filament::button>
                        <x-filament::button size="xs" color="gray" icon="heroicon-o-eye" wire:click="apercu('{{ $inscription->uuid }}')"
                            wire:loading.attr="disabled" wire:target="apercu('{{ $inscription->uuid }}')">
                            Aperçu {{ $inscription->annee }} {{ $inscription->niveau }}
                        </x-filament::button>
                    </div>
                @endif
                <p class="text-gray-600 dark:text-gray-300">
                    Décision : {{ \App\Services\Acma\ArchivesAcma::decision($inscription, $dossier->complements)['libelle'] }}
                    · Moyenne : {{ \App\Services\Acma\ArchivesAcma::moyenne($inscription, $dossier->complements) }}
                    @if ($inscription->credits_acquis !== null)
                        · Crédits acquis : {{ $inscription->credits_acquis }} / {{ $inscription->credits_programme ?? '?' }}
                    @endif
                </p>
                @if ($resultats->isEmpty())
                    <p class="text-gray-600 dark:text-gray-300">Aucune note dans ACMA pour cette année.</p>
                @else
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-start">
                            <caption class="sr-only">Notes par UE, {{ $inscription->annee }} {{ $inscription->niveau }}</caption>
                            <thead>
                                <tr class="border-b border-gray-200 dark:border-white/10">
                                    <th scope="col" class="py-1 pe-3 text-start font-semibold">Sem.</th>
                                    <th scope="col" class="py-1 pe-3 text-start font-semibold">Code</th>
                                    <th scope="col" class="py-1 pe-3 text-start font-semibold">Intitulé</th>
                                    <th scope="col" class="py-1 pe-3 text-end font-semibold">Crédits</th>
                                    <th scope="col" class="py-1 pe-3 text-end font-semibold">Note / 20</th>
                                    <th scope="col" class="py-1 pe-3 text-start font-semibold">Session</th>
                                    <th scope="col" class="py-1 text-start font-semibold">Acquise</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($resultats as $resultat)
                                    <tr class="border-b border-gray-100 dark:border-white/5">
                                        <td class="py-1 pe-3">{{ $resultat->unite?->semestre ? 'S'.$resultat->unite->semestre : '—' }}</td>
                                        <td class="py-1 pe-3 font-mono">{{ $resultat->unite?->code_ue ?? '—' }}</td>
                                        <td class="py-1 pe-3">{{ $resultat->unite?->intitule_fr ?? '—' }}</td>
                                        <td class="py-1 pe-3 text-end tabular-nums">{{ $resultat->credits ?? '—' }}</td>
                                        <td class="py-1 pe-3 text-end tabular-nums">{{ $resultat->moyenne === null ? '—' : \App\Services\Acma\ArchivesAcma::note((float) $resultat->moyenne) }}</td>
                                        <td class="py-1 pe-3">{{ $resultat->session === 'rattrapage' ? 'Rattrapage' : 'Normale' }}</td>
                                        <td class="py-1">
                                            {{ $resultat->acquise ? 'Oui' : 'Non' }}@if ($resultat->en_conflit) · <strong>en conflit</strong> (à arbitrer dans la fiche d'archive)@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endforeach
    @empty
        <p class="text-gray-600 dark:text-gray-300">Aucun dossier d'archive lié.</p>
    @endforelse
</div>
