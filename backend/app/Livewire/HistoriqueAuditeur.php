<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Resources\AuditeurResource;
use App\Filament\Resources\CandidatureResource;
use App\Models\Auditeur;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Onglet « Historique » de la fiche d'un auditeur, chargé après la fiche (rapidité, 01/12/2026) : la fiche
 * ne lit plus le journal à son ouverture (11 Ko et une dizaine de requêtes en moins). Description, auteur et date
 * seulement : les propriétés du journal ne sont pas affichées. Les entrées du dossier de candidature
 * ne s'affichent qu'à qui peut ouvrir ce dossier.
 */
final class HistoriqueAuditeur extends Component
{
    public Auditeur $auditeur;

    public function mount(Auditeur $auditeur): void
    {
        abort_unless(AuditeurResource::canView($auditeur), 403);
        $this->auditeur = $auditeur;
    }

    public function placeholder(): View
    {
        return view('livewire.chargement', ['libelle' => 'Chargement de l\'historique…']);
    }

    public function render(): View
    {
        $dossier = $this->auditeur->candidature;
        $avecDossier = $dossier !== null && CandidatureResource::canAccess() && CandidatureResource::canView($dossier);

        return view('livewire.historique-auditeur', ['entrees' => $this->auditeur->historique(100, $avecDossier)]);
    }
}
