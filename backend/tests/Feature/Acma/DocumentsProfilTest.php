<?php

declare(strict_types=1);

use App\Livewire\ProfilAcademiqueVue;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\DocumentDelivre;
use App\Models\InscriptionAnnuelle;
use App\Models\Requete;
use App\Models\User;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\Reprise\GelArchive;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Services\Lmd\DemandesOfficielles;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\DocumentsProfil;
use App\Services\Lmd\ProfilAcademique;
use App\Services\Lmd\Requetes;
use App\Support\CandidatureObjectStorage;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\Acma\TransitAcma;

uses()->group('acma', 'lmd');

/* Profil académique, étape 4 : profils synthétique (PS-) et détaillé (PD-) délivrés, scellés (jeu fictif de la reprise). */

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
    $this->admin = ($this->compte)('admin');
    $this->responsable = ($this->compte)('scolarite_responsable');
    $this->service = app(DocumentsProfil::class);
    $this->geler = fn () => app(GelArchive::class)->geler(($this->compte)('admin'));
    $this->m2 = fn (): AcmaInscription => AcmaInscription::query()->where('cle_source', '90EFP001|2025-2026|AUCO5')->firstOrFail();
    $this->annee = now('Africa/Douala')->format('Y');
});

it('attend le gel de l\'archive et la décision de chaque année d\'archive avant de délivrer', function (): void {
    expect($this->service->indisponibilite($this->lie))->toContain('pas encore gelée');
    ($this->geler)();
    expect($this->service->indisponibilite($this->lie))->toBe('L\'année 2025-2026 (M2 · ACFP) n\'a pas de décision dans l\'archive : transcrivez celle du PV signé depuis la fiche d\'archive.');

    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    expect($this->service->indisponibilite($this->lie))->toBeNull();
});

it('délivre un profil synthétique scellé, vérifiable sans note, et rend le même tant que rien ne change', function (): void {
    ($this->geler)();
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    $document = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->admin);

    expect($document->numero)->toBe('PS-'.$this->annee.'-000001')
        ->and([$document->auditeur_id, $document->acma_dossier_id, $document->inscription_annuelle_id])->toBe([$this->lie->id, null, null])
        ->and($document->empreinte_donnees)->toHaveLength(64)
        ->and(hash('sha256', app(DocumentsOfficiels::class)->contenu($document)))->toBe($document->sha256)
        ->and(app(DocumentsOfficiels::class)->contenu($document))->toStartWith('%PDF')
        ->and($this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->admin)->id)->toBe($document->id);
    $this->getJson('/v1/documents/verification/'.$document->code_verification)->assertOk()
        ->assertJsonPath('data.libelle', 'Profil académique (synthèse)')->assertJsonPath('data.statut', 'authentique')
        ->assertJsonMissingPath('data.matricule')->assertJsonMissingPath('data.moyenne');
});

it('délivre une nouvelle édition quand les données changent, qui remplace l\'ancienne, révoquée mais vérifiable', function (): void {
    ($this->geler)();
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);
    $premier = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->admin);

    $this->lie->candidature->forceFill(['lieu_naissance' => 'Ville corrigée'])->save();
    $second = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie->refresh(), $this->admin);

    expect($second->numero)->toBe('PS-'.$this->annee.'-000002')
        ->and($second->empreinte_donnees)->not->toBe($premier->empreinte_donnees)
        ->and($premier->refresh()->estRevoque())->toBeTrue()
        ->and($premier->revoque_motif)->toBe('Remplacée par l\'édition PS-'.$this->annee.'-000002 (données mises à jour).');
    // L'ancienne reste vérifiable, comme révoquée ; une seule édition en vigueur.
    $this->getJson('/v1/documents/verification/'.$premier->code_verification)->assertOk()->assertJsonPath('data.statut', 'revoque');
    expect(DocumentDelivre::query()->where('type', DocumentDelivre::PROFIL_SYNTHETIQUE)->whereNull('revoque_at')->pluck('id')->all())->toBe([$second->id]);
});

