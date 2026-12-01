<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Cache;

/**
 * Pastille du menu gardée une minute, par écran et par utilisateur (rapidité de
 * l'administration, 01/12/2026). Chaque pastille est un COUNT ; recomptées à chaque
 * page, elles faisaient une trentaine de requêtes. Le menu et « À traiter » lisent ce cache
 * (compte vieux d'une minute au plus) ; un écran qui appelle getNavigationBadge() reste à jour.
 *
 * Reprend Resource::getNavigationItems() et Page::getNavigationItems() de Filament 3.3,
 * qui ne diffèrent que par la route active.
 */
trait BadgeMenuEnCache
{
    /** Durée de vie d'une pastille du menu, en secondes. */
    private const DUREE_PASTILLE_MENU = 60;

    /**
     * Pastille, couleur et infobulle de l'écran, gardées une minute pour l'utilisateur connecté ;
     * lues aussi par « À traiter » (une seule fois par minute pour les deux).
     *
     * @return array{0: string|null, 1: string|array<string>|null, 2: string|null}
     */
    public static function pastilleDuMenu(): array
    {
        return Cache::remember(
            'menu:pastille:'.static::class.':'.(auth()->id() ?? 'invite'),
            self::DUREE_PASTILLE_MENU,
            static fn (): array => [static::getNavigationBadge(), static::getNavigationBadgeColor(), static::getNavigationBadgeTooltip()],
        );
    }

    /**
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        [$badge, $couleur, $infobulle] = static::pastilleDuMenu();

        return [
            NavigationItem::make(static::getNavigationLabel())
                ->group(static::getNavigationGroup())
                ->parentItem(static::getNavigationParentItem())
                ->icon(static::getNavigationIcon())
                ->activeIcon(static::getActiveNavigationIcon())
                ->isActiveWhen(static fn (): bool => request()->routeIs(is_subclass_of(static::class, Resource::class)
                    ? static::getRouteBaseName().'.*'
                    : static::getNavigationItemActiveRoutePattern()))
                ->badge($badge, color: $couleur)
                ->badgeTooltip($infobulle)
                ->sort(static::getNavigationSort())
                ->url(static::getNavigationUrl()),
        ];
    }
}
