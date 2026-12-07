<?php

declare(strict_types=1);

use App\Filament\Resources\ArchiveAcmaResource\Pages\ListArchivesAcma;
use App\Filament\Resources\ArchiveAcmaResource\ReleveSerieActions;
use App\Jobs\AssemblerLiasseReleves;
use App\Jobs\ProduireLotReleves;
use App\Models\AcmaInscription;
use App\Models\AcmaLiasseReleves;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\DocumentDelivre;
use App\Models\InscriptionAnnuelle;
use App\Models\User;
use App\Models\Versement;
use App\Services\Acma\DocumentsHistoriques;
use App\Services\Acma\ReleveSerie;
use App\Services\Acma\Reprise\GelArchive;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Services\Lmd\DocumentsOfficiels;
use App\Support\CandidatureObjectStorage;
use App\Support\Journaux;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Acma\TransitAcma;

uses()->group('acma');

/* Relevés d'une année en série (lot 15e, §5.5 ; R4, R7). Jeu fictif de la reprise. */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake(CandidatureObjectStorage::DISK);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->seed(RolePermissionSeeder::class);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local', 'name' => 'Agent '.$role]), fn (User $u) => $u->assignRole($role));
    // 90EFP001 est lié automatiquement à cet auditeur de la plateforme (matricule, naissance et noms concordants).
    $this->lie = Auditeur::factory()->create();
    matriculeDeTest($this->lie->candidature, ['matricule' => '90EFP001', 'nom' => 'ALPHA', 'prenom' => 'Béta', 'epouse' => null, 'date_naissance' => '1985-03-12']);
    TransitAcma::construire();
    app(RepriseAcma::class)->executer(($this->compte)('admin'), null, true);
    $this->admin = ($this->compte)('admin');
    $this->serie = app(ReleveSerie::class);
    $this->inscription = fn (string $cle): AcmaInscription => AcmaInscription::query()->where('cle_source', $cle)->firstOrFail();
    $this->geler = fn () => app(GelArchive::class)->geler(($this->compte)('admin'));
    // Exécute la liasse comme la file d'attente : chaque lot, puis l'assemblage.
    $this->produire = function (AcmaLiasseReleves $liasse): AcmaLiasseReleves {
        foreach (array_chunk($liasse->inscriptions, ReleveSerie::TAILLE_LOT) as $lot) {
            (new ProduireLotReleves($liasse->id, $lot))->handle($this->serie);
        }
        (new AssemblerLiasseReleves($liasse->id))->handle($this->serie);

        return $liasse->fresh();
    };
});

it('prend les inscriptions de l\'année et du niveau dans l\'ordre alphabétique du nom', function (): void {
    $noms = $this->serie->inscriptions('2025-2026', 'M1')->map(fn (AcmaInscription $i): string => (string) $i->dossier->nom_complet)->all();

    expect($noms)->toHaveCount(7)->and($noms)->toBe(collect($noms)->sort()->values()->all())
        ->and($this->serie->inscriptions('2024-2025', 'M2')->pluck('niveau')->unique()->all())->toBe(['M2']);
});

it('montre en aperçu les relevés possibles et les refusés par motif, et tout refuse avant le gel', function (): void {
    expect($this->serie->apercu('2025-2026', 'M1', $this->admin))->toMatchArray(['total' => 7, 'possibles' => 0])
        ->and(array_key_first($this->serie->apercu('2025-2026', 'M1', $this->admin)['refus']))->toContain('pas encore gelée');

    ($this->geler)();
    $apercu = $this->serie->apercu('2025-2026', 'M1', $this->admin);

    expect($apercu['total'])->toBe(7)
        ->and($apercu['possibles'] + array_sum($apercu['refus']))->toBe(7)
        ->and(collect($apercu['refus'])->keys()->implode(' | '))->toContain('Aucune note')->toContain('en conflit');
});

it('lance une chaîne de lots de 25 relevés au plus, puis l\'assemblage', function (): void {
    Bus::fake();
    ($this->geler)();

    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);

    expect($liasse->statut)->toBe(AcmaLiasseReleves::EN_ATTENTE)->and($liasse->inscriptions)->toHaveCount(7)
        ->and($liasse->expire_at->diffInDays(now(), true))->toBeGreaterThan(6.9);
    Bus::assertChained([ProduireLotReleves::class, AssemblerLiasseReleves::class]);
});

