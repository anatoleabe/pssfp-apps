{{-- Menu « ⋮ » d'une ligne de la liste des auditeurs : gestes possibles, par rubrique (cf. MenuLigne). --}}
<div style="display:flex;flex-direction:column;gap:1.5rem;">
    @forelse ($rubriques as $rubrique => $gestes)
        <section aria-labelledby="rubrique-{{ $loop->index }}">
            <h3 id="rubrique-{{ $loop->index }}" style="font-size:.875rem;font-weight:600;margin:0 0 .5rem;">{{ $rubrique }}</h3>
            <ul style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:.375rem;">
                @foreach ($gestes as $geste)
                    <li>
                        <x-filament::link
                            :href="$geste['url']"
                            :icon="$geste['icone']"
                            :target="$geste['nouvel_onglet'] ? '_blank' : null"
                            color="gray"
                        >
                            {{ $geste['libelle'] }}
                        </x-filament::link>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <p style="font-size:.875rem;margin:0;">Aucun geste n'est possible pour cet auditeur avec vos droits.</p>
    @endforelse

    <p style="font-size:.875rem;margin:0;">
        Chaque geste ouvre la fiche avec sa fenêtre déjà affichée. La spécialité, les versements et les reçus se modifient dans les onglets de la fiche.
        <x-filament::link :href="$fiche">Ouvrir la fiche</x-filament::link>
    </p>
</div>
