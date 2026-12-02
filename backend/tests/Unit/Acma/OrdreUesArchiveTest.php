<?php

declare(strict_types=1);

use App\Models\AcmaResultatUe;
use App\Models\AcmaUnite;
use App\Services\Acma\TranchesArchive;

uses()->group('acma');

/* Ordre des UE d'un relevé d'archive : semestre puis code, comme avant le profil académique ; l'identifiant départage. */

it('range les UE par semestre puis par code, un code avant celui qu\'il préfixe', function (): void {
    $resultat = function (int $id, string $code, int $semestre): AcmaResultatUe {
        $r = (new AcmaResultatUe)->forceFill(['id' => $id, 'credits' => 4, 'moyenne' => 12, 'acquise' => true, 'en_conflit' => false, 'session' => 'normale']);

        return $r->setRelation('unite', (new AcmaUnite)->forceFill(['code_ue' => $code, 'semestre' => $semestre, 'intitule_fr' => $code]));
    };

    $ues = TranchesArchive::ues(collect([
        $resultat(1, 'RAD35-4', 1), $resultat(2, 'IPS030', 1), $resultat(3, 'RAD35', 1), $resultat(4, 'IPS03', 1), $resultat(5, 'AAA1', 2),
    ]), []);

    expect(array_column($ues, 'code'))->toBe(['IPS03', 'IPS030', 'RAD35', 'RAD35-4', 'AAA1']);
});
