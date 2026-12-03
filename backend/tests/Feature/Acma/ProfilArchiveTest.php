<?php

declare(strict_types=1);

use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Models\Auditeur;
use App\Models\User;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Services\Lmd\ProfilAcademique;
use App\Support\CandidatureObjectStorage;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Acma\M2SurDeuxAnnees;
use Tests\Support\Acma\TransitAcma;

uses()->group('acma');

/* Profil académique, étape 2 : tranches lues dans l'archive ACMA (jeu fictif de la reprise). Lecture seule. */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake(CandidatureObjectStorage::DISK);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->seed(RolePermissionSeeder::class);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole($role));
    // 90EFP001 est lié automatiquement à cet auditeur de la plateforme.
    $this->lie = Auditeur::factory()->create();
    matriculeDeTest($this->lie->candidature, ['matricule' => '90EFP001', 'nom' => 'ALPHA', 'prenom' => 'Béta', 'epouse' => null, 'date_naissance' => '1985-03-12']);
    TransitAcma::construire();
    app(RepriseAcma::class)->executer(($this->compte)('admin'), null, true);
    $this->responsable = ($this->compte)('scolarite_responsable');
    $this->profil = app(ProfilAcademique::class);
    $this->dossier = fn (string $matricule): AcmaDossier => AcmaDossier::query()->where('matricule', $matricule)->firstOrFail();
    $this->resume = fn (Tranche $t): array => [$t->annee, $t->niveau, $t->diplome, $t->source, $t->statut, $t->decision];
});

it('rend le profil d\'un auditeur lié d\'après l\'archive, avec grades et MGP de la grille nationale', function (): void {
    $p = $this->profil->pourAuditeur($this->lie->refresh());

    expect(array_map($this->resume, $p->tranches))->toBe([
        ['2024-2025', 'M1', 'M1', Tranche::ACMA, Tranche::DEFINITIVE, Tranche::ADMIS],
        ['2025-2026', 'M2', 'M2-ACFP', Tranche::ACMA, Tranche::SANS_DECISION, null],
    ])
        ->and($p->identite['matricule'])->toBe('90EFP001')
        ->and($p->identite['premiere_inscription'])->toBe('2024-2025')
        ->and($p->tranches[0]->moyenne)->toBe(13.5)
        ->and($p->tranches[0]->mention)->toBe('Assez bien')
        ->and($p->tranches[0]->mgp)->toBe(2.85)
        ->and($p->tranches[0]->rang)->toBeNull()
        ->and(array_map(fn (LigneUe $u): ?string => $u->grade, $p->tranches[0]->ues))->toBe(['B', 'B-'])
        ->and($p->tranches[1]->signalements)->toContain('Décision non enregistrée : à transcrire du PV signé.')
        // Sans décision, rien n'est capitalisé en M2 : 60 crédits de M1 seulement.
        ->and(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises], $p->diplomes))->toBe([['M1', 60], ['M2-ACFP', 0]])
        ->and($p->eligibilites)->toBe(['passage_m2' => true, 'soutenance' => ['M2-ACFP' => false], 'diplome' => ['M2-ACFP' => false]]);
});

