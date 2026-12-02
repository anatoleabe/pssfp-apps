<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Concerns\BadgeMenuEnCache;
use App\Filament\Concerns\ChecksModuleAccess;
use App\Filament\Navigation\GroupeNavigation;
use App\Models\User;
use App\Support\BelongsToModule;
use App\Support\ModuleAccess;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * « À traiter » : en tête du tableau de bord, ce qui attend l'utilisateur
 * connecté, tous modules confondus (chantier « Socle », étape 3).
 *
 * Source unique : la pastille du menu de chaque écran (ressource ou page). Un écran entre ici
 * dès qu'il définit getNavigationBadge() ; ce qu'il compte, et pour qui, se
 * décide dans l'écran (droits, périmètre de l'agent). Seuls les écrans que
 * l'utilisateur peut ouvrir sont lus.
 */
#[BelongsToModule(ModuleAccess::CORE)]
final class ATraiterWidget extends StatsOverviewWidget
{
    use ChecksModuleAccess;

    protected static ?int $sort = -10;

    protected static ?string $pollingInterval = null;

    /** En tête de l'accueil : rendu avec la page, sans apparaître après coup (lot 34). */
    protected static bool $isLazy = false;

    protected ?string $heading = 'À traiter';

    public static function canView(): bool
    {
        // Socle commun : chaque écran lu filtre ensuite ses propres droits. Lot 34 : toujours visible, même vide.
        return self::moduleAllows();
    }

    protected function getStats(): array
    {
        $elements = self::elements(enCache: true);
        if ($elements === []) {
            return [Stat::make('Rien à traiter', 'À jour')->color('success')->descriptionIcon('heroicon-m-check-circle')
                ->description('Demandes, versements à confirmer, notes à saisir : ce qui vous attend apparaîtra ici.')];
        }

        return array_map(
            fn (array $e): Stat => Stat::make($e['libelle'], $e['nombre'])
                ->description($e['groupe'])
                ->descriptionIcon($e['icone'])
                ->color($e['couleur'])
                ->url($e['url']),
            $elements,
        );
    }

    /**
     * Écrans accessibles dont la pastille signale quelque chose, dans l'ordre
     * du menu. Le widget lit les pastilles du menu, gardées une minute (BadgeMenuEnCache) : sinon
     * chaque visite du tableau de bord refaisait tous les COUNT trois fois (01/12/2026).
     *
     * @return list<array{libelle: string, nombre: string, groupe: string, icone: string, couleur: string, url: string, ordre: array{int, int}}>
     */
    public static function elements(bool $enCache = false): array
    {
        $elements = [];

        $panel = Filament::getPanel('admin');

        /** @var class-string<resource>|class-string<Page> $ecran */
        foreach ([...$panel->getResources(), ...$panel->getPages()] as $ecran) {
            if (! $ecran::canAccess()) {
                continue;
            }
            [$nombre, $couleur, $infobulle] = $enCache && in_array(BadgeMenuEnCache::class, class_uses_recursive($ecran), true)
                ? $ecran::pastilleDuMenu()
                : [$ecran::getNavigationBadge(), $ecran::getNavigationBadgeColor(), $ecran::getNavigationBadgeTooltip()];
            if ($nombre === null) {
                continue;
            }
            $elements[] = [
                'libelle' => $infobulle ?? $ecran::getNavigationLabel(),
                'nombre' => $nombre,
                'groupe' => (string) $ecran::getNavigationGroup(),
                'icone' => (string) $ecran::getNavigationIcon(),
                'couleur' => is_string($couleur) ? $couleur : 'primary',
                'url' => is_subclass_of($ecran, Page::class) ? $ecran::getUrl() : $ecran::getUrl('index'),
                'ordre' => [(int) array_search($ecran::getNavigationGroup(), GroupeNavigation::ordrePour(auth()->user() instanceof User ? auth()->user() : null), true), (int) $ecran::getNavigationSort()],
            ];
        }

        usort($elements, fn (array $a, array $b): int => $a['ordre'] <=> $b['ordre']);

        return $elements;
    }
}
