{{-- Profil académique (spec du profil académique, étape 3). Présentation seule : tout vient de App\Support\Profil\Profil. --}}
@php
    use App\Support\Profil\LigneUe;
    use App\Support\Profil\Tranche;

    $note = fn (?float $n): string => $n === null ? 'non saisie' : number_format($n, 2, ',', ' ');
    $valeur = fn (?float $n): string => $n === null ? 'non disponible' : number_format($n, 2, ',', ' ');
    $validation = fn (LigneUe $u): string => match ($u->mode) {
        LigneUe::ACQUISE => 'CA',
        LigneUe::JURY => 'CA (jury)',
        LigneUe::CAPITALISEE => 'Capitalisée'.($u->anneeAcquisition ? ' en '.$u->anneeAcquisition : ''),
        LigneUe::CONFLIT => 'En conflit',
        default => 'NC',
    };
    $niveau = fn (Tranche $t): string => $t->niveau.($t->optionLibelle ? ' · '.$t->optionLibelle : '');
    // Tiret lu « non disponible » par les lecteurs d'écran (WCAG 1.3.1).
    $absent = '<span aria-hidden="true">—</span><span class="sr-only">non disponible</span>';
    $libelleDiplome = fn ($d): string => $d->niveau === 'M1' ? 'Master 1 · tronc commun' : 'Master 2 · '.($d->optionLibelle ?? $d->option ?? 'option inconnue');
