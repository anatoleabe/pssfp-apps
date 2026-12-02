<?php

declare(strict_types=1);

use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;

/*
 * Un réglage jamais enregistré (valeur par défaut) était relu en base à
 * chaque appel : Cache::rememberForever ne garde pas une valeur nulle.
 * Mesuré en prod le 01/12/2026 : 6 à 8 lectures de `app_settings` par page
 * de l'administration.
 */

function lecturesReglages(callable $fn): int
{
    $n = 0;
    DB::listen(function ($e) use (&$n): void {
        if (str_contains($e->sql, 'app_settings')) {
            $n++;
        }
    });
    $fn();

    return $n;
}

it('ne relit pas en base un réglage absent', function (): void {
    $n = lecturesReglages(function (): void {
        expect(AppSettings::get('reglage.absent', 'défaut'))->toBe('défaut');
        expect(AppSettings::get('reglage.absent', 'autre'))->toBe('autre');
        expect(AppSettings::get('reglage.absent'))->toBeNull();
    });

    expect($n)->toBe(1);
});

it('ne relit pas en base un réglage enregistré', function (): void {
    AppSettings::set('reglage.present', ['a' => 1]);

    $n = lecturesReglages(function (): void {
        expect(AppSettings::get('reglage.present'))->toBe(['a' => 1]);
        expect(AppSettings::get('reglage.present'))->toBe(['a' => 1]);
    });

    expect($n)->toBe(1);
});

it('voit tout de suite une valeur enregistrée après une lecture à vide', function (): void {
    expect(AppSettings::get('reglage.tardif', 5))->toBe(5);

    AppSettings::set('reglage.tardif', 12);

    expect(AppSettings::get('reglage.tardif', 5))->toBe(12);
});

it('revient à la valeur par défaut après un oubli', function (): void {
    AppSettings::set('reglage.oublie', 'x');
    expect(AppSettings::get('reglage.oublie'))->toBe('x');

    DB::table('app_settings')->where('key', 'reglage.oublie')->delete();
    AppSettings::forget('reglage.oublie');

    expect(AppSettings::get('reglage.oublie', 'défaut'))->toBe('défaut');
});
