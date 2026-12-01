<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Resources\ArchiveAcmaResource;
use App\Filament\Resources\AuditeurResource;
use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Services\Lmd\PermissionsLmd;
use App\Services\Lmd\ProfilAcademique;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Onglet « Profil académique » (spec du profil académique, étape 3) de la fiche d'un auditeur ou de la fiche d'archive
 * d'un ancien. Présente le profil calculé, ne calcule rien. Chargé après la fiche. Le rang n'est montré qu'ici (P6).
 */
final class ProfilAcademiqueVue extends Component
{
    public ?Auditeur $auditeur = null;

    public ?AcmaDossier $dossier = null;

    public function mount(?Auditeur $auditeur = null, ?AcmaDossier $dossier = null): void
    {
        // Livewire résout un paramètre typé absent par le conteneur (modèle vide) : seul un enregistrement existant compte.
        $auditeur = $auditeur?->exists ? $auditeur : null;
        $dossier = $dossier?->exists ? $dossier : null;
        $utilisateur = auth()->user();
        if ($auditeur !== null) {
            // Administrateur et scolarité ; ni le point focal ni l'enseignant (proposition du 01/12/2026, accès).
            abort_unless(AuditeurResource::canView($auditeur)
                && ((bool) $utilisateur?->can(PermissionsLmd::CONSULTER) || (bool) $utilisateur?->can(PermissionsLmd::RELEVES_PROFILS)), 403);
        } else {
            abort_if($dossier === null, 404);
            abort_unless(ArchiveAcmaResource::canView($dossier), 403);
        }
        $this->auditeur = $auditeur;
        $this->dossier = $dossier;
    }

    public function placeholder(): View
    {
        return view('livewire.chargement', ['libelle' => 'Calcul du profil académique…']);
    }

    public function render(ProfilAcademique $service): View
    {
        $profil = $this->auditeur !== null ? $service->pourAuditeur($this->auditeur) : $service->pourDossierArchive($this->dossier);

        return view('livewire.profil-academique', ['profil' => $profil, 'formation' => (string) config('formation.intitule')]);
    }
}