it('compose le profil détaillé d\'une synthèse et d\'une page par année décidée, sans rang', function (): void {
    ($this->geler)();
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    $donnees = $this->service->donnees($this->lie);
    $html = view('pdf.lmd.profil-detaille', ['profil' => $donnees, 'numero' => 'PD-X', 'code' => 'X', 'url' => 'u', 'qr' => '', 'edite_le' => now()])->render();
    $document = $this->service->obtenir(DocumentDelivre::PROFIL_DETAILLE, $this->lie, $this->admin);

    expect($donnees['pages'])->toHaveCount(2)
        ->and(array_column($donnees['lignes'], 'decision'))->toBe(['Admis', 'Autorisé à soutenir'])
        ->and(array_column($donnees['diplomes'], 'capitalises'))->toBe([60, 44])
        ->and(substr_count($html, 'RELEVÉ DE NOTES'))->toBe(2)
        ->and($html)->toContain('PROFIL ACADÉMIQUE')->toContain('Le Doyen')->toContain('dont 22 d\'UE validées')
        ->not->toContain('Rang')
        ->and($document->numero)->toBe('PD-'.$this->annee.'-000001')
        ->and(app(DocumentsOfficiels::class)->contenu($document))->toStartWith('%PDF');
});

it('délivre le profil d\'un ancien sans compte, rattaché à son dossier d\'archive, une fois sa naissance sûre', function (): void {
    ($this->geler)();
    $dossier = AcmaDossier::query()->where('matricule', '90EFP016')->firstOrFail();
    $inscription = $dossier->inscriptions()->firstOrFail();
    app(ArchivesAcma::class)->transcrireDecision($inscription, 'admis', '13,10', false, 'PV n° 2/2025', 'PV de délibération signé du M2', $this->responsable);
    expect($this->service->indisponibilite($dossier))->toContain('Date de naissance incertaine');

    app(ArchivesAcma::class)->completerDateNaissance($dossier, '1975-06-01', 'Dossier papier', 'Date relevée sur l\'acte de naissance', $this->responsable);
    $document = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $dossier->refresh(), $this->admin);

    expect([$document->auditeur_id, $document->acma_dossier_id])->toBe([null, $dossier->id])
        ->and($this->service->donnees($dossier)['identite']['naissance'])->toBe('01/06/1975');
});

it('réserve la délivrance au droit « relevés et profils » et la base refuse un profil sans titulaire', function (): void {
    ($this->geler)();
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    expect(fn () => $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->responsable))->toThrow(AuthorizationException::class);
    expect(fn () => DB::transaction(fn () => DocumentDelivre::query()->create([
        'type' => DocumentDelivre::PROFIL_SYNTHETIQUE, 'numero' => 'PS-X', 'code_verification' => 'ABCDEFGHIJKL', 'titulaire' => 'X',
        'chemin' => 'x.pdf', 'sha256' => str_repeat('0', 64), 'empreinte_donnees' => str_repeat('0', 64), 'delivre_par' => $this->admin->id,
    ])))->toThrow(QueryException::class);
});

it('refuse le profil d\'un auditeur sorti de la formation, comme le relevé', function (): void {
    ($this->geler)();
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);
    $this->lie->forceFill(['statut' => Auditeur::STATUT_EXCLU])->save();

    expect($this->service->indisponibilite($this->lie->refresh()))->toBe('Aucun document n\'est délivré à un auditeur sorti de la formation (abandon ou exclusion).');
});

it('remplace le profil délivré au dossier d\'archive avant son lien, et la base refuse deux éditions en vigueur', function (): void {
    ($this->geler)();
    $dossier = AcmaDossier::query()->where('matricule', '90EFP014')->firstOrFail();
    $ancien = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $dossier, $this->admin);
    $auditeur = Auditeur::factory()->create();
    app(ArchivesAcma::class)->arbitrer($dossier, 'lie', $auditeur, 'Même personne d\'après le dossier papier', $this->admin);

    $nouveau = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $auditeur->refresh(), $this->admin);

    expect([$nouveau->auditeur_id, $nouveau->acma_dossier_id])->toBe([$auditeur->id, null])
        ->and($ancien->refresh()->estRevoque())->toBeTrue();
    expect(fn () => DB::transaction(fn () => DocumentDelivre::query()->create([
        'type' => DocumentDelivre::PROFIL_SYNTHETIQUE, 'numero' => 'PS-DOUBLON', 'code_verification' => 'ABCDEFGHIJKM', 'titulaire' => 'X',
        'auditeur_id' => $auditeur->id, 'chemin' => 'x.pdf', 'sha256' => str_repeat('0', 64), 'empreinte_donnees' => str_repeat('a', 64), 'delivre_par' => $this->admin->id,
    ])))->toThrow(QueryException::class);
});

