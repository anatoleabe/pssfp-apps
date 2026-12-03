<?php

declare(strict_types=1);

use App\Filament\Resources\ArchiveAcmaResource\Pages\ViewArchiveAcma;
use App\Livewire\NotesAcmaAuditeur;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\DocumentDelivre;
use App\Models\InscriptionAnnuelle;
use App\Models\RegleEvaluation;
use App\Models\Role;
use App\Models\User;
use App\Models\Versement;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\DocumentsHistoriques;
use App\Services\Acma\Reprise\GelArchive;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Services\Lmd\DocumentsOfficiels;
use App\Services\Lmd\PresentationReleve;
use App\Support\CandidatureObjectStorage;
use App\Support\Journaux;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Acma\M2SurDeuxAnnees;
use Tests\Support\Acma\TransitAcma;

uses()->group('acma');

/* Relevé de notes d'après l'archive ACMA (lot 15e, §5.4 ; R3, R6, R7). Jeu fictif de la reprise. */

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
    $this->responsable = ($this->compte)('scolarite_responsable');
    // Seul l'administrateur délivre les relevés (décision du 01/12/2026) ; le responsable complète l'archive.
    $this->admin = ($this->compte)('admin');
    $this->service = app(DocumentsHistoriques::class);
    $this->inscription = fn (string $cle): AcmaInscription => AcmaInscription::query()->where('cle_source', $cle)->firstOrFail();
    $this->geler = fn () => app(GelArchive::class)->geler(($this->compte)('admin'));
});

it('ne délivre aucun relevé tant que l\'archive n\'est pas gelée', function (): void {
    expect($this->service->indisponibilite(($this->inscription)('90EFP001|2024-2025|FPTC4')))->toContain('pas encore gelée');
    ($this->geler)();
    expect($this->service->indisponibilite(($this->inscription)('90EFP001|2024-2025|FPTC4')))->toBeNull();
});

it('délivre un relevé numéroté, scellé, au format officiel, et rend le même au second appel', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');

    $donnees = $this->service->donnees($inscription);
    $document = $this->service->obtenir($inscription, $this->admin);

    expect($document->numero)->toBe('RH-2024-000001')
        ->and($document->type)->toBe(DocumentDelivre::RELEVE_HISTORIQUE)
        ->and($document->acma_inscription_id)->toBe($inscription->id)
        ->and($document->auditeur_id)->toBe($this->lie->id)
        ->and($document->inscription_annuelle_id)->toBeNull()
        ->and($document->titulaire)->toBe(AcmaDossier::query()->where('matricule', '90EFP001')->value('nom_complet'))
        ->and(hash('sha256', app(DocumentsOfficiels::class)->contenu($document)))->toBe($document->sha256)
        ->and($donnees['decision'])->toBe('Admis')
        ->and($donnees['moyenne'])->toBe(13.5)
        ->and($donnees['source_decision'])->toBe('décision enregistrée dans ACMA')
        ->and($donnees['naissance'])->toStartWith('12/03/1985')
        ->and($donnees['ues'])->toHaveCount(2)
        ->and(array_keys($donnees['ues'][0]))->toBe(['semestre', 'code', 'intitule', 'intitule_en', 'credits', 'note', 'session', 'acquise'])
        ->and($this->service->obtenir($inscription, $this->admin)->id)->toBe($document->id);
    // Même rendu que le relevé officiel, sans grade ni mention (Q12).
    $html = view('pdf.lmd.releve-historique', ['releve' => $donnees['releve'], 'numero' => $document->numero, 'code' => 'X', 'url' => 'u', 'qr' => '', 'edite_le' => now()])->render();
    expect($html)->toContain('Le Doyen')->toContain('The Dean')->toContain(e('Établi d\'après les archives du logiciel ACMA'))
        ->toContain('RELEVÉ DE NOTES')->toContain('FINANCES PUBLIQUES')->toContain('Option')
        ->toContain('Il n\'est délivré qu\'un seul exemplaire');

    $this->getJson('/v1/documents/verification/'.$document->code_verification)->assertOk()
        ->assertJsonPath('data.libelle', 'Relevé de notes (archives)')->assertJsonPath('data.numero', 'RH-2024-000001')
        ->assertJsonMissingPath('data.matricule')->assertJsonMissingPath('data.moyenne');
});

