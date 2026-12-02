<?php

declare(strict_types=1);

use App\Services\Lmd\CalculProfil;
use App\Services\Lmd\ProfilAcademique;
use App\Support\Profil\LigneUe;
use App\Support\Profil\Tranche;

uses()->group('lmd');

/* Profil académique, étape 2 : calculs purs (spec du profil académique §3 ; R3, R4, R7, R8, P1, P3). */

function ueProfil(string $code, ?int $credits, ?float $note, string $mode = LigneUe::ACQUISE): LigneUe
{
    return new LigneUe($code, 'UE '.$code, null, $credits, $note, null, 'S1', 'Normale', $mode);
}

/** @param  list<LigneUe>  $ues */
function trancheProfil(string $annee, string $niveau, ?string $option, array $ues, ?string $decision = Tranche::ADMIS, string $statut = Tranche::DEFINITIVE, ?float $moyenne = 13.0): Tranche
{
    return new Tranche($annee, $niveau, $option, $option, CalculProfil::cleDiplome($niveau, $option), Tranche::ACMA, $statut, $ues,
        $moyenne, null, null, $decision, null, null, 'essai', null);
}

it('calcule la MGP sur les UE acquises, pondérée par leurs crédits, avec la grille nationale', function (): void {
    // 16 → A (4 points) sur 4 crédits, 12 → B- (2,7) sur 2 crédits ; l'UE non acquise et la note absente n'y entrent pas.
    $mgp = CalculProfil::mgp([ueProfil('A', 4, 16.0), ueProfil('B', 2, 12.0), ueProfil('C', 6, 8.0, LigneUe::NON_ACQUISE), ueProfil('D', 3, null)]);

    expect($mgp)->toBe(round((4 * 4.0 + 2 * 2.7) / 6, 2))
        ->and(CalculProfil::mgp([ueProfil('C', 6, 8.0, LigneUe::NON_ACQUISE)]))->toBeNull();
});

it('ne donne une mention qu\'aux admis et aux autorisés à soutenir', function (): void {
    expect(CalculProfil::mention(14.0, Tranche::ADMIS))->toBe('Bien')
        ->and(CalculProfil::mention(14.0, Tranche::AUTORISE_SOUTENIR))->toBe('Bien')
        ->and(CalculProfil::mention(14.0, Tranche::NON_ADMIS))->toBeNull()
        ->and(CalculProfil::mention(null, Tranche::ADMIS))->toBeNull();
});

it('range le M1 sous un seul diplôme et chaque option de M2 sous le sien', function (): void {
    expect(CalculProfil::cleDiplome('M1', 'TC'))->toBe('M1')
        ->and(CalculProfil::cleDiplome('M1', null))->toBe('M1')
        ->and(CalculProfil::cleDiplome('M2', 'ACFP'))->toBe('M2-ACFP')
        ->and(CalculProfil::cleDiplome('M2', null))->toBe('M2-?');
});

it('compte une UE une seule fois, dans l\'année où elle est acquise, et pas la capitalisée du redoublement', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2024-2025', 'M1', 'TC', [ueProfil('FP1', 30, 14.0), ueProfil('FP2', 30, 9.0, LigneUe::NON_ACQUISE)], Tranche::NON_ADMIS),
        trancheProfil('2025-2026', 'M1', 'TC', [ueProfil('FP1', 30, 14.0, LigneUe::CAPITALISEE), ueProfil('FP2', 30, 13.0)]),
    ]);

    expect($diplomes)->toHaveCount(1)
        ->and($diplomes[0]->cle)->toBe('M1')
        ->and($diplomes[0]->creditsCapitalises)->toBe(60)
        ->and($diplomes[0]->creditsRestants())->toBe(0)
        ->and($diplomes[0]->uesRestantes)->toBe([])
        ->and($diplomes[0]->derniereDecision()?->annee)->toBe('2025-2026');
});

it('ne recompte pas une UE de même code acquise deux fois, ni une note absente', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2024-2025', 'M1', 'TC', [ueProfil('FP1', 30, 14.0), ueProfil('FP2', 30, null, LigneUe::NON_ACQUISE)], Tranche::NON_ADMIS),
        trancheProfil('2025-2026', 'M1', 'TC', [ueProfil('FP1', 30, 15.0), ueProfil('FP2', 30, null, LigneUe::NON_ACQUISE)], Tranche::NON_ADMIS),
    ]);

    expect($diplomes[0]->creditsCapitalises)->toBe(30)
        ->and(array_map(fn (LigneUe $u): string => $u->code, $diplomes[0]->uesRestantes))->toBe(['FP2']);
});