it('produit une liasse : relevés délivrés et numérotés, refusés avec leur motif, page de garde en tête', function (): void {
    Bus::fake();
    ($this->geler)();

    $liasse = ($this->produire)($this->serie->lancer('2025-2026', 'M1', $this->admin));
    $bilan = $this->serie->bilan($liasse);

    expect($liasse->statut)->toBe(AcmaLiasseReleves::PRETE)
        ->and($liasse->nb_delivres + $liasse->nb_refuses)->toBe(7)
        ->and($liasse->nb_delivres)->toBe(DocumentDelivre::query()->where('type', DocumentDelivre::RELEVE_HISTORIQUE)->count())
        ->and(collect($bilan['refuses'])->pluck('motif')->implode(' | '))->toContain('Aucune note')
        ->and(collect($bilan['refuses'])->pluck('matricule')->all())->toContain('90EFP011');
    expect(stream_get_contents($this->serie->flux($liasse, $this->admin)))->toStartWith('%PDF')
        ->and(Activity::query()->where('log_name', Journaux::ARCHIVES)->where('event', 'liasse_releves')->sole()->properties->toArray())
        ->toBe(['annee' => '2025-2026', 'niveau' => 'M1', 'delivres' => $liasse->nb_delivres, 'reutilises' => 0, 'refuses' => $liasse->nb_refuses]);
});

it('reprend un relevé déjà délivré sans nouveau numéro, et suit l\'ordre de la liasse', function (): void {
    Bus::fake();
    ($this->geler)();
    $alpha = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    $deja = app(DocumentsHistoriques::class)->obtenir($alpha, $this->admin);
    $this->travel(1)->minutes();

    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));
    $bilan = $this->serie->bilan($liasse);

    expect($liasse->resultats[(string) $alpha->id]['r'])->toBe(ReleveSerie::REUTILISE)
        ->and($liasse->nb_reutilises)->toBe(1)
        ->and(DocumentDelivre::query()->where('acma_inscription_id', $alpha->id)->pluck('numero')->all())->toBe([$deja->numero])
        ->and($bilan['documents'][0]->is($deja))->toBeTrue()
        ->and($liasse->inscriptions)->toBe($this->serie->inscriptions('2024-2025', 'M1')->pluck('id')->all());
});

it('rejoue un lot sans doublon ni changement de résultat', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);

    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie);
    $premier = $liasse->fresh()->resultats;
    $documents = DocumentDelivre::query()->count();
    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie);

    expect($liasse->fresh()->resultats)->toBe($premier)
        ->and(DocumentDelivre::query()->count())->toBe($documents)
        ->and(collect($premier)->where('r', ReleveSerie::DELIVRE)->count())->toBe($documents);
});

it('note « délivré » un relevé délivré avant la reprise d\'une tâche interrompue', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = $this->serie->lancer('2024-2025', 'M1', $this->admin);
    $alpha = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    // La tâche a délivré le relevé, puis s'est arrêtée avant de noter le résultat.
    app(DocumentsHistoriques::class)->obtenir($alpha, $this->admin);

    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie);

    expect($liasse->fresh()->resultats[(string) $alpha->id]['r'])->toBe(ReleveSerie::DELIVRE);
});

it('signale en page de garde les admis sans toutes les UE, par matricule seul', function (): void {
    Bus::fake();
    $alpha = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    // Posé par la reprise (seule à écrire dans l'archive), avant le gel.
    DB::select("SELECT set_config('app.reprise_acma', 'on', true)");
    DB::table('acma_inscriptions')->where('id', $alpha->id)->update(['signalements' => json_encode(['admis_sans_toutes_les_ue'])]);
    DB::select("SELECT set_config('app.reprise_acma', 'off', true)");
    ($this->geler)();

    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));
    $bilan = $this->serie->bilan($liasse);
    $garde = view('pdf.acma.liasse-garde', ['liasse' => $liasse, 'nombres' => $bilan['nombres'], 'refuses' => $bilan['refuses'],
        'a_verifier' => $bilan['a_verifier'], 'edite_le' => now()])->render();

    expect($bilan['a_verifier'])->toBe(['90EFP001'])
        ->and($garde)->toContain('90EFP001')->not->toContain('ALPHA')->not->toContain('IOTA');
});

it('réserve la liasse à son auteur, tant qu\'elle n\'a pas expiré, puis la purge avec son fichier', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));
    $autre = ($this->compte)('admin');

    expect(fn () => $this->serie->flux($liasse, $autre))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->serie->flux($liasse, null))->toThrow(AuthorizationException::class);

    $this->travelTo(now()->addDays(AcmaLiasseReleves::DUREE_JOURS)->addMinute());
    expect(fn () => $this->serie->flux($liasse->fresh(), $this->admin))->toThrow(AuthorizationException::class);
    Storage::disk(CandidatureObjectStorage::DISK)->assertExists($liasse->chemin);

    $this->artisan('model:prune', ['--model' => [AcmaLiasseReleves::class]])->assertSuccessful();
    expect(AcmaLiasseReleves::query()->count())->toBe(0);
    Storage::disk(CandidatureObjectStorage::DISK)->assertMissing($liasse->chemin);
});

