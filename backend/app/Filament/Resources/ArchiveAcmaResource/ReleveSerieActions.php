<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchiveAcmaResource;

use App\Models\AcmaLiasseReleves;
use App\Services\Acma\DocumentsHistoriques;
use App\Services\Acma\ReleveSerie;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * « Relevés d'une année » (lot 15e, §5.5), en tête de « Archives ACMA » : choix de l'année et du niveau, aperçu des
 * relevés possibles et refusés, lancement en file d'attente ; « Mes liasses » pour télécharger le PDF une fois prêt (TelechargerLiasseController).
 */
final class ReleveSerieActions
{
    public const CONFIRMER = 'confirmerRelevesAnnee';

    public const LIASSES_AFFICHEES = 20;

    private const DUREE_APERCU_SECONDES = 120;

    public static function groupe(): ActionGroup
    {
        return ActionGroup::make([self::choisir(), self::liasses()])
            ->label('Relevés d\'une année')->icon('heroicon-m-chevron-down')->button()->color('gray')
            ->visible(fn (): bool => self::autorise());
    }

    public static function choisir(): Action
    {
        return Action::make('relevesAnnee')
            ->label('Produire les relevés d\'une année')
            ->icon('heroicon-o-document-duplicate')
            ->visible(fn (): bool => self::autorise())
            ->modalHeading('Relevés d\'une année')
            ->modalDescription('Un seul PDF à imprimer : une page de garde, puis un relevé numéroté et scellé par inscription, dans l\'ordre alphabétique. '
                .'Un relevé déjà délivré est repris tel quel. Un aperçu s\'affiche avant le lancement.')
            ->form([
                Forms\Components\Select::make('annee')->label('Année')->required()->native(false)->options(fn (): array => ReleveSerie::annees()),
                Forms\Components\Select::make('niveau')->label('Niveau')->required()->native(false)
                    ->options(array_combine(ReleveSerie::NIVEAUX, ReleveSerie::NIVEAUX)),
            ])
            ->modalSubmitActionLabel('Voir l\'aperçu')
            ->action(function (array $data, Action $action): void {
                abort_unless(self::autorise(), 403);
                $action->getLivewire()->replaceMountedAction(self::CONFIRMER, ['annee' => (string) $data['annee'], 'niveau' => (string) $data['niveau']]);
            });
    }

    /** Aperçu puis lancement : action de la page, ouverte seulement par choisir(). */
    public static function confirmer(): Action
    {
        // Calcul coûteux (quelques secondes pour 300 inscriptions) : gardé deux minutes, de l'ouverture de la fenêtre au
        // clic sur « Produire », par compte, année et niveau ; le droit est revérifié à chaque lecture.
        $apercu = function (array $arguments): array {
            $annee = (string) ($arguments['annee'] ?? '');
            $niveau = (string) ($arguments['niveau'] ?? '');
            abort_unless(self::autorise(), 403);

            return Cache::remember(self::cleApercu($annee, $niveau), self::DUREE_APERCU_SECONDES,
                fn (): array => app(ReleveSerie::class)->apercu($annee, $niveau, auth()->user()));
        };

        return Action::make(self::CONFIRMER)
            ->visible(fn (): bool => self::autorise())
            ->modalHeading(fn (array $arguments): string => 'Relevés '.($arguments['niveau'] ?? '').' · '.($arguments['annee'] ?? ''))
            ->modalContent(fn (array $arguments): View => view('filament.archives.apercu-releves-serie', ['apercu' => $apercu($arguments)]))
            ->modalSubmitActionLabel(fn (array $arguments): string => 'Produire '.self::libelleReleves($apercu($arguments)['possibles']))
            ->modalSubmitAction(fn (StaticAction $action, array $arguments): StaticAction => $action->disabled($apercu($arguments)['possibles'] === 0))
            ->modalWidth('2xl')
            ->action(function (array $arguments): void {
                abort_unless(self::autorise(), 403);
                try {
                    app(ReleveSerie::class)->lancer((string) ($arguments['annee'] ?? ''), (string) ($arguments['niveau'] ?? ''), auth()->user());
                } catch (InvalidArgumentException|AuthorizationException $e) {
                    Notification::make()->danger()->title('Production non lancée')->body($e->getMessage())->send();

                    return;
                }
                Cache::forget(self::cleApercu((string) ($arguments['annee'] ?? ''), (string) ($arguments['niveau'] ?? '')));
                Notification::make()->success()->title('Production lancée')
                    ->body('La liasse se prépare en arrière-plan. Retrouvez-la dans « Relevés d\'une année » → « Mes liasses ».')->send();
            });
    }

    public static function liasses(): Action
    {
        return Action::make('mesLiasses')
            ->label('Mes liasses')
            ->icon('heroicon-o-inbox-stack')
            ->visible(fn (): bool => self::autorise())
            ->modalHeading('Mes liasses de relevés')
            ->modalDescription('Chaque liasse reste téléchargeable '.AcmaLiasseReleves::DUREE_JOURS.' jours, par vous seul. Rouvrez cette fenêtre pour voir l\'avancement.')
            ->modalContent(fn (): View => view('filament.archives.liasses-releves', [
                'liasses' => AcmaLiasseReleves::query()->where('auteur_id', auth()->id())->where('expire_at', '>', now())
                    ->latest()->limit(self::LIASSES_AFFICHEES)->get(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fermer')
            ->modalWidth('3xl');
    }

    private static function cleApercu(string $annee, string $niveau): string
    {
        return 'releves-serie-apercu:'.auth()->id().':'.$annee.':'.$niveau;
    }

    private static function autorise(): bool
    {
        return (bool) auth()->user()?->can(DocumentsHistoriques::PERMISSION);
    }

    private static function libelleReleves(int $n): string
    {
        return $n.' relevé'.($n > 1 ? 's' : '');
    }
}