it('ne capitalise rien d\'une tranche provisoire, sans décision, ou d\'une UE en conflit', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2025-2026', 'M1', 'TC', [ueProfil('FP1', 30, 14.0), ueProfil('FP2', 30, 13.0, LigneUe::CONFLIT)], Tranche::NON_ADMIS),
        trancheProfil('2026-2027', 'M2', 'ACFP', [ueProfil('AU1', 44, 14.0)], Tranche::AUTORISE_SOUTENIR, Tranche::PROVISOIRE),
        trancheProfil('2026-2027', 'M2', 'MPP', [ueProfil('MP1', 44, 14.0)], null, Tranche::SANS_DECISION),
    ]);

    expect(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises], $diplomes))->toBe([['M1', 30], ['M2-ACFP', 0], ['M2-MPP', 0]]);
});

it('suit deux diplômes quand le M2 est refait dans une autre option', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2023-2024', 'M1', 'TC', [ueProfil('FP1', 60, 14.0)]),
        trancheProfil('2024-2025', 'M2', 'ACFP', [ueProfil('AU1', 44, 14.0), ueProfil('SOUT', 16, null, LigneUe::NON_ACQUISE)], Tranche::AUTORISE_SOUTENIR),
        trancheProfil('2025-2026', 'M2', 'MPP', [ueProfil('AU1', 20, 15.0), ueProfil('MP1', 40, 14.0)]),
    ]);

    expect(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises], $diplomes))->toBe([['M1', 60], ['M2-ACFP', 44], ['M2-MPP', 60]]);
});

it('calcule la moyenne de cycle pondérée par les crédits, seulement quand le M1 et le M2 sont admis', function (): void {
    $m1 = trancheProfil('2024-2025', 'M1', 'TC', [], Tranche::ADMIS, moyenne: 13.5);
    $m2 = trancheProfil('2025-2026', 'M2', 'ACFP', [], Tranche::ADMIS, moyenne: 14.25);

    expect(CalculProfil::moyenneCycle($m1, 60, $m2, 60))->toBe(13.88)
        ->and(CalculProfil::moyenneCycle($m1, 60, trancheProfil('2025-2026', 'M2', 'ACFP', [], Tranche::AUTORISE_SOUTENIR), 44))->toBeNull()
        ->and(CalculProfil::moyenneCycle($m1, 60, trancheProfil('2025-2026', 'M2', 'ACFP', [], Tranche::ADMIS, Tranche::PROVISOIRE), 60))->toBeNull()
        ->and(CalculProfil::moyenneCycle(null, 0, $m2, 60))->toBeNull();
});

it('donne des éligibilités indicatives aux seuils de 60 et 44 crédits', function (): void {
    // Décisions « ajourné » : seuls les crédits des UE comptent.
    $profil = fn (int $m1, int $m2): array => CalculProfil::eligibilites(CalculProfil::diplomes([
        trancheProfil('2024-2025', 'M1', 'TC', [ueProfil('FP1', $m1, 14.0)], Tranche::NON_ADMIS),
        trancheProfil('2025-2026', 'M2', 'ACFP', [ueProfil('AU1', $m2, 14.0)], Tranche::NON_ADMIS),
    ]));

    expect($profil(59, 43))->toBe(['passage_m2' => false, 'soutenance' => ['M2-ACFP' => false], 'diplome' => ['M2-ACFP' => false]])
        ->and($profil(60, 44))->toBe(['passage_m2' => true, 'soutenance' => ['M2-ACFP' => true], 'diplome' => ['M2-ACFP' => false]])
        ->and($profil(60, 60))->toBe(['passage_m2' => true, 'soutenance' => ['M2-ACFP' => true], 'diplome' => ['M2-ACFP' => true]]);
});

/* R1 : une année vient d'une seule source. */

function trancheSource(string $annee, string $niveau, string $source, string $statut = Tranche::DEFINITIVE): Tranche
{
    return new Tranche($annee, $niveau, 'TC', 'TC', 'M1', $source, $statut, [], null, null, null, null, null, null, $source, null);
}