it('refuse un relevé sans notes, avec un conflit non arbitré, une naissance incertaine ou sans décision, puis le délivre une fois complété', function (): void {
    ($this->geler)();
    $archives = app(ArchivesAcma::class);

    expect($this->service->indisponibilite(($this->inscription)('90EFP011|2025-2026|FPTC4')))->toContain('Aucune note');

    $conflit = ($this->inscription)('90EFP003|2025-2026|FPTC4');
    expect($this->service->indisponibilite($conflit))->toContain('en conflit');
    $archives->retenirNote(AcmaResultatUe::query()->where('cle_source', 'n:1007')->firstOrFail(), 'Relevé papier 2026', 'Note du relevé papier signé', $this->responsable);
    expect($this->service->indisponibilite($conflit))->toBeNull();

    $vers = ($this->inscription)('90EFP016|2024-2025|FFCP5');
    expect($this->service->indisponibilite($vers))->toContain('Date de naissance incertaine');
    $archives->completerDateNaissance($vers->dossier, '1975-06-01', 'Dossier papier', 'Date relevée sur l\'acte de naissance', $this->responsable);
    expect($this->service->indisponibilite($vers))->toContain('Aucune décision');
    $archives->transcrireDecision($vers, 'admis', '12,25', false, 'PV n° 3/2025', 'PV de délibération signé du M2', $this->responsable);
    expect($this->service->indisponibilite($vers))->toBeNull()
        ->and($this->service->donnees($vers)['moyenne'])->toBe(12.25)
        ->and($this->service->donnees($vers)['source_decision'])->toBe('décision transcrite du PV n° 3/2025');

    // Le PV sans moyenne laisse la moyenne enregistrée dans ACMA, jamais la moyenne recalculée.
    $sansMoyenne = ($this->inscription)('90EFP008|2022-2023|FPTC4');
    $archives->transcrireDecision($sansMoyenne, 'admis', null, true, 'PV n° 7/2023', 'PV de délibération signé du M1', $this->responsable);
    expect($this->service->donnees($sansMoyenne)['moyenne'])->toBe(13.7);
});

it('retient le relevé d\'un auditeur de la plateforme en retard de paiement, sauf levée de la restriction', function (): void {
    ($this->geler)();
    $bareme = BaremeScolarite::factory()->create(['annee_academique' => '2026-2027', 'niveau' => 'M2', 'tranche1_echeance' => now()->subMonth()->toDateString()]);
    $courante = InscriptionAnnuelle::factory()->create(['auditeur_id' => $this->lie->id, 'bareme_id' => $bareme->id]);
    Versement::factory()->create(['inscription_annuelle_id' => $courante->id, 'montant' => $bareme->montant_inscription]);
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');

    expect($this->service->indisponibilite($inscription))->toContain('en retard');
    app(DocumentsOfficiels::class)->leverRestriction($courante, 'Échéancier signé le 01/12/2026', ($this->compte)('admin'));
    expect($this->service->indisponibilite($inscription))->toBeNull();
});

it('réserve la délivrance à l\'administrateur', function (): void {
    ($this->geler)();

    foreach (['scolarite_agent', 'scolarite_responsable'] as $role) {
        expect(fn () => $this->service->obtenir(($this->inscription)('90EFP001|2024-2025|FPTC4'), ($this->compte)($role)))
            ->toThrow(AuthorizationException::class);
    }
    expect(DocumentDelivre::query()->count())->toBe(0);
});

it('refuse de compléter les données d\'un relevé délivré, jusqu\'à sa révocation', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    $document = $this->service->obtenir($inscription, $this->admin);
    $archives = app(ArchivesAcma::class);

    expect(fn () => $archives->completerDateNaissance($inscription->dossier, '1985-03-13', 'Dossier papier', 'Correction de la date de naissance', $this->responsable))
        ->toThrow(InvalidArgumentException::class, 'RH-2024-000001');

    app(DocumentsOfficiels::class)->revoquer($document, 'Date de naissance erronée sur le relevé', ($this->compte)('admin'));
    $archives->completerDateNaissance($inscription->dossier, '1985-03-13', 'Dossier papier', 'Correction de la date de naissance', $this->responsable);
    expect($this->service->obtenir($inscription, $this->admin)->numero)->toBe('RH-2024-000002')
        ->and($this->service->donnees($inscription)['naissance'])->toStartWith('13/03/1985');
});