it('refuse une seconde liasse en cours de la même année et du même niveau, et passe en échec si une tâche échoue', function (): void {
    Bus::fake();
    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);

    expect(fn () => $this->serie->lancer('2025-2026', 'M1', $this->admin))->toThrow(InvalidArgumentException::class, 'déjà en cours');

    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->failed(new RuntimeException('panne'));
    expect($liasse->fresh()->statut)->toBe(AcmaLiasseReleves::ECHEC);
    (new AssemblerLiasseReleves($liasse->id))->handle($this->serie);
    expect($liasse->fresh()->statut)->toBe(AcmaLiasseReleves::ECHEC)
        ->and($this->serie->lancer('2025-2026', 'M1', $this->admin)->statut)->toBe(AcmaLiasseReleves::EN_ATTENTE);
});

it('réserve l\'aperçu et le lancement au titulaire du droit de délivrer', function (): void {
    foreach (['scolarite_agent', 'scolarite_responsable'] as $role) {
        $compte = ($this->compte)($role);
        expect(fn () => $this->serie->apercu('2025-2026', 'M1', $compte))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->serie->lancer('2025-2026', 'M1', $compte))->toThrow(AuthorizationException::class);
    }
    expect(AcmaLiasseReleves::query()->count())->toBe(0)
        ->and(fn () => $this->serie->lancer('2019-2020', 'M1', $this->admin))->toThrow(InvalidArgumentException::class, 'Aucune inscription');
});

it('propose les relevés d\'une année au seul titulaire du droit, avec aperçu puis lancement', function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    Bus::fake();
    ($this->geler)();

    $this->actingAs(($this->compte)('scolarite_responsable'));
    Livewire::test(ListArchivesAcma::class)->assertActionHidden('relevesAnnee')->assertActionHidden('mesLiasses');

    $this->actingAs($this->admin);
    Livewire::test(ListArchivesAcma::class)
        ->assertActionVisible('relevesAnnee')
        ->callAction('relevesAnnee', data: ['annee' => '2024-2025', 'niveau' => 'M1'])
        ->assertHasNoActionErrors()
        ->assertActionMounted(ReleveSerieActions::CONFIRMER)
        ->assertSee('Relevés possibles')
        ->callMountedAction()
        ->assertNotified('Production lancée');

    expect(AcmaLiasseReleves::query()->sole()->only(['annee', 'niveau', 'auteur_id']))
        ->toBe(['annee' => '2024-2025', 'niveau' => 'M1', 'auteur_id' => $this->admin->id]);
    Bus::assertChained([ProduireLotReleves::class, AssemblerLiasseReleves::class]);
});

it('liste les liasses de l\'utilisateur et ne télécharge la liasse que pour son auteur', function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    Bus::fake();
    ($this->geler)();
    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));

    $lien = route('filament.admin.archives-acma.liasse', $liasse);

    $this->actingAs($this->admin);
    Livewire::test(ListArchivesAcma::class)->mountAction('mesLiasses')->assertSee('M1 · 2024-2025')->assertSee('Prête')->assertSee($lien, false);
    $reponse = $this->get($lien)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="releves-M1-2024-2025.pdf"');
    expect($reponse->streamedContent())->toStartWith('%PDF');

    $this->actingAs(($this->compte)('admin'));
    Livewire::test(ListArchivesAcma::class)->mountAction('mesLiasses')->assertDontSee('M1 · 2024-2025');
    $this->get($lien)->assertNotFound();
    $this->actingAs(($this->compte)('scolarite_responsable'))->get($lien)->assertNotFound();
    auth()->logout();
    $this->get($lien)->assertRedirect();
});

it('reprend la tâche, sans rien refuser, quand le stockage est momentanément indisponible', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = $this->serie->lancer('2024-2025', 'M1', $this->admin);
    $panne = Mockery::mock(Filesystem::class);
    $panne->shouldReceive('put')->andReturnFalse();
    Storage::set(CandidatureObjectStorage::DISK, $panne);

    expect(fn () => (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie))->toThrow(InvalidArgumentException::class)
        ->and($liasse->fresh()->resultats)->toBe([])
        ->and(DocumentDelivre::query()->count())->toBe(0);
});

it('imprime un motif neutre, jamais le retard de paiement, en face du matricule', function (): void {
    Bus::fake();
    ($this->geler)();
    $bareme = BaremeScolarite::factory()->create(['annee_academique' => '2026-2027', 'niveau' => 'M2', 'tranche1_echeance' => now()->subMonth()->toDateString()]);
    $courante = InscriptionAnnuelle::factory()->create(['auditeur_id' => $this->lie->id, 'bareme_id' => $bareme->id]);
    Versement::factory()->create(['inscription_annuelle_id' => $courante->id, 'montant' => $bareme->montant_inscription]);

    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));
    $refus = collect($this->serie->bilan($liasse)['refuses'])->firstWhere('matricule', '90EFP001');

    expect($refus['motif'])->toBe(ReleveSerie::MOTIF_RETENU)
        ->and(json_encode($liasse->resultats, JSON_UNESCAPED_UNICODE))->not->toContain('frais de scolarité');
});