it('garde la plateforme quand elle a délibéré l\'année, l\'archive sinon, et toujours la plateforme dès 2026-2027', function (): void {
    $sources = fn (array $plateforme, array $archive): array => array_map(
        fn (Tranche $t): string => $t->annee.' '.$t->niveau.' '.$t->source,
        ProfilAcademique::fusionner($plateforme, $archive),
    );

    // Inscription de 2025-2026 reprise sur la plateforme pour la scolarité, sans délibération : les résultats sont dans ACMA.
    expect($sources([trancheSource('2025-2026', 'M1', Tranche::PLATEFORME, Tranche::SANS_DECISION)], [trancheSource('2025-2026', 'M1', Tranche::ACMA)]))
        ->toBe(['2025-2026 M1 acma'])
        ->and($sources([trancheSource('2025-2026', 'M1', Tranche::PLATEFORME, Tranche::PROVISOIRE)], [trancheSource('2025-2026', 'M1', Tranche::ACMA)]))
        ->toBe(['2025-2026 M1 plateforme'])
        ->and($sources([trancheSource('2026-2027', 'M2', Tranche::PLATEFORME, Tranche::SANS_DECISION)], [trancheSource('2025-2026', 'M1', Tranche::ACMA)]))
        ->toBe(['2025-2026 M1 acma', '2026-2027 M2 plateforme'])
        ->and($sources([trancheSource('2024-2025', 'M2', Tranche::PLATEFORME, Tranche::SANS_DECISION)], []))
        ->toBe(['2024-2025 M2 plateforme']);
});

it('laisse la décision du jury primer : admis sans toutes les UE, le diplôme est complet et signalé', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2023-2024', 'M1', 'TC', [ueProfil('FP1', 30, 14.0), ueProfil('FP2', 30, 10.0, LigneUe::NON_ACQUISE)]),
        trancheProfil('2024-2025', 'M2', 'ACFP', [ueProfil('AU1', 30, 14.0), ueProfil('AU2', 30, 9.0, LigneUe::NON_ACQUISE)], Tranche::AUTORISE_SOUTENIR),
    ]);

    expect(array_map(fn ($d): array => [$d->cle, $d->creditsCapitalises, $d->creditsDesUes, $d->completeParLeJury()], $diplomes))
        ->toBe([['M1', 60, 30, true], ['M2-ACFP', 44, 30, true]])
        ->and($diplomes[0]->uesRestantes)->toBe([])
        ->and(array_map(fn (LigneUe $u): string => $u->code, $diplomes[1]->uesRestantes))->toBe(['AU2'])
        ->and(CalculProfil::eligibilites($diplomes))->toBe(['passage_m2' => true, 'soutenance' => ['M2-ACFP' => true], 'diplome' => ['M2-ACFP' => false]]);
});

it('pondère la moyenne de cycle par les 60 crédits de chaque diplôme, même admis sans toutes les UE', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2023-2024', 'M1', 'TC', [ueProfil('FP1', 30, 14.0)], moyenne: 12.0),
        trancheProfil('2024-2025', 'M2', 'ACFP', [ueProfil('AU1', 60, 14.0)], moyenne: 15.0),
    ]);

    expect(CalculProfil::moyennesCycle($diplomes))->toBe(['M2-ACFP' => 13.5]);
});

it('liste les UE restantes d\'après la dernière année qui a des notes', function (): void {
    $diplomes = CalculProfil::diplomes([
        trancheProfil('2025-2026', 'M1', 'TC', [ueProfil('FP1', 30, 14.0), ueProfil('FP2', 30, 9.0, LigneUe::NON_ACQUISE)], Tranche::NON_ADMIS),
        trancheProfil('2026-2027', 'M1', 'TC', [], null, Tranche::SANS_DECISION),
    ]);

    expect(array_map(fn (LigneUe $u): string => $u->code, $diplomes[0]->uesRestantes))->toBe(['FP2'])
        ->and($diplomes[0]->creditsRestants())->toBe(30);
});

it('garde deux options de M2 de la même année dans l\'archive, et la plateforme les remplace quand elle a délibéré', function (): void {
    $m2 = fn (string $option, string $source, string $statut = Tranche::DEFINITIVE): Tranche => new Tranche('2025-2026', 'M2', $option, $option,
        CalculProfil::cleDiplome('M2', $option), $source, $statut, [], null, null, null, null, null, null, $source, null);

    expect(array_map(fn (Tranche $t): string => $t->diplome.' '.$t->source, ProfilAcademique::fusionner([], [$m2('ACFP', Tranche::ACMA), $m2('GTFP', Tranche::ACMA)])))
        ->toBe(['M2-ACFP acma', 'M2-GTFP acma'])
        ->and(array_map(fn (Tranche $t): string => $t->diplome.' '.$t->source, ProfilAcademique::fusionner([$m2('MPP', Tranche::PLATEFORME)], [$m2('ACFP', Tranche::ACMA), $m2('GTFP', Tranche::ACMA)])))
        ->toBe(['M2-MPP plateforme']);
});
