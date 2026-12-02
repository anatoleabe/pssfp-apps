<?php

declare(strict_types=1);

use App\Filament\Resources\AuditeurResource;
use App\Filament\Resources\AuditeurResource\MenuLigne;
use App\Filament\Resources\AuditeurResource\Pages\ListAuditeurs;
use App\Filament\Resources\AuditeurResource\Pages\ViewAuditeur;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\CampagneCandidature;
use App\Models\Candidature;
use App\Models\InscriptionAnnuelle;
use App\Models\User;
use App\Models\Versement;
use App\Services\Ecampus\ComptesEcampus;
use App\Services\ExportsRetenus\AttributionMatricules;
use App\Services\Scolarite\RecusVersements;
use App\Services\Sms\SmsServiceInterface;
use App\Support\AppSettings;
use App\Support\CandidatureObjectStorage;
use Database\Seeders\DepartementsCamerounSeeder;
use Database\Seeders\PaysSeeder;
use Database\Seeders\RegionsCamerounSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Liste des auditeurs (30/11/2026) : menu « ⋮ » des lignes, onglets par inscription de l'année en cours,
 * confirmation de l'export Excel.
 */
uses()->group('filament', 'scolarite');

beforeEach(function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    $this->seed([PaysSeeder::class, RegionsCamerounSeeder::class, DepartementsCamerounSeeder::class, RolePermissionSeeder::class]);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole($role));
    $this->campagne = CampagneCandidature::factory()->create(['nom' => ['fr' => 'Année académique 2026-2027'], 'promotion_numero' => 14]);
    BaremeScolarite::factory()->create(['annee_academique' => '2026-2027', 'niveau' => 'M1', 'tranche1_echeance' => '2020-01-01']);
    $retenu = fn (string $nom, string $tel): Candidature => Candidature::factory()->forCampagne($this->campagne)->submitted()->create([
        'nom' => $nom, 'prenom' => 'Essai', 'statut' => Candidature::STATUT_ACCEPTE, 'phone_e164' => $tel, 'email' => Str::random(8).'@example.org',
        'ecampus_statut' => ComptesEcampus::CREE,
    ]);
    $this->awa = $retenu('Abena', '+237699001001');
    $this->bruno = $retenu('Bekono', '+237699001002');
    app(AttributionMatricules::class)->attribuer($this->campagne, '26', ($this->compte)('admin'));
    $this->awa->refresh();
    $this->bruno->refresh();
    $this->fiche = $this->awa->auditeur;

    AppSettings::set(RecusVersements::CLE_DEPUIS, now()->subYear()->toIso8601String());
    $this->sms = [];
    $this->mock(SmsServiceInterface::class, function ($mock): void {
        $mock->shouldReceive('send')->andReturnUsing(function (string $tel, string $texte): void {
            // L'avis du reçu (émis dans le même geste que la saisie) n'est pas un SMS des accès.
            if (! str_starts_with($texte, 'PSSFP : votre recu ')) {
                $this->sms[] = $tel;
            }
        });
    });
    Storage::fake(CandidatureObjectStorage::DISK);
    $this->inscrit = function (string $annee, string $niveau): Auditeur {
        $bareme = BaremeScolarite::query()->firstOrCreate(['annee_academique' => $annee, 'niveau' => $niveau],
            ['montant_inscription' => 135000, 'montant_tranche1' => 500000, 'montant_tranche2' => 500000]);
        $auditeur = Auditeur::factory()->campagneCommune()->create();
        InscriptionAnnuelle::factory()->create(['auditeur_id' => $auditeur->id, 'bareme_id' => $bareme->id]);

        return $auditeur;
    };
    $this->saisie = fn (array $champs = []): array => $champs + [
        'montant' => 185000, 'date_versement' => '2026-11-02', 'mode' => 'cremincam_agence', 'reference' => 'BOR-'.Str::random(6), 'payeur' => 'auditeur',
    ];
});

it('enregistre un versement depuis le menu d\'une ligne, sans ouvrir la fiche', function (): void {
    $this->actingAs(($this->compte)('service_financier'));

    $this->livewire(ListAuditeurs::class)
        ->callTableAction('enregistrerVersement', $this->fiche, data: ($this->saisie)(['reference' => 'BOR-LIGNE']) + ['justificatif_path' => bordereauScanne()])
        ->assertHasNoTableActionErrors();

    expect(Versement::query()->where('reference', 'BOR-LIGNE')->sole()->inscription_annuelle_id)->toBe($this->fiche->inscriptionCourante->id);
});

