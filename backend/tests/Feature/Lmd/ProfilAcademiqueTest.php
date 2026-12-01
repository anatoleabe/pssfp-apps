<?php

declare(strict_types=1);

use App\Models\AcmaDossier;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\DocumentDelivre;
use App\Models\EtapeSaisie;
use App\Models\InscriptionAnnuelle;
use App\Models\Jury;
use App\Models\Maquette;
use App\Models\MaquetteEcue;
use App\Models\MembreJury;
use App\Models\NoteEcue;
use App\Models\User;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Services\Lmd\Deliberations;
use App\Services\Lmd\DocumentsProfil;
use App\Services\Lmd\ImportMaquettes;
use App\Services\Lmd\InscriptionsPedagogiques;
use App\Services\Lmd\ProfilAcademique;
use App\Support\CandidatureObjectStorage;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Profil;
use App\Support\Profil\Tranche;
use Database\Seeders\DepartementsCamerounSeeder;
use Database\Seeders\PaysSeeder;
use Database\Seeders\RegionsCamerounSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Acma\TransitAcma;

uses()->group('lmd', 'acma');

/* Profil académique, étape 2 : tranches de la plateforme (délibérations) et fusion avec l'archive (R1). Lecture seule. */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake(CandidatureObjectStorage::DISK);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->seed([PaysSeeder::class, RegionsCamerounSeeder::class, DepartementsCamerounSeeder::class, RolePermissionSeeder::class]);
    app(ImportMaquettes::class)->importer(json_decode((string) file_get_contents(resource_path('lmd/maquettes-2026-2027.json')), true), true);
    Maquette::query()->update(['statut' => Maquette::VALIDEE, 'validee_at' => now()]);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole($role));
    $this->responsable = ($this->compte)('scolarite_responsable');
    $this->rapporteur = ($this->compte)('membre_jury');
    $this->service = app(Deliberations::class);
    $this->bareme = BaremeScolarite::query()->create(['annee_academique' => '2026-2027', 'niveau' => 'M1', 'montant_inscription' => 185000,
        'montant_tranche1' => 500000, 'montant_tranche2' => 500000, 'tranche1_echeance' => now()->addMonth()->toDateString()]);

    $this->inscription = InscriptionAnnuelle::factory()->create(['auditeur_id' => Auditeur::factory()->campagneCommune()->create()->id, 'bareme_id' => $this->bareme->id]);
    app(InscriptionsPedagogiques::class)->inscrire($this->inscription);
    foreach ($this->inscription->inscriptionsPedagogiques()->with('maquetteUe.ecues')->get() as $ip) {
        foreach ($ip->maquetteUe->ecues as $e) {
            (new NoteEcue(['inscription_pedagogique_id' => $ip->id, 'maquette_ecue_id' => $e->id, 'session' => 'normale']))
                ->forceFill(['cc' => '14.00', 'assiduite' => '14.00', 'examen' => '14.00', 'presence_examen' => 'present'])->save();
        }
    }
    foreach (MaquetteEcue::query()->pluck('id') as $id) {
        foreach (['cc', 'assiduite', 'examen'] as $etape) {
            EtapeSaisie::query()->create(['maquette_ecue_id' => $id, 'session' => 'normale', 'etape' => $etape])
                ->forceFill(['statut' => EtapeSaisie::VERROUILLEE, 'verrouillee_at' => now()])->save();
        }
    }
    $jury = Jury::query()->create(['annee_academique' => '2026-2027', 'niveau' => 'M1', 'nature' => 'deliberation', 'objet' => 'M1',
        'acte_reference' => 'NS 1', 'acte_date' => '2026-11-01', 'acte_signataire' => 'Le Doyen']);
    $p = MembreJury::query()->create(['jury_id' => $jury->id, 'role' => 'president', 'nom' => 'P', 'user_id' => $this->responsable->id]);
    $r = MembreJury::query()->create(['jury_id' => $jury->id, 'role' => 'rapporteur', 'nom' => 'R', 'user_id' => $this->rapporteur->id]);
    $this->d = $this->service->creer(['annee_academique' => '2026-2027', 'niveau' => 'M1', 'session' => 'normale', 'jury_id' => $jury->id], $this->responsable);
    $this->scenario = $this->d->scenarios()->first();
    $this->service->calculer($this->scenario, $this->responsable);
    $this->arreter = function () use ($p, $r): void {
        $this->service->ouvrirSeance($this->d, [$p->id => ['present' => true], $r->id => ['present' => true]], $this->responsable);
        $this->service->retenir($this->scenario, $this->responsable);
        $this->service->arreter($this->d->refresh(), $this->responsable);
    };
    $this->publier = function (): void {
        $this->service->signer($this->d->refresh(), $this->responsable);
        $this->service->signer($this->d->refresh(), $this->rapporteur);
        $this->service->publier($this->d->refresh(), $this->responsable);
    };
    $this->profil = fn (): Profil => app(ProfilAcademique::class)->pourAuditeur($this->inscription->auditeur->refresh());
});

