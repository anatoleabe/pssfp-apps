<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditeurResource\Pages;

use App\Filament\Resources\AuditeurResource;
use App\Filament\Resources\CandidatureResource\LettresSigneesActions;
use App\Models\BaremeScolarite;
use App\Services\Scolarite\AnneeEnCours;
use App\Services\Scolarite\RegistreVersements;
use App\Services\Scolarite\SituationFinanciereExcel;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAuditeurs extends ListRecords
{
    protected static string $resource = AuditeurResource::class;

    public const ONGLET_NON_INSCRITS = 'non_inscrits';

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
                    $contenu = app(SituationFinanciereExcel::class)->generer($auditeurs);

                    return response()->streamDownload(function () use ($contenu): void {
                        echo $contenu;
                    }, 'situation-auditeurs-'.now('Africa/Douala')->format('Y-m-d').'.xlsx', [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ]);
                }),
        ];
    }

    /**
     * Onglets par inscription de l'année en cours (30/11/2026) : inscrits par niveau, puis ceux qui n'ont pas
     * d'inscription cette année (anciens non réinscrits, par exemple). Le filtre « Niveau » regarde, lui, la dernière
     * inscription, quelle que soit son année. Les filtres et la recherche s'ajoutent à l'onglet.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $annee = AnneeEnCours::annee();
        if ($annee === null) {
            return [];
        }
        $onglets = ['tous' => Tab::make('Tous')];
        foreach (BaremeScolarite::NIVEAUX as $niveau => $libelle) {
            $inscrits = self::inscrits($annee, $niveau);
            $onglets[strtolower($niveau)] = Tab::make('Inscrits en '.$niveau)
                ->modifyQueryUsing($inscrits)
                ->badge(fn (): int => $inscrits(AuditeurResource::getEloquentQuery())->count());
        }
        $nonInscrits = fn (Builder $query): Builder => $query->whereDoesntHave('inscriptions', fn (Builder $i) => $i->where('annee_academique', $annee));
        $onglets[self::ONGLET_NON_INSCRITS] = Tab::make('Non inscrits en '.$annee)
            ->modifyQueryUsing($nonInscrits)
            ->badge(fn (): int => $nonInscrits(AuditeurResource::getEloquentQuery())->count())
            ->badgeColor('warning');

        return $onglets;
    }

    /** @return Closure(Builder): Builder */
    private static function inscrits(string $annee, string $niveau): Closure
    {
        return fn (Builder $query): Builder => $query->whereHas('inscriptions', fn (Builder $i) => $i->where('annee_academique', $annee)->where('niveau', $niveau));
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
            ...$filtres,
            filled($this->getTableSearch()) ? 'recherche « '.$this->getTableSearch().' »' : null,
        ]));

        if ($lignes === 0) {
            return 'Aucun auditeur dans la liste affichée : le fichier sera vide.';
        }

        return ($lignes === 1 ? '1 auditeur' : $lignes.' auditeurs').', comme la liste affichée'
            .($criteres === [] ? ' (sans filtre)' : ' : '.implode(' · ', $criteres)).'. '
            .'Colonnes : '.implode(', ', SituationFinanciereExcel::ENTETES).'. Ni téléphone ni e-mail.';
    }
}