it('ne se défait pas une fois un relevé délivré', function (): void {
    ($this->geler)();
    $this->service->obtenir(($this->inscription)('90EFP001|2024-2025|FPTC4'), $this->admin);
    $migration = require database_path('migrations/2026_12_23_100000_releves_historiques_acma.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'relevés historiques');
});

it('télécharge le relevé depuis la fiche d\'archive et depuis la fiche de l\'auditeur, au seul titulaire du droit', function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    $fiche = fn () => $this->livewire(ViewArchiveAcma::class, ['record' => $inscription->dossier->getRouteKey()]);

    $this->actingAs(($this->compte)('scolarite_agent'));
    $fiche()->assertActionHidden('releveHistorique');
    $this->livewire(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->assertDontSee('Relevé de notes 2024-2025')
        ->call('releve', $inscription->uuid)->assertForbidden();

    $this->actingAs($this->responsable);
    $fiche()->assertActionHidden('releveHistorique');

    $this->actingAs($this->admin);
    $fiche()->callAction('releveHistorique', data: ['inscription' => $inscription->uuid])->assertNotified('Relevé indisponible');
    expect(DocumentDelivre::query()->count())->toBe(0);

    ($this->geler)();
    $fiche()->callAction('releveHistorique', data: ['inscription' => $inscription->uuid])->assertFileDownloaded('releve-RH-2024-000001.pdf');
    $this->livewire(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->assertSee('Relevé de notes 2024-2025 M1')
        ->call('releve', $inscription->uuid)->assertFileDownloaded('releve-RH-2024-000001.pdf');
    expect(DocumentDelivre::query()->count())->toBe(1);

    // Une inscription d'un autre dossier n'est pas accessible depuis la fiche de cet auditeur.
    $autre = ($this->inscription)('90EFP014|2025-2026|FPTC4');
    $this->livewire(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->call('releve', $autre->uuid)->assertNotFound();
});

it('refuse en base un relevé historique mal rattaché, ou un second relevé en vigueur pour la même inscription', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    $document = $this->service->obtenir($inscription, $this->admin);
    $ligne = fn (array $champs): array => $champs + ['uuid' => (string) Str::uuid(), 'type' => DocumentDelivre::RELEVE_HISTORIQUE, 'numero' => 'RH-2024-'.Str::random(6),
        'code_verification' => Str::upper(Str::random(12)), 'titulaire' => 'ESSAI', 'chemin' => 'x.pdf', 'sha256' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now()];

    expect(fn () => DB::transaction(fn () => DB::table('documents_delivres')->insert($ligne(['acma_inscription_id' => null]))))
        ->toThrow(QueryException::class, 'documents_delivres_objet_check');
    expect(fn () => DB::transaction(fn () => DB::table('documents_delivres')->insert($ligne(['acma_inscription_id' => $inscription->id, 'inscription_annuelle_id' => InscriptionAnnuelle::factory()->create()->id]))))
        ->toThrow(QueryException::class, 'documents_delivres_objet_check');
    expect(fn () => DB::transaction(fn () => DB::table('documents_delivres')->insert($ligne(['acma_inscription_id' => $inscription->id]))))
        ->toThrow(QueryException::class, 'documents_delivres_historique_unique');
    expect(DocumentDelivre::query()->count())->toBe(1)->and($document->exists)->toBeTrue();
});

it('ne rend plus un relevé déjà délivré si l\'auditeur est passé en retard de paiement', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    $document = $this->service->obtenir($inscription, $this->admin);

    $bareme = BaremeScolarite::factory()->create(['annee_academique' => '2026-2027', 'niveau' => 'M2', 'tranche1_echeance' => now()->subMonth()->toDateString()]);
    $courante = InscriptionAnnuelle::factory()->create(['auditeur_id' => $this->lie->id, 'bareme_id' => $bareme->id]);
    Versement::factory()->create(['inscription_annuelle_id' => $courante->id, 'montant' => $bareme->montant_inscription]);

    expect(fn () => $this->service->obtenir($inscription, $this->admin))->toThrow(InvalidArgumentException::class, 'en retard');
    app(DocumentsOfficiels::class)->leverRestriction($courante, 'Échéancier signé le 01/12/2026', ($this->compte)('admin'));
    expect($this->service->obtenir($inscription, $this->admin)->id)->toBe($document->id);
});

it('calcule grades, moyenne pondérée et mention selon la grille nationale, et la décision par UE', function (): void {
    ($this->geler)();
    $donnees = $this->service->donnees(($this->inscription)('90EFP001|2024-2025|FPTC4'));
    $releve = $donnees['releve'];
    $attendu = fn (float $note): string => RegleEvaluation::gradeNational($note)['grade'];

    foreach ($releve['ues'] as $i => $ue) {
        expect($ue['grade'])->toBe($attendu($donnees['ues'][$i]['note']))
            ->and($ue['dec'])->toBe($donnees['ues'][$i]['acquise'] ? 'CA' : 'NC');
    }
    $acquises = array_filter($donnees['ues'], fn (array $u): bool => $u['acquise']);
    $mgp = array_sum(array_map(fn (array $u): float => RegleEvaluation::gradeNational($u['note'])['points'] * $u['credits'], $acquises))
        / array_sum(array_column($acquises, 'credits'));
    expect($releve['totaux']['mgp'])->toBe(round($mgp, 2))
        ->and($releve['totaux']['mention'])->toBe(RegleEvaluation::gradeNational(13.5)['appreciation'])
        ->and($releve['identite']['niveau'])->toBe('1')
        ->and($releve['identite']['specialite'])->toBe('Finances publiques')
        ->and($releve['identite']['option'])->toBe('TC')
        ->and(RegleEvaluation::gradeNational(12.0)['grade'])->toBe('B-')
        ->and(RegleEvaluation::gradeNational(16.45)['grade'])->toBe('A');
});

it('laisse l\'administrateur accorder la délivrance à la scolarité depuis les rôles', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');
    expect(fn () => $this->service->obtenir($inscription, $this->responsable))->toThrow(AuthorizationException::class);

    Role::findByName('scolarite_responsable', 'web')->givePermissionTo(DocumentsHistoriques::PERMISSION);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($this->service->obtenir($inscription, $this->responsable->fresh())->numero)->toBe('RH-2024-000001');
});

