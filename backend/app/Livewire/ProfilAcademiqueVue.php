<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Resources\ArchiveAcmaResource;
use App\Filament\Resources\AuditeurResource;
use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Models\DocumentDelivre;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\DocumentsProfil;
use App\Services\Lmd\PermissionsLmd;
use App\Services\Lmd\ProfilAcademique;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /** Profil synthétique ou détaillé (étape 4) : droit de délivrance (P2) ; même document tant que rien ne change. */
    public function telecharger(string $type): ?StreamedResponse
    {
        abort_unless(in_array($type, DocumentDelivre::PROFILS, true), 404);
        abort_unless((bool) auth()->user()?->can(DocumentsProfil::PERMISSION), 403);
        try {
            $document = app(DocumentsProfil::class)->obtenir($type, $this->auditeur ?? $this->dossier, auth()->user());
            $pdf = app(DocumentsOfficiels::class)->contenu($document);
            activity('lmd')->causedBy(auth()->user())->performedOn($document)->event('document_consulte')
                ->withProperties(['numero' => $document->numero])->log('Profil académique téléchargé depuis l\'onglet');
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->danger()->title('Profil indisponible')->body($e->getMessage())->send();

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'profil-'.$document->numero.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Aperçu filigrané du profil : mêmes droits et contrôles que la délivrance, sauf le gel de l'archive. */
    public function apercu(string $type): ?StreamedResponse
    {
        abort_unless(in_array($type, DocumentDelivre::PROFILS, true), 404);
        abort_unless((bool) auth()->user()?->can(DocumentsProfil::PERMISSION), 403);
        try {
            $pdf = app(DocumentsProfil::class)->apercu($type, $this->auditeur ?? $this->dossier, auth()->user());
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->danger()->title('Aperçu indisponible')->body($e->getMessage())->send();

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'apercu-'.str_replace('_', '-', $type).'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(ProfilAcademique $service): View
    {
        $profil = $this->auditeur !== null ? $service->pourAuditeur($this->auditeur) : $service->pourDossierArchive($this->dossier);
        $peutDelivrer = (bool) auth()->user()?->can(DocumentsProfil::PERMISSION);

        $indisponibilite = $peutDelivrer && ! $profil->vide() ? app(DocumentsProfil::class)->indisponibilite($this->auditeur ?? $this->dossier) : null;

        return view('livewire.profil-academique', [
            'profil' => $profil, 'formation' => (string) config('formation.intitule'), 'peutDelivrer' => $peutDelivrer,
            'indisponibilite' => $indisponibilite,
            // Délivrable, il a un aperçu ; sinon, seul le gel manquant n'empêche pas l'aperçu.
            'apercuPossible' => $peutDelivrer && ! $profil->vide()
                && ($indisponibilite === null || app(DocumentsProfil::class)->apercuIndisponible($this->auditeur ?? $this->dossier) === null),
        ]);
    }

    private function autoriser(): void
    {
        abort_if($this->auditeur === null && $this->dossier === null, 404);
        $fiche = $this->auditeur !== null ? AuditeurResource::canView($this->auditeur) : ArchiveAcmaResource::canView($this->dossier);
        abort_unless($fiche && self::peutVoirProfil(), 403);
    }
}