it('libère une liasse restée en cours sans activité depuis 30 minutes', function (): void {
    Bus::fake();
    $bloquee = $this->serie->lancer('2025-2026', 'M1', $this->admin);

    $this->travel(ReleveSerie::INACTIVITE_MINUTES + 1)->minutes();
    $nouvelle = $this->serie->lancer('2025-2026', 'M1', $this->admin);

    expect($bloquee->fresh()->statut)->toBe(AcmaLiasseReleves::ECHEC)->and($nouvelle->statut)->toBe(AcmaLiasseReleves::EN_ATTENTE);
});

it('compte un relevé révoqué depuis sa délivrance parmi les refusés, une seule fois', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);
    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie);
    $avant = $this->serie->bilan($liasse->fresh())['nombres'];
    app(DocumentsOfficiels::class)->revoquer(DocumentDelivre::query()->firstOrFail(), 'Erreur de saisie constatée', $this->admin);

    $bilan = $this->serie->bilan($liasse->fresh());

    expect($bilan['nombres']['nb_delivres'])->toBe($avant['nb_delivres'] - 1)
        ->and($bilan['nombres']['nb_refuses'])->toBe($avant['nb_refuses'] + 1)
        ->and(array_sum($bilan['nombres']))->toBe(7)
        ->and(collect($bilan['refuses'])->pluck('motif')->all())->toContain(ReleveSerie::MOTIF_REVOQUE);
});

it('met un relevé illisible parmi les refusés au lieu de faire échouer la liasse', function (): void {
    Bus::fake();
    ($this->geler)();
    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);
    (new ProduireLotReleves($liasse->id, $liasse->inscriptions))->handle($this->serie);
    Storage::disk(CandidatureObjectStorage::DISK)->put(DocumentDelivre::query()->firstOrFail()->chemin, '%PDF abîmé');
    $avant = $this->serie->bilan($liasse->fresh())['nombres'];

    (new AssemblerLiasseReleves($liasse->id))->handle($this->serie);
    $liasse->refresh();

    expect($liasse->statut)->toBe(AcmaLiasseReleves::PRETE)
        ->and($liasse->nb_delivres)->toBe($avant['nb_delivres'] - 1)
        ->and($liasse->nb_refuses)->toBe($avant['nb_refuses'] + 1)
        ->and($liasse->nb_delivres + $liasse->nb_reutilises + $liasse->nb_refuses)->toBe(7);
});

it('retire la liasse à un auteur qui a perdu le droit, et journalise chaque téléchargement', function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    Bus::fake();
    ($this->geler)();
    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));
    $lien = route('filament.admin.archives-acma.liasse', $liasse);

    $this->actingAs($this->admin)->get($lien)->assertOk();
    expect(Activity::query()->where('event', 'liasse_releves_telechargee')->sole()->properties->toArray())
        ->toBe(['annee' => '2024-2025', 'niveau' => 'M1']);

    $this->admin->syncRoles(['scolarite_responsable']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($this->admin->fresh())->get($lien)->assertNotFound();
    expect(Activity::query()->where('event', 'liasse_releves_telechargee')->count())->toBe(1);
});

it('exige la double authentification et un identifiant valide pour télécharger une liasse', function (): void {
    config()->set('pssfp.filament.require_2fa', true);
    Bus::fake();
    ($this->geler)();
    $liasse = ($this->produire)($this->serie->lancer('2024-2025', 'M1', $this->admin));

    $this->actingAs($this->admin)->get(route('filament.admin.archives-acma.liasse', $liasse))->assertRedirect();
    config()->set('pssfp.filament.require_2fa', false);
    $this->actingAs($this->admin)->get('/admin/archives-acma/liasses/pas-un-uuid')->assertNotFound();
});

it('purge aussi le fichier d\'un assemblage interrompu, resté sans chemin', function (): void {
    Bus::fake();
    $liasse = $this->serie->lancer('2025-2026', 'M1', $this->admin);
    $this->serie->echouer($liasse->id);
    $orphelin = ReleveSerie::DOSSIER.'/'.$liasse->uuid.'.pdf';
    Storage::disk(CandidatureObjectStorage::DISK)->put($orphelin, '%PDF');

    $this->travelTo(now()->addDays(AcmaLiasseReleves::DUREE_JOURS)->addMinute());
    $this->artisan('model:prune', ['--model' => [AcmaLiasseReleves::class]])->assertSuccessful();

    expect(AcmaLiasseReleves::query()->count())->toBe(0);
    Storage::disk(CandidatureObjectStorage::DISK)->assertMissing($orphelin);
});