it('délivre sur demande le relevé d\'une année d\'archive, jamais celui d\'un autre dossier', function (): void {
    $bareme = BaremeScolarite::factory()->create(['annee_academique' => '2026-2027', 'niveau' => 'M2']);
    InscriptionAnnuelle::factory()->create(['auditeur_id' => $this->lie->id, 'bareme_id' => $bareme->id, 'annee_academique' => '2026-2027', 'niveau' => 'M2']);
    $m1 = AcmaInscription::query()->where('cle_source', '90EFP001|2024-2025|FPTC4')->firstOrFail();
    $autre = AcmaInscription::query()->whereHas('dossier', fn ($d) => $d->where('matricule', '90EFP002'))->firstOrFail();
    $deposer = fn (string $reference): Requete => app(Requetes::class)->deposer($this->lie->refresh(), ['type' => 'document', 'type_document' => Requete::RELEVE_ARCHIVE,
        'reference' => $reference, 'description' => 'Pour un dossier de recrutement.'], []);

    expect(fn () => $deposer((string) $autre->uuid))->toThrow(InvalidArgumentException::class, 'ne peut pas être demandé');
    $requete = $deposer((string) $m1->uuid);
    expect($requete->objet())->toBe('Relevé de notes (années antérieures) · 2024-2025 M1')
        ->and(fn () => app(DemandesOfficielles::class)->autoriser($requete, $this->admin))->toThrow(InvalidArgumentException::class, 'pas encore gelée');

    ($this->geler)();
    $document = app(DemandesOfficielles::class)->autoriser($requete, $this->admin);
    expect($document->type)->toBe(DocumentDelivre::RELEVE_HISTORIQUE)->and($document->acma_inscription_id)->toBe($m1->id);

    // Le rapprochement est corrigé : l'auditeur ne télécharge plus l'année d'un autre, et son profil est révoqué.
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);
    $profil = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->admin);
    expect(app(DemandesOfficielles::class)->document($requete->refresh())->id)->toBe($document->id);
    app(ArchivesAcma::class)->arbitrer($m1->dossier, 'non_lie', null, 'Personne différente, homonyme', $this->admin);
    expect(fn () => app(DemandesOfficielles::class)->document($requete->fresh()))->toThrow(InvalidArgumentException::class, 'plus disponible')
        ->and($profil->refresh()->estRevoque())->toBeTrue();
});

it('donne un aperçu du profil avant le gel, sans rien délivrer, mais jamais sans les décisions', function (): void {
    $profil = fn () => app(ProfilAcademique::class)->pourAuditeur($this->lie->refresh());
    expect($this->service->disponibilites($this->lie, $profil())['apercu'])->toContain('n\'a pas de décision');
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    foreach (DocumentDelivre::PROFILS as $type) {
        expect($this->service->apercu($type, $this->lie, $this->admin))->toStartWith('%PDF-');
    }
    expect(DocumentDelivre::query()->count())->toBe(0)
        ->and($this->service->disponibilites($this->lie, $profil()))->toBe(['delivrance' => 'L\'archive ACMA n\'est pas encore gelée : le profil se délivre après la reprise finale.', 'apercu' => null])
        ->and($this->service->indisponibilite($this->lie))->toContain('pas encore gelée');

    // Après le gel, l'aperçu ne touche pas au profil en vigueur.
    ($this->geler)();
    $document = $this->service->obtenir(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->admin);
    $this->service->apercu(DocumentDelivre::PROFIL_SYNTHETIQUE, AcmaDossier::query()->where('matricule', '90EFP001')->firstOrFail(), $this->admin);
    expect($document->refresh()->revoque_at)->toBeNull()
        ->and(DocumentDelivre::query()->count())->toBe(1)
        // Depuis la fiche d'archive liée comme depuis sa fiche : journalisé sur l'auditeur.
        ->and(Activity::query()->where('event', 'apercu_profil')->where('subject_type', $this->lie->getMorphClass())->where('subject_id', $this->lie->id)->count())->toBe(3);

    expect(fn () => $this->service->apercu(DocumentDelivre::PROFIL_SYNTHETIQUE, $this->lie, $this->responsable))->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->apercu('releve_notes', $this->lie, $this->admin))->toThrow(InvalidArgumentException::class, 'Type de profil');
});

it('propose l\'aperçu du profil dans l\'onglet, au seul titulaire du droit', function (): void {
    app(ArchivesAcma::class)->transcrireDecision(($this->m2)(), 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    $this->actingAs($this->admin);
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertSee('Aperçu du profil synthétique')->assertSee('pas encore gelée')
        ->call('apercu', DocumentDelivre::PROFIL_SYNTHETIQUE)->assertFileDownloaded('apercu-profil-synthetique.pdf');

    $this->actingAs($this->responsable);
    Livewire::test(ProfilAcademiqueVue::class, ['auditeur' => $this->lie])->assertDontSee('Aperçu du profil')
        ->call('apercu', DocumentDelivre::PROFIL_SYNTHETIQUE)->assertForbidden();
});