it('liste par rubrique les gestes possibles pour l\'auditeur, chacun ouvrant la fiche avec le geste lancé', function (): void {
    $this->actingAs(($this->compte)('admin'));

    $rubriques = MenuLigne::disponibles($this->fiche);
    $gestes = collect($rubriques)->flatten(1);
    $fiche = AuditeurResource::getUrl('view', ['record' => $this->fiche]);

    expect(array_keys($rubriques))->toContain('Finances', 'Scolarité', 'Dossier')
        ->and($gestes->pluck('url'))->toContain($fiche.'?action=changerStatut')
        // Un geste qui est un lien (extrait de compte) garde son adresse et son nouvel onglet.
        ->and($gestes->firstWhere('libelle', 'Extrait de compte'))->toMatchArray([
            'url' => route('filament.admin.auditeurs.extrait-compte', $this->fiche), 'nouvel_onglet' => true,
        ])
        // L'auditeur a déjà son inscription : « Créer l'inscription » n'est pas proposé, comme sur la fiche.
        ->and($gestes->pluck('url'))->not->toContain($fiche.'?action=creerInscription');

    $this->livewire(ListAuditeurs::class)
        ->mountTableAction('toutesActions', $this->fiche)
        ->assertSee('Changer le statut')
        ->assertSee('Ouvrir la fiche');
});

it('ne propose à un rôle que les gestes de ses droits', function (): void {
    $this->actingAs(($this->compte)('scolarite_agent'));

    $urls = collect(MenuLigne::disponibles($this->fiche))->flatten(1)->pluck('url');
    $fiche = AuditeurResource::getUrl('view', ['record' => $this->fiche]);

    expect($urls)->not->toContain($fiche.'?action=accorderRemise')
        ->and($urls)->not->toContain($fiche.'?action=suspendre');
});

it('évalue tous les gestes du menu sans erreur, pour chaque rôle qui ouvre la fiche', function (string $role): void {
    $this->actingAs(($this->compte)($role));

    expect(MenuLigne::disponibles($this->fiche))->toBeArray()
        ->and(MenuLigne::disponibles($this->bruno->auditeur))->toBeArray();
})->with(['super_admin', 'admin', 'scolarite_responsable', 'scolarite_agent', 'service_financier']);

it('ouvre la fiche sur le geste demandé, et signale un geste indisponible', function (): void {
    $this->actingAs(($this->compte)('admin'));

    Livewire::withQueryParams(['action' => 'changerStatut'])
        ->test(ViewAuditeur::class, ['record' => $this->fiche->getRouteKey()])
        ->assertSet('defaultAction', 'changerStatut')
        ->assertNotNotified('Geste indisponible pour cet auditeur');

    // L'en-tête de la fiche n'est pas doublé par la vérification du geste demandé.
    expect(Livewire::withQueryParams(['action' => 'changerStatut'])->test(ViewAuditeur::class, ['record' => $this->fiche->getRouteKey()])
        ->instance()->getCachedHeaderActions())->toHaveCount(2);

    // Un nom de méthode de la page n'est pas un geste : signalé, sans erreur.
    Livewire::withQueryParams(['action' => 'getSubheading'])
        ->test(ViewAuditeur::class, ['record' => $this->fiche->getRouteKey()])
        ->assertOk()
        ->assertNotified('Geste indisponible pour cet auditeur');

    Livewire::withQueryParams(['action' => 'creerInscription'])
        ->test(ViewAuditeur::class, ['record' => $this->fiche->getRouteKey()])
        ->assertSet('defaultAction', [])
        ->assertNotified('Geste indisponible pour cet auditeur');
});

it('range les auditeurs par inscription de l\'année en cours : par niveau, et les non-inscrits', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    $inscrit = function (string $annee, string $niveau): Auditeur {
        $bareme = BaremeScolarite::query()->firstOrCreate(['annee_academique' => $annee, 'niveau' => $niveau],
            ['montant_inscription' => 135000, 'montant_tranche1' => 500000, 'montant_tranche2' => 500000]);
        $auditeur = Auditeur::factory()->campagneCommune()->create();
        InscriptionAnnuelle::factory()->create(['auditeur_id' => $auditeur->id, 'bareme_id' => $bareme->id]);

        return $auditeur;
    };
    $m2 = $inscrit('2026-2027', 'M2');
    $ancien = $inscrit('2025-2026', 'M1');
    $this->actingAs(($this->compte)('scolarite_agent'));

    $this->livewire(ListAuditeurs::class)
        ->set('activeTab', 'm1')
        ->assertCanSeeTableRecords([$this->fiche])->assertCanNotSeeTableRecords([$m2, $ancien])
        ->set('activeTab', 'm2')
        ->assertCanSeeTableRecords([$m2])->assertCanNotSeeTableRecords([$this->fiche, $ancien])
        ->set('activeTab', ListAuditeurs::ONGLET_NON_INSCRITS)
        ->assertCanSeeTableRecords([$ancien])->assertCanNotSeeTableRecords([$this->fiche, $m2])
        ->assertSee('Non inscrits en 2026-2027');
});

