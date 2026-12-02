<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditeurResource;

use App\Filament\Resources\AuditeurResource;
use App\Filament\Resources\AuditeurResource\Pages\ViewAuditeur;
use App\Models\Auditeur;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Illuminate\Contracts\View\View;

/**
 * Menu « ⋮ » d'une ligne de la liste des auditeurs (30/11/2026) : agir sans ouvrir la fiche d'abord.
 *
 * - « Enregistrer un versement » s'ouvre sur la liste même (geste le plus fréquent).
 * - « Toutes les actions » liste, par rubrique, les gestes du menu « Actions » de la fiche **possibles pour cet
 *   auditeur** : chacun ouvre la fiche avec le geste déjà lancé (`?action=…`). Les gestes ne sont évalués qu'à
 *   l'ouverture du panneau, pour un seul auditeur : la liste ne paie pas leurs contrôles ligne par ligne.
 */
final class MenuLigne
{
    public static function actions(): Tables\Actions\ActionGroup
    {
        return Tables\Actions\ActionGroup::make([
            AuditeurActions::enregistrerVersement(Tables\Actions\Action::make('enregistrerVersement')),
            Tables\Actions\Action::make('toutesActions')
                ->label('Toutes les actions')
                ->icon('heroicon-o-squares-2x2')
                ->visible(fn (Auditeur $record): bool => AuditeurResource::canView($record))
                ->slideOver()
                ->modalWidth(MaxWidth::Medium)
                ->modalHeading(fn (Auditeur $record): string => trim(mb_strtoupper((string) $record->candidature?->nom).' '.$record->candidature?->prenom))
                ->modalDescription(fn (Auditeur $record): ?string => $record->candidature?->matricule)
                ->modalContent(fn (Auditeur $record): View => view('filament.scolarite.actions-auditeur', [
                    'rubriques' => self::disponibles($record),
                    'fiche' => AuditeurResource::getUrl('view', ['record' => $record]),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Fermer'),
            Tables\Actions\ViewAction::make()->label('Ouvrir la fiche'),
        ])->label('Actions')->tooltip('Actions');
    }

    /**
     * Gestes possibles pour l'auditeur, par rubrique, dans l'ordre du menu de la fiche. Mêmes conditions que sur la fiche :
     * ce sont les mêmes gestes, rattachés au même enregistrement (l'auditeur, ou son dossier pour les gestes des admissions).
     *
     * @return array<string, list<array{libelle: string, icone: ?string, url: string, nouvel_onglet: bool}>>
     */
    public static function disponibles(Auditeur $auditeur): array
    {
        $fiche = AuditeurResource::getUrl('view', ['record' => $auditeur]);
        $rubriques = [];
        foreach (ViewAuditeur::rubriques() as $rubrique => $gestes) {
            foreach ($gestes as $geste) {
                ViewAuditeur::rattacherAuDossier($geste, $auditeur);
                if ($geste->isHidden() || $geste->isDisabled()) {
                    continue;
                }
                $url = $geste->getUrl();
                $rubriques[$rubrique][] = [
                    'libelle' => (string) $geste->getLabel(),
                    'icone' => $geste->getIcon(),
                    'url' => $url ?? $fiche.'?'.http_build_query(['action' => $geste->getName()]),
                    'nouvel_onglet' => $url !== null && $geste->shouldOpenUrlInNewTab(),
                ];
            }
        }

        return $rubriques;
    }
}