it('transcrit et imprime « autorisé à soutenir » (AS) pour un M2 dont la partie écrite est acquise', function (): void {
    ($this->geler)();
    $inscription = ($this->inscription)('90EFP015|2025-2026|GTFP5');
    app(ArchivesAcma::class)->transcrireDecision($inscription, 'autorise_soutenir', '13,72', false, 'PV n° 4/2026', 'PV annuel de synthèse du M2 signé', $this->responsable);

    $donnees = $this->service->donnees($inscription);
    expect($donnees['decision'])->toBe('Autorisé à soutenir')
        ->and($donnees['releve']['totaux']['decision'])->toBe('Autorisé à soutenir')
        ->and($donnees['releve']['totaux']['mention'])->toBe(RegleEvaluation::gradeNational(13.72)['appreciation'])
        ->and(ArchivesAcma::decision($inscription)['libelle'])->toStartWith('Autorisé à soutenir — décision transcrite du PV n° 4/2026');
});

it('montre au relevé du M2 admis les UE capitalisées l\'année précédente, et ses 60 crédits', function (): void {
    $m2 = M2SurDeuxAnnees::construire();
    app(ArchivesAcma::class)->transcrireDecision($m2, 'admis', '13,17', false, 'PV n° 9/2026', 'PV du jury spécial signé', $this->responsable);

    $releve = $this->service->donnees($m2, true)['releve'];

    expect(array_map(fn (array $u): array => [$u['code'], $u['dec']], $releve['ues']))->toBe([['AU301', 'CA'], ['AU302', 'CA 2024-2025']])
        ->and($releve['totaux']['credits'])->toBe('60 / 60')
        ->and($releve['totaux']['moyenne'])->toBe(13.17);
});