it('choisit l\'année en cours par défaut et propose les années des inscriptions, puis toutes', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    ($this->inscrit)('2025-2026', 'M1');
    $this->actingAs(($this->compte)('scolarite_agent'));

    $this->livewire(ListAuditeurs::class)->assertSet('annee', '2026-2027')
        ->assertSee('Année académique')->assertSeeHtml('<option value="2025-2026">2025-2026</option>')->assertSee('Toutes les années');
    expect(ListAuditeurs::optionsAnnees())->toBe(['2026-2027' => '2026-2027', '2025-2026' => '2025-2026', 'toutes' => 'Toutes les années']);
});

it('range par l\'année choisie : tous les inscrits, les niveaux et les non-inscrits', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    $m2 = ($this->inscrit)('2026-2027', 'M2');
    $ancien = ($this->inscrit)('2025-2026', 'M1');
    $this->actingAs(($this->compte)('scolarite_agent'));

    $this->livewire(ListAuditeurs::class)
        ->assertCanSeeTableRecords([$this->fiche, $m2])->assertCanNotSeeTableRecords([$ancien])
        ->set('annee', '2025-2026')
        ->assertCanSeeTableRecords([$ancien])->assertCanNotSeeTableRecords([$this->fiche, $m2])
        ->set('activeTab', 'm1')
        ->assertCanSeeTableRecords([$ancien])->assertCanNotSeeTableRecords([$this->fiche])
        ->set('activeTab', ListAuditeurs::ONGLET_NON_INSCRITS)
        ->assertCanSeeTableRecords([$this->fiche, $m2])->assertCanNotSeeTableRecords([$ancien])
        ->assertSee('Non inscrits en 2025-2026');
});

it('montre tout le monde avec « Toutes les années », sans onglet des non-inscrits', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    $m2 = ($this->inscrit)('2026-2027', 'M2');
    $ancien = ($this->inscrit)('2025-2026', 'M1');
    $sansInscription = Auditeur::factory()->campagneCommune()->create();
    $this->actingAs(($this->compte)('scolarite_agent'));

    $this->livewire(ListAuditeurs::class)
        ->set('activeTab', ListAuditeurs::ONGLET_NON_INSCRITS)
        ->set('annee', ListAuditeurs::TOUTES)
        ->assertSet('activeTab', 'tous')
        ->assertCanSeeTableRecords([$this->fiche, $m2, $ancien, $sansInscription])
        ->assertDontSee('Non inscrits en')
        ->set('activeTab', 'm1')
        ->assertCanSeeTableRecords([$this->fiche, $ancien])->assertCanNotSeeTableRecords([$m2]);
});

it('revient à l\'année en cours sur une année illisible, et accepte une année sans inscription', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    $this->actingAs(($this->compte)('scolarite_agent'));

    Livewire::withQueryParams(['annee' => 'abc'])->test(ListAuditeurs::class)->assertSet('annee', '2026-2027');
    Livewire::withQueryParams(['annee' => '2019-2020'])->test(ListAuditeurs::class)
        ->assertSet('annee', '2019-2020')->assertCanNotSeeTableRecords([$this->fiche])->assertSee('Non inscrits en 2019-2020');
});

it('suit l\'année choisie dans l\'export', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    ($this->inscrit)('2025-2026', 'M1');
    $this->actingAs(($this->compte)('scolarite_responsable'));

    $this->livewire(ListAuditeurs::class)
        ->set('annee', '2025-2026')
        ->mountAction('exporterSituation')
        ->assertSee('1 auditeur, comme la liste affichée : Année 2025-2026');
});

it('annonce le contenu de l\'export avant le téléchargement, onglet et filtres compris', function (): void {
    config()->set('scolarite.annee_en_cours', '2026-2027');
    $this->actingAs(($this->compte)('scolarite_responsable'));

    $this->livewire(ListAuditeurs::class)
        ->set('activeTab', 'm1')
        ->filterTable('statut', Auditeur::STATUT_ACTIF)
        ->mountAction('exporterSituation')
        ->assertSee('2 auditeurs, comme la liste affichée : Inscrits en M1')
        ->assertSee('Ni téléphone ni e-mail')
        ->callMountedAction()
        ->assertFileDownloaded('situation-auditeurs-'.now('Africa/Douala')->format('Y-m-d').'.xlsx');
});

it('ne recompte pas les versements de l\'auditeur pour chaque geste de la fiche', function (): void {
    // Rapidité (01/12/2026) : les gestes liés à l'accès eCampus passaient par le dossier, qui rechargeait l'auditeur
    // et recomptait ses versements (22 fois sur une fiche en prod).
    $this->actingAs(($this->compte)('admin'));
    $sommes = 0;
    DB::listen(function ($e) use (&$sommes): void {
        if (str_starts_with($e->sql, 'select sum("montant") as aggregate from "imputations_versements"')) {
            $sommes++;
        }
    });

    $this->get(AuditeurResource::getUrl('view', ['record' => $this->fiche]))->assertOk();

    expect($sommes)->toBe(0);
});
