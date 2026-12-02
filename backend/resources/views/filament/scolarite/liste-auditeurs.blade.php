{{--
    Liste des auditeurs (lot 15e) : la vue de Filament (resources.pages.list-records), avec le sélecteur
    « Année académique » à côté des onglets. Il reste hors de la barre d'onglets, qui ne doit contenir que des onglets.
--}}
<x-filament-panels::page
    @class([
        'fi-resource-list-records-page',
        'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug()),
    ])
>
    <div class="flex flex-col gap-y-6">
        @if ($this->annee !== null)
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-x-2">
                    <label for="selecteur-annee-auditeurs" class="whitespace-nowrap text-sm font-medium text-gray-700 dark:text-gray-200">Année académique</label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select id="selecteur-annee-auditeurs" wire:model.live="annee">
                            @foreach ($this->optionsAnnees() as $valeur => $libelle)
                                <option value="{{ $valeur }}">{{ $libelle }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>

                <div class="min-w-0 flex-1">
                    <x-filament-panels::resources.tabs />
                </div>
            </div>
        @else
            <x-filament-panels::resources.tabs />
        @endif

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE, scopes: $this->getRenderHookScopes()) }}

        {{ $this->table }}

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER, scopes: $this->getRenderHookScopes()) }}
    </div>
</x-filament-panels::page>