it('reprend la décision et la moyenne transcrites d\'un PV, avec leur référence', function (): void {
    $m2 = AcmaInscription::query()->where('cle_source', '90EFP001|2025-2026|AUCO5')->firstOrFail();
    app(ArchivesAcma::class)->transcrireDecision($m2, 'autorise_soutenir', '12,40', false, 'PV n° 4/2026', 'PV de délibération signé du M2', $this->responsable);

    $t = $this->profil->pourAuditeur($this->lie->refresh())->tranches[1];

    expect([$t->statut, $t->decision, $t->decisionLibelle, $t->moyenne, $t->mention])->toBe([Tranche::DEFINITIVE, Tranche::AUTORISE_SOUTENIR, 'Autorisé à soutenir', 12.4, 'Assez bien'])
        ->and($t->provenance)->toBe('Archive ACMA, décision transcrite du PV n° 4/2026')
        // Le rattrapage est porté par l'UE ; l'UE non acquise reste due.
        ->and(array_map(fn (LigneUe $u): array => [$u->code, $u->session, $u->mode], $t->ues))->toBe([['AU301', 'Rattrapage', LigneUe::ACQUISE], ['AU302', 'Normale', LigneUe::NON_ACQUISE]]);
    $acfp = $this->profil->pourAuditeur($this->lie->refresh())->diplomes[1];
    // Autorisé à soutenir : 44 crédits par décision du jury, dont 22 d'UE validées.
    expect([$acfp->creditsCapitalises, $acfp->creditsDesUes])->toBe([44, 22])
        ->and(array_map(fn (LigneUe $u): string => $u->code, $acfp->uesRestantes))->toBe(['AU302']);
});

it('compte les UE d\'un redoublant de M1 dans l\'année où elles sont acquises', function (): void {
    $p = $this->profil->pourDossierArchive(($this->dossier)('90EFP014'));

    expect(array_map($this->resume, $p->tranches))->toBe([
        ['2024-2025', 'M1', 'M1', Tranche::ACMA, Tranche::DEFINITIVE, Tranche::NON_ADMIS],
        ['2025-2026', 'M1', 'M1', Tranche::ACMA, Tranche::DEFINITIVE, Tranche::ADMIS],
    ])
        ->and($p->diplomes)->toHaveCount(1)
        ->and($p->diplomes[0]->creditsCapitalises)->toBe(60)
        ->and($p->diplomes[0]->derniereDecision()?->annee)->toBe('2025-2026');
});

it('signale un conflit non arbitré sans rien compter, puis compte la note retenue', function (): void {
    $p = $this->profil->pourDossierArchive(($this->dossier)('90EFP003'));
    expect(array_map(fn (LigneUe $u): string => $u->mode, $p->tranches[0]->ues))->toBe([LigneUe::CONFLIT, LigneUe::CONFLIT])
        ->and($p->tranches[0]->signalements)->toContain('Notes en conflit (fiches fusionnées) : à arbitrer depuis la fiche d\'archive.')
        ->and($p->tranches[0]->mgp)->toBeNull();

    app(ArchivesAcma::class)->retenirNote(AcmaResultatUe::query()->where('cle_source', 'n:1007')->firstOrFail(), 'Relevé papier 2026', 'Note du relevé papier signé', $this->responsable);
    $ues = $this->profil->pourDossierArchive(($this->dossier)('90EFP003'))->tranches[0]->ues;

    expect(array_map(fn (LigneUe $u): array => [$u->note, $u->mode], $ues))->toBe([[15.0, LigneUe::ACQUISE]]);
});

it('rend le profil d\'un ancien sans compte depuis sa fiche d\'archive, naissance approximative comprise', function (): void {
    $p = $this->profil->pourDossierArchive(($this->dossier)('90EFP016'));

    expect($p->identite['naissance'])->toBe('vers 1975')
        ->and($p->identite['matricule'])->toBe('90EFP016')
        ->and(array_map($this->resume, $p->tranches))->toBe([['2024-2025', 'M2', 'M2-FFCP', Tranche::ACMA, Tranche::SANS_DECISION, null]]);
});

it('ne lit jamais 2026-2027 dans l\'archive, ni une inscription disparue de la source', function (): void {
    expect(array_map(fn (Tranche $t): string => $t->annee, $this->profil->pourDossierArchive(($this->dossier)('24EFP917'))->tranches))->toBe(['2025-2026']);

    RepriseAcma::mode(true);
    DB::table('acma_inscriptions')->where('cle_source', '24EFP917|2025-2026|AUCO5')->update(['retire_de_la_source_at' => now()]);
    RepriseAcma::mode(false);

    expect($this->profil->pourDossierArchive(($this->dossier)('24EFP917'))->vide())->toBeTrue();
});

