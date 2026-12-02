<?php

declare(strict_types=1);

use App\Filament\Resources\ArchiveAcmaResource\Pages\ViewArchiveAcma;
use App\Filament\Resources\AuditeurResource\Pages\ViewAuditeur;
use App\Livewire\ProfilAcademiqueVue;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\Auditeur;
use App\Models\DocumentDelivre;
use App\Models\User;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\Reprise\GelArchive;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Support\CandidatureObjectStorage;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Acma\TransitAcma;

uses()->group('lmd', 'acma');

/* Profil académique, étape 3 : onglet de la fiche de l'auditeur et de la fiche d'archive (jeu fictif de la reprise). */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake(CandidatureObjectStorage::DISK);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->seed(RolePermissionSeeder::class);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole($role));
    $this->lie = Auditeur::factory()->create();
    matriculeDeTest($this->lie->candidature, ['matricule' => '90EFP001', 'nom' => 'ALPHA', 'prenom' => 'Béta', 'epouse' => null, 'date_naissance' => '1985-03-12']);
    TransitAcma::construire();
    app(RepriseAcma::class)->executer(($this->compte)('admin'), null, true);
});

it('montre le profil à l\'administrateur et à la scolarité, avec ses années, ses crédits et l\'avertissement indicatif', function (string $role): void {
    $this->actingAs(($this->compte)($role));

    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])
        ->assertOk()
        ->assertSee('Diplômes suivis')
        ->assertSee('60 crédits capitalisés sur 60')
        ->assertSee('Master 2 · ACFP')
        ->assertSee('Sans décision')
        ->assertSee('Indicatif, d\'après les crédits capitalisés : la décision du jury prime.', false)
        ->assertSee('Archive ACMA')
        ->assertSee('FP101')
        ->assertDontSee('90EFP014');
})->with(['admin', 'scolarite_responsable', 'scolarite_agent']);

it('refuse le profil au point focal et à l\'enseignant', function (string $role): void {
    $this->actingAs(($this->compte)($role));

    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertForbidden();
})->with(['point_focal', 'enseignant']);

it('refuse le profil à qui voit la fiche sans droit au profil, et le donne à qui ne peut que délivrer les relevés', function (): void {
    // Le service financier voit la fiche de l'auditeur (module Scolarité) mais n'a aucun droit LMD.
    $this->actingAs(($this->compte)('service_financier'));
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertForbidden();
    Livewire::test(ViewAuditeur::class, ['record' => $this->lie->getRouteKey()])->assertOk()->assertDontSee('Profil académique');

    $delivreur = tap(User::factory()->create(['email' => 'delivreur-'.Str::random(6).'@pssfp.local']))->givePermissionTo(['view_auditeur', 'lmd.releves_profils_delivrer']);
    $this->actingAs($delivreur);
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertOk()->assertSee('Diplômes suivis');
});

it('refuse le profil d\'une fiche d\'archive sans accès à l\'archive, et répond 404 sans fiche', function (): void {
    $this->actingAs(tap(User::factory()->create(['email' => 'lmd-'.Str::random(6).'@pssfp.local']))->givePermissionTo(['lmd.consulter']));

    Livewire::test(ProfilAcademiqueVue::class, ['dossier' => AcmaDossier::query()->where('matricule', '90EFP015')->firstOrFail()])->assertForbidden();
    Livewire::test(ProfilAcademiqueVue::class)->assertNotFound();
});

it('montre le profil d\'un ancien sans compte depuis sa fiche d\'archive, note absente comprise', function (): void {
    $this->actingAs(($this->compte)('scolarite_responsable'));

    Livewire::test(ProfilAcademiqueVue::class, ['dossier' => AcmaDossier::query()->where('matricule', '90EFP015')->firstOrFail()])
        ->assertOk()
        ->assertSee('09/09/1988')->assertDontSee('ALPHA')
        ->assertSee(e('Aucune note disponible pour cette année.'), false)
        ->assertSee(e('Décision non enregistrée : à transcrire du PV signé.'), false);
});

it('ajoute l\'onglet aux deux fiches, chargé après elles', function (): void {
    $this->actingAs(($this->compte)('admin'));

    Livewire::test(ViewAuditeur::class, ['record' => $this->lie->getRouteKey()])->assertOk()->assertSee('Profil académique');
    Livewire::test(ViewArchiveAcma::class, ['record' => AcmaDossier::query()->where('matricule', '90EFP016')->firstOrFail()->getRouteKey()])
        ->assertOk()->assertSee('Profil académique');
});

it('propose les PDF du profil au seul détenteur du droit de délivrance, avec le motif tant qu\'ils sont indisponibles', function (): void {
    $this->actingAs(($this->compte)('scolarite_responsable'));
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertDontSee('Profil synthétique (PDF)')->assertDontSee('non délivrable');

    $this->actingAs(($this->compte)('admin'));
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])
        ->assertSee('Profil non délivrable pour l\'instant', false)->assertSee('pas encore gelée')->assertDontSee('Profil synthétique (PDF)');

    app(GelArchive::class)->geler(($this->compte)('admin'));
    app(ArchivesAcma::class)->transcrireDecision(AcmaInscription::query()->where('cle_source', '90EFP001|2025-2026|AUCO5')->firstOrFail(),
        'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', ($this->compte)('scolarite_responsable'));

    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])
        ->assertSee('Profil synthétique (PDF)')->assertSee('Profil détaillé (PDF)')
        ->call('telecharger', DocumentDelivre::PROFIL_DETAILLE)
        ->assertFileDownloaded('profil-PD-'.now('Africa/Douala')->format('Y').'-000001.pdf');
});
