<?php

declare(strict_types=1);

use App\Filament\Resources\ActeResource;
use App\Filament\Resources\ErreurTechniqueResource;
use App\Filament\Widgets\ATraiterWidget;
use App\Models\ErreurTechnique;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Pages\Dashboard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Rapidité de l'administration (01/12/2026). Mesuré en prod : chaque pastille du menu était comptée
 * deux fois par page (le lien du logo reconstruisait toute la navigation pour trouver l'accueil),
 * puis recomptée à chaque page. Le menu et « À traiter » gardent désormais les pastilles une minute ;
 * un écran qui appelle getNavigationBadge() lui-même reste à jour.
 */
uses()->group('filament');

beforeEach(function (): void {
    config()->set('pssfp.filament.require_2fa', false);
    $this->seed(RolePermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(['email' => 'admin-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole('admin')));
});

function requetesSurActes(callable $fn): int
{
    $n = 0;
    DB::listen(function ($e) use (&$n): void {
        if (str_contains($e->sql, 'from "actes"')) {
            $n++;
        }
    });
    $fn();

    return $n;
}

it('ne compte qu\'une fois chaque pastille du menu sur une page', function (): void {
    expect(requetesSurActes(fn () => $this->get(ErreurTechniqueResource::getUrl('index'))->assertOk()))->toBe(1);
});

it('garde les pastilles du menu d\'une page à l\'autre', function (): void {
    // Chaque page reconstruit le menu en prod ; les tests gardent la navigation entre deux requêtes,
    // d'où l'appel direct.
    expect(requetesSurActes(fn () => ActeResource::getNavigationItems()))->toBe(1)
        ->and(requetesSurActes(fn () => ActeResource::getNavigationItems()))->toBe(0);
});

it('laisse à jour la pastille lue par l\'écran lui-même', function (): void {
    $this->get(ErreurTechniqueResource::getUrl('index'))->assertOk();
    expect(ErreurTechniqueResource::getNavigationBadge())->toBeNull();

    ErreurTechnique::query()->create(['source' => ErreurTechnique::SOURCE_API, 'message' => 'Essai', 'created_at' => now()]);

    expect(ErreurTechniqueResource::getNavigationBadge())->toBe('1');
});

it('mène au tableau de bord depuis le logo', function (): void {
    expect(filament()->getHomeUrl())->toBe(Dashboard::getUrl());
});

it('garde les pastilles propres à chaque utilisateur', function (): void {
    ActeResource::getNavigationItems();
    $this->actingAs(tap(User::factory()->create(['email' => 'admin2-'.Str::random(6).'@pssfp.local']), fn (User $u) => $u->assignRole('admin')));

    expect(requetesSurActes(fn () => ActeResource::getNavigationItems()))->toBe(1);
});

it('compte une seule fois chaque pastille sur le tableau de bord, menu et « À traiter » compris', function (): void {
    expect(requetesSurActes(function (): void {
        $this->get(Dashboard::getUrl())->assertOk();
        Livewire::test(ATraiterWidget::class)->assertOk();
    }))->toBe(1);
});
