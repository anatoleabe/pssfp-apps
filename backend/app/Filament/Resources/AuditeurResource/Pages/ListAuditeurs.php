<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditeurResource\Pages;

use App\Filament\Resources\AuditeurResource;
use App\Filament\Resources\CandidatureResource\LettresSigneesActions;
use App\Models\BaremeScolarite;
use App\Models\InscriptionAnnuelle;
use App\Services\Scolarite\AnneeEnCours;
use App\Services\Scolarite\CriteresListe;
use App\Services\Scolarite\LibelleSituation;
use App\Services\Scolarite\RegistreVersements;
use App\Services\Scolarite\SituationFinanciereExcel;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAuditeurs extends ListRecords
{
    protected static string $resource = AuditeurResource::class;

    /** Vue de la liste avec le sélecteur d'année à côté des onglets, hors de la barre d'onglets (rôle tablist). */
    protected static string $view = 'filament.scolarite.liste-auditeurs';

    public const ONGLET_NON_INSCRITS = 'non_inscrits';

    /** Choix « Toutes les années » du sélecteur (lot 15e). */
    public const TOUTES = 'toutes';

    /** Année académique choisie devant les onglets (lot 15e, 01/12/2026) : l'année en cours par défaut. */
    #[Url(as: 'annee')]
    public ?string $annee = null;

    public function mount(): void
    {
        // Avant parent::mount() : il range l'onglet par défaut d'après les onglets, qui dépendent de l'année.
        $this->annee = self::normaliser($this->annee);
        parent::mount();
    }

    public function updatedAnnee(): void
    {
        $this->annee = self::normaliser($this->annee);
        unset($this->cachedTabs);
        if (! array_key_exists((string) $this->activeTab, $this->getCachedTabs())) {
            $this->activeTab = 'tous';
        }
        $this->resetPage();
    }

    /** Null pour « Toutes les années ». */
    public function anneeChoisie(): ?string
    {
        return $this->annee === self::TOUTES ? null : $this->annee;
    }

    /**
     * Années des inscriptions, de la plus récente à la plus ancienne (l'année en cours toujours présente), puis « Toutes ».
     *
     * @return array<string, string>
     */
    public static function optionsAnnees(): array
    {
        $annees = InscriptionAnnuelle::query()->distinct()->pluck('annee_academique')
            ->push(AnneeEnCours::annee())->filter()->unique()->sortDesc()->values();

        return $annees->combine($annees)->put(self::TOUTES, 'Toutes les années')->all();
    }

    /** Une valeur illisible (adresse modifiée à la main) revient à l'année en cours. */
    private static function normaliser(?string $annee): ?string
    {
        return $annee === self::TOUTES || (is_string($annee) && AnneeEnCours::valide($annee)) ? $annee : AnneeEnCours::annee();
    }

    protected function getHeaderActions(): array
    {
        return [
            LettresSigneesActions::deposerLot(AuditeurResource::gardeAdmissions(Action::make('deposerLettresSignees'))),
            Action::make('exporterSituation')
                ->label('Exporter la situation (Excel)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => (bool) auth()->user()?->can(RegistreVersements::PERMISSION_EXPORT))
                // Avant le téléchargement (30/11/2026) : ce que contiendra le fichier.
                ->requiresConfirmation()
                ->modalIcon('heroicon-o-table-cells')
                ->modalHeading('Exporter la situation financière')
                ->modalDescription(fn (): string => $this->descriptionExport())
                ->modalSubmitActionLabel('Télécharger le fichier Excel')
                ->action(function (): StreamedResponse {
                    abort_unless(auth()->user()?->can(RegistreVersements::PERMISSION_EXPORT), 403);
                    // Mêmes onglet, filtres et recherche que la liste affichée.
                    $auditeurs = $this->getFilteredSortedTableQuery()->get();
                    activity('scolarite')->causedBy(auth()->user())->event('situation_exportee')
                        ->withProperties(['lignes' => $auditeurs->count()])->log('Situation financière exportée');
                    $contenu = app(SituationFinanciereExcel::class)->generer($auditeurs, $this->exporteAvecAvance(), $this->exporteParPalier());

                    return response()->streamDownload(function () use ($contenu): void {
                        echo $contenu;
                    }, 'situation-auditeurs-'.now('Africa/Douala')->format('Y-m-d').'.xlsx', [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ]);
                }),
        ];
    }

    /**
     * Onglets par inscription de l'année choisie (30/11/2026, année choisie depuis le lot 15e) : tous les inscrits, par
     * niveau, puis ceux qui n'ont pas d'inscription cette année-là. Avec « Toutes les années » : tous les auditeurs, et
     * le niveau de la dernière inscription. Les filtres et la recherche s'ajoutent à l'onglet.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if ($this->annee === null) {
            return [];
        }
        $annee = $this->anneeChoisie();
        $onglets = ['tous' => self::onglet('Tous', $annee === null ? null : fn (Builder $query): Builder => $query->whereHas('inscriptions', fn (Builder $i) => $i->where('annee_academique', $annee)))];
        foreach (array_keys(BaremeScolarite::NIVEAUX) as $niveau) {
            $onglets[strtolower($niveau)] = self::onglet('Inscrits en '.$niveau, $annee === null
                ? fn (Builder $query): Builder => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->where('niveau', $niveau))
                : self::inscrits($annee, $niveau));
        }
        if ($annee !== null) {
            $onglets[self::ONGLET_NON_INSCRITS] = self::onglet('Non inscrits en '.$annee,
                fn (Builder $query): Builder => $query->whereDoesntHave('inscriptions', fn (Builder $i) => $i->where('annee_academique', $annee)))
                ->badgeColor('warning');
        }

        return $onglets;
    }

    /** @param  (Closure(Builder): Builder)|null  $requete */
    private static function onglet(string $libelle, ?Closure $requete): Tab
    {
        $onglet = Tab::make($libelle);

        return $requete === null ? $onglet : $onglet->modifyQueryUsing($requete)
            ->badge(fn (): int => $requete(AuditeurResource::getEloquentQuery())->count());
    }

    /** @return Closure(Builder): Builder */
    private static function inscrits(string $annee, string $niveau): Closure
    {
        return fn (Builder $query): Builder => $query->whereHas('inscriptions', fn (Builder $i) => $i->where('annee_academique', $annee)->where('niveau', $niveau));
    }

    /** Sous un filtre par palier (droits d'inscription soldés ou non, 1re ou 2e tranche non soldée), sans l'avance (07/12/2026). */
    public function exporteAvecAvance(): bool
    {
        return ! $this->exporteParPalier();
    }

    /** Sous un filtre par palier, l'export ajoute le dû, le payé et le reste de l'inscription et des tranches. */
    public function exporteParPalier(): bool
    {
        // « Inscription non soldée » de la liste correspond à CriteresListe::INSCRIPTION_NON_SOLDEE des listes PDF.
        return in_array($this->tableFilters['situation']['value'] ?? null, [...CriteresListe::PAR_PALIER, LibelleSituation::NON_SOLDEE], true);
    }

    private function descriptionExport(): string
    {
        $lignes = $this->getFilteredSortedTableQuery()->count();
        $onglet = $this->activeTab !== null && $this->activeTab !== 'tous' ? ($this->getCachedTabs()[$this->activeTab] ?? null)?->getLabel() : null;
        $filtres = collect($this->getTable()->getFilters())
            ->flatMap(fn ($filtre): array => $filtre->getIndicators())
            ->map(fn ($indicateur): string => (string) $indicateur->getLabel())
            ->all();
        $criteres = array_values(array_filter([
            $onglet,
            $this->anneeChoisie() !== null ? 'Année '.$this->anneeChoisie() : null,
            ...$filtres,
            filled($this->getTableSearch()) ? 'recherche « '.$this->getTableSearch().' »' : null,
        ]));

        if ($lignes === 0) {
            return 'Aucun auditeur dans la liste affichée : le fichier sera vide.';
        }

        return ($lignes === 1 ? '1 auditeur' : $lignes.' auditeurs').', comme la liste affichée'
            .($criteres === [] ? ' (sans filtre)' : ' : '.implode(' · ', $criteres)).'. '
            .'Colonnes : '.implode(', ', SituationFinanciereExcel::entetes($this->exporteAvecAvance(), $this->exporteParPalier())).'. Ni téléphone ni e-mail.';
    }
}
