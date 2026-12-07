<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchiveAcmaResource\Pages;

use App\Filament\Resources\ArchiveAcmaResource;
use App\Filament\Resources\ArchiveAcmaResource\ArchiveAcmaActions;
use App\Filament\Resources\ArchiveAcmaResource\ImportDecisionsPvActions;
use App\Filament\Resources\ArchiveAcmaResource\ReleveSerieActions;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

/** Liste des dossiers d'archive ACMA, import des décisions des PV et relevés d'une année (lot 15e), classeurs de la reprise (privés, journalisés). */
class ListArchivesAcma extends ListRecords
{
    protected static string $resource = ArchiveAcmaResource::class;

    public function getSubheading(): ?string
    {
        return 'Dossiers repris d\'ACMA (2013-2014 à 2025-2026), en lecture seule. Visibles de l\'administration seule.';
    }

    protected function getHeaderActions(): array
    {
        return [
            ImportDecisionsPvActions::groupe(),
            ReleveSerieActions::groupe(),
            ArchiveAcmaActions::classeur('classeurRapprochement', 'Cas à arbitrer (classeur)', 'rapprochement-', ArchiveAcmaActions::PERMISSION_CLASSEUR_RAPPROCHEMENT),
            ArchiveAcmaActions::classeur('classeurEcarts', 'Écarts 2026-2027 (classeur)', 'ecarts-2026-2027-', ArchiveAcmaActions::PERMISSION_CLASSEUR_ECARTS),
        ];
    }

    /** Aperçu de l'import d'un PV, ouvert par « Importer un PV » (lot 15e). */
    public function confirmerImportPvAction(): Action
    {
        return ImportDecisionsPvActions::confirmer();
    }

    /** Aperçu des relevés d'une année, ouvert par « Produire les relevés d'une année » (lot 15e, §5.5). */
    public function confirmerRelevesAnneeAction(): Action
    {
        return ReleveSerieActions::confirmer();
    }
}
