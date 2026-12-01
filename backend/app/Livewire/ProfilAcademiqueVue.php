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
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Onglet « Profil académique » (spec du profil académique, étape 3) de la fiche d'un auditeur ou de la fiche d'archive
 * d'un ancien. Présente le profil calculé, ne calcule rien. Chargé après la fiche. Le rang n'est montré qu'ici (P6).
 *
 * Droit propre au profil, le même sur les deux fiches : il consolide la plateforme et l'archive, donc il exige
 * `lmd.consulter` ou `lmd.releves_profils_delivrer` (administrateur et scolarité ; ni point focal ni enseignant), en
 * plus de l'accès à la fiche affichée. Vérifié au montage et à chaque nouveau rendu.
 */
final class ProfilAcademiqueVue extends Component
{
    #[Locked]
    public ?Auditeur $auditeur = null;

    #[Locked]
    public ?AcmaDossier $dossier = null;

    /** Le droit au profil, indépendamment de la fiche : sert aussi à afficher l'onglet. */
    public static function peutVoirProfil(): bool
    {
        $utilisateur = auth()->user();

        return (bool) $utilisateur?->can(PermissionsLmd::CONSULTER) || (bool) $utilisateur?->can(PermissionsLmd::RELEVES_PROFILS);
    }

    public function mount(?Auditeur $auditeur = null, ?AcmaDossier $dossier = null): void
    {
        // Livewire résout un paramètre typé absent par le conteneur (modèle vide) : seul un enregistrement existant compte.
        $this->auditeur = $auditeur?->exists ? $auditeur : null;
        $this->dossier = $this->auditeur === null && $dossier?->exists ? $dossier : null;
        $this->autoriser();
    }

    public function hydrate(): void
    {
        $this->autoriser();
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

    private function autoriser(): void
    {
        abort_if($this->auditeur === null && $this->dossier === null, 404);
        $fiche = $this->auditeur !== null ? AuditeurResource::canView($this->auditeur) : ArchiveAcmaResource::canView($this->dossier);
        abort_unless($fiche && self::peutVoirProfil(), 403);
    }
}