it('ignore une délibération en simulation, rend provisoire une délibération arrêtée, définitive une fois publiée', function (): void {
    $t = ($this->profil)()->tranches[0];
    expect([$t->annee, $t->niveau, $t->source, $t->statut, $t->decision])->toBe(['2026-2027', 'M1', Tranche::PLATEFORME, Tranche::SANS_DECISION, null])
        ->and($t->signalements)->toBe(['Aucune délibération arrêtée pour cette année.']);

    ($this->arreter)();
    $p = ($this->profil)();
    expect([$p->tranches[0]->statut, $p->tranches[0]->decision])->toBe([Tranche::PROVISOIRE, Tranche::ADMIS])
        ->and($p->tranches[0]->provenance)->toEndWith('non publiée')
        // Un résultat provisoire ne capitalise rien.
        ->and($p->diplomes[0]->creditsCapitalises)->toBe(0);

    ($this->publier)();
    $p = ($this->profil)();
    $t = $p->tranches[0];
    expect([$t->statut, $t->decision, $t->decisionLibelle, $t->moyenne, $t->creditsAcquis])->toBe([Tranche::DEFINITIVE, Tranche::ADMIS, 'Admis', 14.0, 60])
        ->and($t->mention)->toBe('Bien')
        ->and($t->provenance)->toContain('publiée le')
        ->and($t->reference)->toBe($this->inscription->uuid)
        // Rang de la délibération, pour l'écran seulement (P6) ; l'archive n'en a pas.
        ->and($t->rang)->toBe(1)
        ->and(array_unique(array_map(fn (LigneUe $u): string => $u->mode, $t->ues)))->toBe([LigneUe::ACQUISE])
        ->and(array_sum(array_map(fn (LigneUe $u): int => (int) $u->credits, $t->ues)))->toBe(60)
        ->and($p->diplomes[0]->creditsCapitalises)->toBe(60)
        ->and($p->eligibilites['passage_m2'])->toBeTrue();
});

it('assemble l\'archive et la plateforme : une année, une source, la plateforme dès qu\'elle a délibéré', function (): void {
    ($this->arreter)();
    ($this->publier)();
    TransitAcma::construire();
    app(RepriseAcma::class)->executer(($this->compte)('admin'), null, true);
    $auditeur = $this->inscription->auditeur;
    app(ArchivesAcma::class)->arbitrer(AcmaDossier::query()->where('matricule', '90EFP015')->firstOrFail(), 'lie', $auditeur, 'Même personne d\'après le dossier papier', ($this->compte)('admin'));
    // 2025-2026 repris sur la plateforme pour la scolarité, sans délibération : ses résultats restent ceux d'ACMA.
    InscriptionAnnuelle::factory()->create(['auditeur_id' => $auditeur->id, 'annee_academique' => '2025-2026', 'niveau' => 'M1',
        'bareme_id' => BaremeScolarite::query()->create(['annee_academique' => '2025-2026', 'niveau' => 'M1', 'montant_inscription' => 185000,
            'montant_tranche1' => 500000, 'montant_tranche2' => 500000, 'tranche1_echeance' => '2025-12-01'])->id]);

    $p = ($this->profil)();

    expect(array_map(fn (Tranche $t): array => [$t->annee, $t->diplome, $t->source], $p->tranches))->toBe([
        ['2025-2026', 'M1', Tranche::ACMA],
        ['2025-2026', 'M2-GTFP', Tranche::ACMA],
        ['2026-2027', 'M1', Tranche::PLATEFORME],
    ])
        ->and($p->identite['premiere_inscription'])->toBe('2025-2026')
        ->and(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises], $p->diplomes))->toBe([['M1', 60], ['M2-GTFP', 0]]);
});

it('rend un profil vide, sans erreur, pour un auditeur sans inscription ni archive', function (): void {
    $p = app(ProfilAcademique::class)->pourAuditeur(Auditeur::factory()->create());

    expect($p->vide())->toBeTrue()
        ->and($p->diplomes)->toBe([])
        ->and($p->eligibilites)->toBe(['passage_m2' => false, 'soutenance' => [], 'diplome' => []]);
});

it('ne délivre rien sur une délibération non publiée, puis imprime l\'année publiée et l\'année en cours sans résultat', function (): void {
    $service = app(DocumentsProfil::class);
    ($this->arreter)();
    expect($service->indisponibilite($this->inscription->auditeur))->toBe('Aucune année décidée par un jury : il n\'y a pas encore de profil à délivrer.');

    ($this->publier)();
    InscriptionAnnuelle::factory()->create(['auditeur_id' => $this->inscription->auditeur_id, 'annee_academique' => '2027-2028', 'niveau' => 'M2',
        'bareme_id' => BaremeScolarite::query()->create(['annee_academique' => '2027-2028', 'niveau' => 'M2', 'montant_inscription' => 185000,
            'montant_tranche1' => 500000, 'montant_tranche2' => 500000, 'tranche1_echeance' => now()->addYear()->toDateString()])->id]);
    $donnees = $service->donnees($this->inscription->auditeur->refresh());

    expect(array_map(fn (array $l): array => [$l['annee'], $l['decision'], $l['moyenne']], $donnees['lignes']))->toBe([['2026-2027', 'Admis', 14.0], ['2027-2028', 'En cours', null]])
        ->and($donnees['pages'])->toHaveCount(1)
        ->and($service->obtenir(DocumentDelivre::PROFIL_DETAILLE, $this->inscription->auditeur, ($this->compte)('admin'))->numero)->toStartWith('PD-');
});