@endphp
<div class="space-y-6 text-sm">
    @if ($profil->vide())
        <p class="text-gray-500 dark:text-gray-400">Aucune année d'études connue sur la plateforme ni dans l'archive ACMA.</p>
    @else
        <section aria-labelledby="profil-identite" class="space-y-1">
            <h3 id="profil-identite" class="text-base font-semibold">{{ $profil->identite['nom'] }}</h3>
            <p class="text-gray-500 dark:text-gray-400">
                {{ $profil->identite['matricule'] ?? 'Matricule non disponible' }}
                · né(e) le {{ $profil->identite['naissance'] ?? 'non disponible' }}{{ $profil->identite['lieu'] ? ' à '.$profil->identite['lieu'] : '' }}
                · {{ $profil->identite['nationalite'] ?? 'nationalité non disponible' }}
                · 1re inscription {{ $profil->identite['premiere_inscription'] }}
            </p>
            <p>{{ $formation }}</p>
            @if ($peutDelivrer)
                @if ($indisponibilite)
                    <p class="mt-2"><strong>Profil non délivrable pour l'instant :</strong> {{ $indisponibilite }}</p>
                @else
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ([\App\Models\DocumentDelivre::PROFIL_SYNTHETIQUE => 'Profil synthétique (PDF)', \App\Models\DocumentDelivre::PROFIL_DETAILLE => 'Profil détaillé (PDF)'] as $type => $libelle)
                            <x-filament::button size="sm" color="gray" icon="heroicon-o-document-arrow-down" wire:click="telecharger('{{ $type }}')"
                                wire:loading.attr="disabled" wire:target="telecharger('{{ $type }}')">{{ $libelle }}</x-filament::button>
                        @endforeach
                    </div>
                @endif
                @if ($apercuPossible)
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ([\App\Models\DocumentDelivre::PROFIL_SYNTHETIQUE => 'Aperçu du profil synthétique', \App\Models\DocumentDelivre::PROFIL_DETAILLE => 'Aperçu du profil détaillé'] as $type => $libelle)
                            <x-filament::button size="sm" color="gray" icon="heroicon-o-eye" wire:click="apercu('{{ $type }}')"
                                wire:loading.attr="disabled" wire:target="apercu('{{ $type }}')">{{ $libelle }}</x-filament::button>
                        @endforeach
                    </div>
                @endif
            @endif
        </section>

        <section aria-labelledby="profil-diplomes">
            <h3 id="profil-diplomes" class="text-base font-semibold">Diplômes suivis</h3>
            <ul role="list" class="mt-2 grid gap-4">
                @foreach ($profil->diplomes as $d)
                    @php $decision = $d->derniereDecision(); @endphp
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <h4 class="font-semibold">{{ $libelleDiplome($d) }}</h4>
                        <label class="mt-1 block" for="profil-credits-{{ $loop->index }}">
                            {{ $d->creditsCapitalises }} crédits capitalisés sur {{ $d->creditsRequis }}
                        </label>
                        @if ($d->completeParLeJury())
                            <p class="text-gray-500 dark:text-gray-400">Dont {{ $d->creditsDesUes }} crédits d'UE validées ; complété par la décision du jury.</p>
                        @endif
                        <progress id="profil-credits-{{ $loop->index }}" max="{{ $d->creditsRequis }}" value="{{ min($d->creditsCapitalises, $d->creditsRequis) }}" class="w-full">
                            {{ $d->creditsCapitalises }} / {{ $d->creditsRequis }}
                        </progress>
                        <p class="text-gray-500 dark:text-gray-400">
                            Dernière décision : {{ $decision ? $decision->decisionLibelle.' ('.$decision->annee.')' : 'aucune décision de jury' }}
                            @if (isset($profil->moyennesCycle[$d->cle]))
                                · Moyenne de cycle : {{ $valeur($profil->moyennesCycle[$d->cle]) }}
                            @endif
                        </p>
                        @if ($d->uesRestantes !== [] && $d->creditsRestants() > 0)
                            <details class="mt-1">
                                <summary class="cursor-pointer">Reste à capitaliser : {{ $d->creditsRestants() }} crédits</summary>
                                <ul class="mt-1 list-disc" style="padding-inline-start: 1.25rem">
                                    @foreach ($d->uesRestantes as $u)
                                        <li><span class="font-mono">{{ $u->code }}</span> {{ $u->intitule }} ({{ $u->credits ?? '?' }} cr.)</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        <section aria-labelledby="profil-eligibilites">
            <h3 id="profil-eligibilites" class="text-base font-semibold">Éligibilités</h3>
            <p class="text-gray-500 dark:text-gray-400">Indicatif, d'après les crédits capitalisés : la décision du jury prime.</p>
            <ul class="mt-1 list-disc" style="padding-inline-start: 1.25rem">
                <li>Passage en Master 2 : {{ $profil->eligibilites['passage_m2'] ? 'oui' : 'non' }}</li>
                @foreach ($profil->diplomes as $d)
                    @continue(! array_key_exists($d->cle, $profil->eligibilites['soutenance']))
                    <li>{{ $libelleDiplome($d) }} : soutenance {{ $profil->eligibilites['soutenance'][$d->cle] ? 'oui' : 'non' }} · diplôme {{ ($profil->eligibilites['diplome'][$d->cle] ?? false) ? 'oui' : 'non' }}</li>
                @endforeach
            </ul>
        </section>

        <section aria-labelledby="profil-annees">
            <h3 id="profil-annees" class="text-base font-semibold">Années d'études</h3>
            {{-- Zone défilante atteignable au clavier (WCAG 2.1.1) quand le tableau dépasse la largeur. --}}
            <div class="mt-2 overflow-x-auto" tabindex="0" role="region" aria-labelledby="profil-annees">
                <table class="w-full text-start">
                    <caption class="sr-only">Résultats par année, niveau et option</caption>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            <th scope="col" class="py-1 pe-3 text-start font-semibold">Année</th>
                            <th scope="col" class="py-1 pe-3 text-start font-semibold">Niveau · option</th>
                            <th scope="col" class="py-1 pe-3 text-end font-semibold">Moyenne</th>
                            <th scope="col" class="py-1 pe-3 text-end font-semibold">MGP / 4</th>
                            <th scope="col" class="py-1 pe-3 text-end font-semibold">Crédits</th>
                            <th scope="col" class="py-1 pe-3 text-start font-semibold">Mention</th>
                            <th scope="col" class="py-1 pe-3 text-start font-semibold">Décision</th>
                            <th scope="col" class="py-1 pe-3 text-end font-semibold">Rang</th>
                            <th scope="col" class="py-1 text-start font-semibold">Source</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($profil->tranches as $t)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <th scope="row" class="whitespace-nowrap py-1 pe-3 text-start font-normal">{{ $t->annee }}</th>
                                <td class="py-1 pe-3">{{ $niveau($t) }}</td>
                                <td class="py-1 pe-3 text-end tabular-nums">{{ $valeur($t->moyenne) }}</td>
                                <td class="py-1 pe-3 text-end tabular-nums">{{ $valeur($t->mgp) }}</td>
                                <td class="py-1 pe-3 text-end tabular-nums">{!! $t->creditsAcquis ?? $absent !!}</td>
                                <td class="py-1 pe-3">{!! $t->mention !== null ? e($t->mention) : $absent !!}</td>
                                <td class="py-1 pe-3">
                                    {{ $t->decisionLibelle ?? 'non enregistrée' }}
                                    @if ($t->statut === Tranche::PROVISOIRE)
                                        {{-- Gris : le badge « warning » d'origine n'atteint pas 4,5:1 en mode clair (WCAG 1.4.3) ; le mot porte le sens. --}}
                                        <x-filament::badge color="gray" class="ms-1 inline-flex">Provisoire</x-filament::badge>
                                    @elseif ($t->statut === Tranche::SANS_DECISION)
                                        <x-filament::badge color="gray" class="ms-1 inline-flex">Sans décision</x-filament::badge>
                                    @endif
                                </td>
                                <td class="py-1 pe-3 text-end tabular-nums">{!! $t->rang ?? $absent !!}</td>
                                <td class="py-1">{{ $t->source === Tranche::PLATEFORME ? 'Plateforme' : 'Archive ACMA' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section aria-labelledby="profil-details" class="space-y-3">
        <h3 id="profil-details" class="text-base font-semibold">Détail par année</h3>
        @foreach ($profil->tranches as $t)
                <details>
                    <summary id="profil-annee-{{ $loop->index }}" class="cursor-pointer font-semibold">{{ $t->annee }} · {{ $niveau($t) }}</summary>
                    <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $t->provenance }}.</p>
                    @foreach ($t->signalements as $s)
                        <p class="mt-1 font-semibold">À noter : {{ $s }}</p>
                    @endforeach
                    @if ($t->semestres !== [])
                        <p class="mt-1">
                            @foreach ($t->semestres as $s)
                                {{ $s['semestre'] }} : {{ $valeur($s['moyenne']) }}, {{ mb_strtolower($s['decision']) }}@if (! $loop->last) · @endif
                            @endforeach
                        </p>
                    @endif
                    @if ($t->ues === [])
                        <p class="mt-1 text-gray-500 dark:text-gray-400">Aucune note disponible pour cette année.</p>
                    @else
                        <div class="mt-2 overflow-x-auto" tabindex="0" role="region" aria-labelledby="profil-annee-{{ $loop->index }}">
                            <table class="w-full text-start">
                                <caption class="sr-only">Unités d'enseignement, {{ $t->annee }} {{ $niveau($t) }}</caption>
                                <thead>
                                    <tr class="border-b border-gray-200 dark:border-white/10">
                                        <th scope="col" class="py-1 pe-3 text-start font-semibold">Code</th>
                                        <th scope="col" class="py-1 pe-3 text-start font-semibold">Intitulé</th>
                                        <th scope="col" class="py-1 pe-3 text-end font-semibold">Crédits</th>
                                        <th scope="col" class="py-1 pe-3 text-end font-semibold">Note / 20</th>
                                        <th scope="col" class="py-1 pe-3 text-start font-semibold">Grade</th>
                                        <th scope="col" class="py-1 pe-3 text-start font-semibold">Semestre</th>
                                        <th scope="col" class="py-1 pe-3 text-start font-semibold">Session</th>
                                        <th scope="col" class="py-1 text-start font-semibold">Validation</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($t->ues as $u)
                                        <tr class="border-b border-gray-100 dark:border-white/5">
                                            <th scope="row" class="py-1 pe-3 text-start font-mono font-normal">{{ $u->code }}</th>
                                            <td class="py-1 pe-3">{{ $u->intitule }}@if ($u->intituleEn) <span lang="en" class="text-gray-500 dark:text-gray-400">({{ $u->intituleEn }})</span>@endif</td>
                                            <td class="py-1 pe-3 text-end tabular-nums">{!! $u->credits ?? $absent !!}</td>
                                            <td class="py-1 pe-3 text-end tabular-nums">{{ $note($u->note) }}</td>
                                            <td class="py-1 pe-3">{!! $u->grade !== null ? e($u->grade) : $absent !!}</td>
                                            <td class="py-1 pe-3">{{ $u->semestre }}</td>
                                            <td class="py-1 pe-3">{{ $u->session }}</td>
                                            <td class="py-1">{{ $validation($u) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </details>
        @endforeach
        </section>
    @endif
</div>
