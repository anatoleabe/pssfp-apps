<?php

declare(strict_types=1);

use App\Models\AcmaComplement;
use App\Models\AcmaInscription;
use App\Models\User;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\ImportDecisionsPv;
use App\Services\Acma\Reprise\RepriseAcma;
use App\Support\Journaux;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\Acma\TransitAcma;

uses()->group('acma');

/* Import des décisions d'un PV signé (lot 15e, §5.3, R5). Jeu fictif de la reprise ACMA. */

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    $this->compte = fn (string $role): User => tap(User::factory()->create(['email' => $role.'-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole($role));
    TransitAcma::construire();
    app(RepriseAcma::class)->executer(($this->compte)('admin'), null, true);
    $this->responsable = ($this->compte)('scolarite_responsable');
    $this->import = app(ImportDecisionsPv::class);
    $this->inscription = fn (string $matricule): AcmaInscription => AcmaInscription::query()
        ->whereHas('dossier', fn ($d) => $d->where('matricule', $matricule))->where('annee', '2025-2026')->where('niveau', 'M1')->firstOrFail();
    // Fichier du PV de M1 2025-2026 : une ligne par catégorie.
    $this->lignes = [
        ['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'Admis', 'moyenne' => '12,5'],
        ['ligne' => 3, 'matricule' => '90efp012 ', 'decision' => 'NON ADMIS', 'moyenne' => ''],
        ['ligne' => 4, 'matricule' => '90EFP014', 'decision' => 'admis', 'moyenne' => '13.9'],
        ['ligne' => 5, 'matricule' => '90EFP002', 'decision' => 'admis', 'moyenne' => '10'],
        ['ligne' => 6, 'matricule' => '90EFP999', 'decision' => 'admis', 'moyenne' => '11'],
        ['ligne' => 7, 'matricule' => '90EFP003', 'decision' => 'admis', 'moyenne' => '25'],
        ['ligne' => 8, 'matricule' => '90EFP013', 'decision' => 'admis', 'moyenne' => '12'],
        ['ligne' => 9, 'matricule' => '90EFP013', 'decision' => 'non admis', 'moyenne' => '9'],
        ['ligne' => 10, 'matricule' => '90EFP777', 'decision' => 'peut-être', 'moyenne' => ''],
    ];
    $this->classeur = function (array $lignes, array $entetes = ['Matricule', 'Décision', 'Moyenne']): string {
        $classeur = new Spreadsheet;
        $classeur->getActiveSheet()->fromArray([$entetes, ...$lignes]);
        $chemin = tempnam(sys_get_temp_dir(), 'pv').'.xlsx';
        (new Xlsx($classeur))->save($chemin);

        return $chemin;
    };
});

it('range chaque ligne du PV dans sa catégorie, sans rien écrire', function (): void {
    $apercu = $this->import->apercu('2025-2026', 'M1', $this->lignes);

    expect(collect($apercu['lignes'])->pluck('categorie', 'ligne')->all())->toBe([
        2 => 'a_transcrire', 3 => 'a_transcrire', 4 => 'identique', 5 => 'differente', 6 => 'inconnu',
        7 => 'invalide', 8 => 'doublon', 9 => 'doublon', 10 => 'invalide',
    ])
        ->and($apercu['comptes'])->toMatchArray(['a_transcrire' => 2, 'identique' => 1, 'differente' => 1, 'inconnu' => 1, 'invalide' => 2, 'doublon' => 2, 'deja_transcrite' => 0])
        // Sans décision dans ACMA et absente du fichier.
        ->and($apercu['sans_ligne'])->toBe(['90EFP015'])
        ->and(AcmaComplement::query()->count())->toBe(0);
});

it('écrit les décisions à transcrire en une fois, avec une seule entrée de journal sans identité', function (): void {
    Activity::query()->delete();

    $comptes = $this->import->enregistrer('2025-2026', 'M1', $this->lignes, 'PV n° 12/2026', 'PV de délibération signé du M1 2025-2026', $this->responsable);

    expect($comptes['a_transcrire'])->toBe(2)
        ->and(ArchivesAcma::decision(($this->inscription)('90EFP011'))['libelle'])->toStartWith('Admis — décision transcrite du PV n° 12/2026')
        ->and(ArchivesAcma::moyenne(($this->inscription)('90EFP011')))->toStartWith('12,50 — transcrite du PV n° 12/2026')
        ->and(ArchivesAcma::decision(($this->inscription)('90EFP012'))['code'])->toBe('non_admis')
        ->and(ArchivesAcma::moyenne(($this->inscription)('90EFP012')))->toStartWith('Non portée au PV')
        // Une décision d'ACMA n'est jamais remplacée.
        ->and(ArchivesAcma::decision(($this->inscription)('90EFP002'))['code'])->toBe('non_admis')
        ->and(AcmaComplement::query()->count())->toBe(4);
    $journal = Activity::query()->where('log_name', Journaux::ARCHIVES)->get();
    expect($journal)->toHaveCount(1)
        ->and($journal->first()->event)->toBe('decisions_pv_importees')
        ->and($journal->first()->properties->all())->toMatchArray(['annee' => '2025-2026', 'niveau' => 'M1', 'reference' => 'PV n° 12/2026'])
        ->and(json_encode($journal->first()->properties))->not->toContain('90EFP');
});

it('ne réécrit pas une décision déjà transcrite au second import du même fichier', function (): void {
    $this->import->enregistrer('2025-2026', 'M1', $this->lignes, 'PV n° 12/2026', 'PV de délibération signé du M1 2025-2026', $this->responsable);

    $apercu = $this->import->apercu('2025-2026', 'M1', $this->lignes);

    expect($apercu['comptes']['a_transcrire'])->toBe(0)->and($apercu['comptes']['deja_transcrite'])->toBe(2);
    expect($this->import->enregistrer('2025-2026', 'M1', $this->lignes, 'PV n° 12/2026', 'Second import du même PV signé', $this->responsable)['a_transcrire'])->toBe(0)
        ->and(AcmaComplement::query()->count())->toBe(4);
});

it('refuse sans motif ni référence, et sans rien écrire', function (): void {
    expect(fn () => $this->import->enregistrer('2025-2026', 'M1', $this->lignes, 'PV n° 12/2026', 'court', $this->responsable))
        ->toThrow(InvalidArgumentException::class, 'motif');
    expect(fn () => $this->import->enregistrer('2025-2026', 'M1', $this->lignes, ' ', 'PV de délibération signé du M1 2025-2026', $this->responsable))
        ->toThrow(InvalidArgumentException::class, 'référence');
    expect(AcmaComplement::query()->count())->toBe(0);
});

it('refuse l\'import à un compte sans la permission', function (): void {
    $sansDroit = User::factory()->create();

    expect(fn () => $this->import->enregistrer('2025-2026', 'M1', $this->lignes, 'PV n° 12/2026', 'PV de délibération signé du M1 2025-2026', $sansDroit))
        ->toThrow(AuthorizationException::class);
    expect(AcmaComplement::query()->count())->toBe(0);
});

it('lit un classeur Excel et un CSV à points-virgules, avec ou sans accent dans les en-têtes', function (): void {
    $xlsx = ($this->classeur)([['90EFP011', 'Admis', '12,5'], ['', '', ''], ['90EFP012', 'ajourné', null]]);
    $csv = tempnam(sys_get_temp_dir(), 'pv').'.csv';
    file_put_contents($csv, "matricule;decision;moyenne\n90EFP011;admis;12,5\n");

    expect($this->import->lire($xlsx, 'pv.xlsx'))->toBe([
        ['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'Admis', 'moyenne' => '12,5', 'option' => ''],
        ['ligne' => 4, 'matricule' => '90EFP012', 'decision' => 'ajourné', 'moyenne' => '', 'option' => ''],
    ])
        ->and($this->import->lire($csv, 'pv.csv'))->toBe([['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'admis', 'moyenne' => '12,5', 'option' => '']])
        ->and(collect($this->import->apercu('2025-2026', 'M1', $this->import->lire($xlsx, 'pv.xlsx'))['lignes'])->pluck('categorie')->all())
        ->toBe(['a_transcrire', 'a_transcrire']);
});

it('refuse un fichier sans les colonnes attendues, d\'un autre format, ou trop long', function (): void {
    expect(fn () => $this->import->lire(($this->classeur)([['90EFP011', 'admis']], ['Nom', 'Décision']), 'pv.xlsx'))
        ->toThrow(InvalidArgumentException::class, 'colonne « matricule »');
    expect(fn () => $this->import->lire(($this->classeur)([]), 'pv.pdf'))
        ->toThrow(InvalidArgumentException::class, 'Excel (.xlsx) ou CSV');
    $long = array_fill(0, ImportDecisionsPv::MAX_LIGNES + 1, ['90EFP011', 'admis', '12']);
    expect(fn () => $this->import->lire(($this->classeur)($long), 'pv.xlsx'))
        ->toThrow(InvalidArgumentException::class, (string) ImportDecisionsPv::MAX_LIGNES);
});

it('prend la valeur enregistrée par Excel pour une formule, sans la recalculer', function (): void {
    $classeur = new Spreadsheet;
    $feuille = $classeur->getActiveSheet();
    $feuille->fromArray([['matricule', 'decision', 'moyenne'], ['90EFP011', 'admis', null]]);
    $feuille->setCellValue('C2', '=(12+13)/2');
    $chemin = tempnam(sys_get_temp_dir(), 'pv').'.xlsx';
    (new Xlsx($classeur))->save($chemin);

    expect($this->import->lire($chemin, 'pv.xlsx'))->toBe([['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'admis', 'moyenne' => '12.5', 'option' => '']]);
});

it('n\'écrit jamais deux fois la même décision, même si deux imports se croisent', function (): void {
    $ligne = ['inscription' => ($this->inscription)('90EFP011'), 'decision' => 'admis', 'moyenne' => '12'];
    $archives = app(ArchivesAcma::class);
    $archives->transcrireDecisionsPv([$ligne], 'PV n° 12/2026', 'PV de délibération signé du M1 2025-2026', $this->responsable, []);

    expect(fn () => $archives->transcrireDecisionsPv([$ligne], 'PV n° 12/2026', 'Second envoi du même aperçu', $this->responsable, []))
        ->toThrow(InvalidArgumentException::class, 'relancez l\'import');
    expect(AcmaComplement::query()->count())->toBe(2);
});

it('lit les sigles des PV : AD, AS et AJ', function (): void {
    $apercu = $this->import->apercu('2025-2026', 'M2', [
        ['ligne' => 2, 'matricule' => '90EFP015', 'decision' => 'AS', 'moyenne' => '13,72'],
        ['ligne' => 3, 'matricule' => '24EFP917', 'decision' => 'AJ', 'moyenne' => '11,68'],
        ['ligne' => 4, 'matricule' => '90EFP001', 'decision' => 'A.D.', 'moyenne' => '15'],
    ]);

    expect(collect($apercu['lignes'])->pluck('decision', 'matricule')->all())
        ->toBe(['90EFP015' => 'autorise_soutenir', '24EFP917' => 'non_admis', '90EFP001' => 'admis'])
        ->and($apercu['comptes']['a_transcrire'])->toBe(3);
    $this->import->enregistrer('2025-2026', 'M2', [['ligne' => 2, 'matricule' => '90EFP015', 'decision' => 'AS', 'moyenne' => '13,72']],
        'PV n° 4/2026', 'PV annuel de synthèse du M2 signé', $this->responsable);
    expect(ArchivesAcma::decision(AcmaInscription::query()->where('cle_source', '90EFP015|2025-2026|GTFP5')->firstOrFail())['code'])->toBe('autorise_soutenir');
});

describe('deux inscriptions la même année', function (): void {
    beforeEach(function (): void {
        // 90EFP015 est en GTFP : une seconde inscription M2 la même année, en MPP, sans décision.
        $this->gtfp = AcmaInscription::query()->where('cle_source', '90EFP015|2025-2026|GTFP5')->firstOrFail();
        $this->mpp = $this->gtfp->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'cle_source' => '90EFP015|2025-2026|MPP5', 'niveau_acma' => 'MPP5', 'parcours' => 'MPP']);
        DB::transaction(function (): void {
            RepriseAcma::mode(true);
            $this->mpp->save();
            RepriseAcma::mode(false);
        });
        $this->ligne = fn (string $option, string $decision = 'AD', int $n = 2): array => ['ligne' => $n, 'matricule' => '90EFP015', 'decision' => $decision, 'moyenne' => '13,72', 'option' => $option];
        $this->apercu = fn (array ...$lignes): array => $this->import->apercu('2025-2026', 'M2', $lignes);
    });

    it('n\'écrit rien sans option : la ligne est à préciser, avec les options d\'ACMA', function (): void {
        $apercu = ($this->apercu)(($this->ligne)(''));

        expect($apercu['lignes'][0])->toMatchArray(['categorie' => 'ambigu', 'options' => ['GTFP', 'MPP'], 'inscription_id' => null])
            ->and($this->import->enregistrer('2025-2026', 'M2', [($this->ligne)('')], 'PV n° 4/2026', 'PV annuel de synthèse du M2 signé', $this->responsable)['ambigu'])->toBe(1)
            ->and(AcmaComplement::query()->count())->toBe(0);
    });

    it('écrit la décision sur l\'option donnée, et seulement sur elle', function (string $option, string $attendue): void {
        $this->import->enregistrer('2025-2026', 'M2', [($this->ligne)($option)], 'PV n° 4/2026', 'PV annuel de synthèse du M2 signé', $this->responsable);

        $autre = $attendue === 'gtfp' ? 'mpp' : 'gtfp';
        expect(ArchivesAcma::decision($this->{$attendue}->fresh())['code'])->toBe('admis')
            ->and(AcmaComplement::query()->where('inscription_id', $this->{$autre}->id)->count())->toBe(0);
    })->with([['GTFP', 'gtfp'], ['gtfpl ', 'gtfp'], ["MPP\u{00A0}", 'mpp']]);

    it('refuse une option absente d\'ACMA ou illisible, même pour une inscription unique', function (): void {
        expect(($this->apercu)(($this->ligne)('EPGP'))['lignes'][0]['categorie'])->toBe('ambigu')
            ->and(($this->apercu)(($this->ligne)('option 3'))['lignes'][0]['categorie'])->toBe('invalide')
            ->and($this->import->apercu('2025-2026', 'M1', [['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'AD', 'moyenne' => '', 'option' => 'MPP']])['lignes'][0])
            ->toMatchArray(['categorie' => 'ambigu', 'options' => ['TC']]);
    });

    it('accepte deux lignes d\'un matricule sur deux options, pas deux fois la même', function (): void {
        expect(collect(($this->apercu)(($this->ligne)('GTFP'), ($this->ligne)('MPP', 'AJ', 3))['lignes'])->pluck('categorie')->all())->toBe(['a_transcrire', 'a_transcrire'])
            ->and(collect(($this->apercu)(($this->ligne)('GTFP'), ($this->ligne)('GTFPL', 'AJ', 3))['lignes'])->pluck('categorie')->all())->toBe(['doublon', 'doublon'])
            ->and(collect(($this->apercu)(($this->ligne)('GTFP'), ($this->ligne)('', 'AJ', 3))['lignes'])->pluck('categorie')->all())->toBe(['doublon', 'doublon']);
    });

    it('liste la seconde inscription que le fichier ne vise pas', function (): void {
        expect(($this->apercu)(($this->ligne)('GTFP'))['sans_ligne'])->toContain('90EFP015 (MPP)')->not->toContain('90EFP015 (GTFP)')
            ->and(($this->apercu)(($this->ligne)(''))['sans_ligne'])->not->toContain('90EFP015 (MPP)');
    });
});

it('lit la colonne option quand le fichier en a une', function (): void {
    $xlsx = ($this->classeur)([['90EFP011', 'AD', '12', 'TC']], ['Matricule', 'Décision', 'Moyenne', 'Option']);

    expect($this->import->lire($xlsx, 'pv.xlsx'))->toBe([['ligne' => 2, 'matricule' => '90EFP011', 'decision' => 'AD', 'moyenne' => '12', 'option' => 'TC']]);
});