it('rend les seules années du dossier demandé', function (): void {
    $ids = fn (AcmaDossier $d): array => array_map(fn (Tranche $t): ?string => $t->reference, $this->profil->pourDossierArchive($d)->tranches);

    expect($ids(($this->dossier)('90EFP014')))->toBe(AcmaInscription::query()->whereHas('dossier', fn ($q) => $q->where('matricule', '90EFP014'))->orderBy('annee')->pluck('uuid')->all());
});

it('ne compte rien d\'une année présente dans deux fiches d\'archive liées au même auditeur, et le signale', function (): void {
    app(ArchivesAcma::class)->arbitrer(($this->dossier)('90EFP014'), 'lie', $this->lie, 'Même personne, fiche en double dans ACMA', ($this->compte)('admin'));

    $p = $this->profil->pourAuditeur($this->lie->refresh());
    $doublon = collect($p->tranches)->first(fn (Tranche $t): bool => $t->annee === '2024-2025');

    expect([$doublon->statut, $doublon->decision, $doublon->mention])->toBe([Tranche::SANS_DECISION, null, null])
        ->and($doublon->signalements)->toContain('Année en double dans l\'archive (deux fiches) : rien n\'est compté avant arbitrage.')
        // Le M1 admis de 2025-2026 (seconde fiche) reste compté.
        ->and(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises], $p->diplomes))->toBe([['M1', 60], ['M2-ACFP', 0]]);
});

it('réunit au M2 admis les UE acquises l\'année précédente dans la même option, à 60 crédits exactement', function (): void {
    $m2 = M2SurDeuxAnnees::construire();
    app(ArchivesAcma::class)->transcrireDecision($m2, 'admis', '13,17', false, 'PV n° 9/2026', 'PV du jury spécial signé', $this->responsable);

    $p = $this->profil->pourAuditeur($this->lie->refresh());
    $t = collect($p->tranches)->last();

    expect([$t->annee, $t->creditsAcquis, $t->moyenne])->toBe(['2025-2026', 60, 13.17])
        ->and(array_map(fn (LigneUe $u): array => [$u->code, $u->mode, $u->anneeAcquisition], $t->ues))
        ->toBe([['AU301', LigneUe::ACQUISE, null], ['AU302', LigneUe::CAPITALISEE, '2024-2025']])
        // Une UE ne compte qu'une fois dans le diplôme.
        ->and(collect($p->diplomes)->firstWhere('cle', 'M2-ACFP')->creditsCapitalises)->toBe(60)
        ->and(collect($p->diplomes)->firstWhere('cle', 'M2-ACFP')->creditsDesUes)->toBeNull();
});

it('ne réunit rien hors de 60 crédits, dans une autre option, sans décision ou sans admission', function (int $credits, string $parcours, ?string $decision, string $jury): void {
    $m2 = M2SurDeuxAnnees::construire($credits, $parcours, $decision);
    app(ArchivesAcma::class)->transcrireDecision($m2, $jury, '13,17', false, 'PV n° 9/2026', 'PV du jury spécial signé', $this->responsable);

    $t = collect($this->profil->pourAuditeur($this->lie->refresh())->tranches)->last();

    expect($t->annee)->toBe('2025-2026')
        ->and(array_map(fn (LigneUe $u): string => $u->mode, $t->ues))->toBe([LigneUe::ACQUISE, LigneUe::NON_ACQUISE])
        ->and($t->creditsAcquis)->not->toBe(60);
})->with([
    'trop peu de crédits' => [30, 'ACFP', 'non_admis', 'admis'],
    'trop de crédits' => [44, 'ACFP', 'non_admis', 'admis'],
    'autre option' => [38, 'FFCP', 'non_admis', 'admis'],
    'année sans décision' => [38, 'ACFP', null, 'admis'],
    'pas admis' => [38, 'ACFP', 'non_admis', 'autorise_soutenir'],
]);