it('retient le relevé du M2 tant que l\'année qui le complète n\'a pas de décision', function (): void {
    $m2 = M2SurDeuxAnnees::construire(decision: null);
    app(ArchivesAcma::class)->transcrireDecision($m2, 'admis', '13,17', false, 'PV n° 9/2026', 'PV du jury spécial signé', $this->responsable);

    expect(fn () => $this->service->donnees($m2, true))->toThrow(InvalidArgumentException::class, 'se complète d\'une année précédente');

    app(ArchivesAcma::class)->transcrireDecision(($this->inscription)('90EFP001|2024-2025|AUCO5'), 'non_admis', null, true, 'PV n° 8/2025', 'PV du M2 signé', $this->responsable);
    expect($this->service->donnees($m2->refresh(), true)['releve']['totaux']['credits'])->toBe('60 / 60');
});

it('donne un aperçu avant le gel, sans rien délivrer, aux mêmes contrôles et au seul titulaire du droit', function (): void {
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');

    expect($this->service->apercu($inscription, $this->admin))->toStartWith('%PDF-')
        ->and(DocumentDelivre::query()->count())->toBe(0)
        ->and(Activity::query()->where('event', 'apercu_releve')->pluck('log_name')->sort()->values()->all())->toBe(collect([Journaux::ARCHIVES, 'lmd'])->sort()->values()->all());
    expect(fn () => $this->service->apercu(($this->inscription)('90EFP011|2025-2026|FPTC4'), $this->admin))->toThrow(InvalidArgumentException::class, 'Aucune note');
    expect(fn () => $this->service->apercu($inscription, $this->responsable))->toThrow(AuthorizationException::class);
    // La délivrance, elle, attend toujours le gel.
    expect(fn () => $this->service->obtenir($inscription, $this->admin))->toThrow(InvalidArgumentException::class, 'pas encore gelée');
});

it('n\'imprime ni numéro, ni code, ni QR sur un aperçu', function (): void {
    $releve = ['titre' => 'Relevé de notes', 'annee' => '2024-2025', 'identite' => PresentationReleve::identite('ALPHA', '12/03/1985', null, null, '90EFP001', 'M1', 'Tronc commun'), 'ues' => [],
        'totaux' => ['credits' => '60', 'moyenne' => 13.5, 'mgp' => null, 'mention' => null, 'decision' => 'Admis'], 'source' => ''];

    $html = view('pdf.lmd.releve-historique', ['releve' => $releve, 'numero' => '(aperçu)', 'code' => null, 'url' => null, 'qr' => null, 'edite_le' => now()])->render();

    expect($html)->toContain('Aperçu sans valeur')->not->toContain('Le Doyen')->not->toContain('seul exemplaire')->not->toContain('verifier')->not->toContain('code de vérification :')->not->toContain('<img src=""');
});

it('propose l\'aperçu du relevé sur la fiche d\'archive et sur la fiche de l\'auditeur, au seul administrateur', function (): void {
    $dossier = AcmaDossier::query()->where('matricule', '90EFP001')->firstOrFail();
    $inscription = ($this->inscription)('90EFP001|2024-2025|FPTC4');

    $this->actingAs($this->admin);
    Livewire::test(ViewArchiveAcma::class, ['record' => $dossier->getRouteKey()])
        ->callAction('apercuReleve', ['inscription' => $inscription->uuid])->assertFileDownloaded('apercu-releve-2024-2025-M1.pdf');
    Livewire::test(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->call('apercu', $inscription->uuid)->assertFileDownloaded('apercu-releve-2024-2025-M1.pdf');
    Livewire::test(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->call('apercu', ($this->inscription)('90EFP014|2025-2026|FPTC4')->uuid)->assertNotFound();

    $this->actingAs($this->responsable);
    Livewire::test(ViewArchiveAcma::class, ['record' => $dossier->getRouteKey()])->assertActionHidden('apercuReleve');
    Livewire::test(NotesAcmaAuditeur::class, ['auditeur' => $this->lie])->call('apercu', $inscription->uuid)->assertForbidden();
});
