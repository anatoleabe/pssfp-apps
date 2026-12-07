<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Resources\ArchiveAcmaResource\ReleveHistoriqueActions;
use App\Filament\Resources\AuditeurResource;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\Auditeur;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\DocumentsHistoriques;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /** Relevé de notes d'une année de cet auditeur (lot 15e) : mêmes droits et préalables que depuis la fiche d'archive. */
    public function releve(string $inscription): ?StreamedResponse
    {
        return ReleveHistoriqueActions::telecharger($this->cible($inscription));
    }

    /** Aperçu du même relevé, filigrané, avant sa délivrance. */
    public function apercu(string $inscription): ?StreamedResponse
    {
        return ReleveHistoriqueActions::telechargerApercu($this->cible($inscription));
    }

    private function cible(string $inscription): AcmaInscription
    {
        abort_unless((bool) auth()->user()?->can(DocumentsHistoriques::PERMISSION), 403);
        $cible = AcmaInscription::query()->where('uuid', $inscription)
            ->whereHas('dossier', fn ($d) => $d->where('auditeur_id', $this->auditeur->id)->whereNull('retire_de_la_source_at'))->first();
        abort_if($cible === null, 404);

        return $cible;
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

        return view('livewire.notes-acma-auditeur', ['dossiers' => $dossiers, 'peutDelivrer' => (bool) auth()->user()?->can(DocumentsHistoriques::PERMISSION)]);
    }
}
