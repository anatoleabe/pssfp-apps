<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Resources\AuditeurResource;
use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Services\Acma\ArchivesAcma;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Notes d'ACMA d'un auditeur lié, par année et par UE (lot 15e, §5.2), dans la section « Historique ACMA » de sa
 * fiche. Chargées après la fiche, comme l'historique : la fiche ne s'alourdit pas. Lecture seule ; les lignes
 * disparues de la source ne sont pas montrées. Une note en conflit (fiches fusionnées) est signalée.
 */
final class NotesAcmaAuditeur extends Component
{
    public Auditeur $auditeur;

    public function mount(Auditeur $auditeur): void
    {
        abort_unless(AuditeurResource::canView($auditeur) && (bool) auth()->user()?->can(ArchivesAcma::CONSULTER), 403);
        $this->auditeur = $auditeur;
    }

    public function placeholder(): View
    {
        return view('livewire.chargement', ['libelle' => 'Chargement des notes d\'ACMA…']);
    }

    public function render(): View
    {
        $vivantes = fn ($q) => $q->whereNull('retire_de_la_source_at');
        $dossiers = AcmaDossier::query()->where('auditeur_id', $this->auditeur->id)->whereNull('retire_de_la_source_at')
            ->with([
                'complements.auteur:id,name',
                'inscriptions' => fn ($q) => $vivantes($q)->orderBy('annee')->orderBy('niveau_acma'),
                'inscriptions.resultats' => fn ($q) => $vivantes($q)->with('unite'),
            ])
            ->get();

        return view('livewire.notes-acma-auditeur', ['dossiers' => $dossiers]);
    }
}
