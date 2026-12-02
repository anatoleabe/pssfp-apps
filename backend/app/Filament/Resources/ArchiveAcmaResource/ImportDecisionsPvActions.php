<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchiveAcmaResource;

use App\Models\AcmaInscription;
use App\Services\Acma\ArchivesAcma;
use App\Services\Acma\ImportDecisionsPv;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « Décisions des PV » sur l'écran des archives ACMA (lot 15e, §5.3) : lire le fichier tiré du PV signé, montrer
 * l'aperçu, puis enregistrer. Le fichier n'est pas conservé : ses lignes attendent 30 min en cache, sous un jeton lié
 * à l'utilisateur, le temps de l'aperçu.
 */
final class ImportDecisionsPvActions
{
    public const CONFIRMER = 'confirmerImportPv';

    private const DUREE_APERCU_MINUTES = 30;

    /** Au-delà, l'aperçu montre « … et N autres » : la liste complète reste dans le fichier de l'utilisateur. */
    public const LIGNES_AFFICHEES = 50;

    public static function groupe(): ActionGroup
    {
        return ActionGroup::make([self::importer(), self::modele()])
            ->label('Décisions des PV')->icon('heroicon-m-chevron-down')->button()->color('gray');
    }

    public static function importer(): Action
    {
        return Action::make('importerDecisionsPv')
            ->label('Importer un PV')
            ->icon('heroicon-o-arrow-up-tray')
            ->visible(fn (): bool => self::autorise())
            ->modalHeading('Importer les décisions d\'un PV signé')
            ->modalDescription('Un fichier tiré du PV : une ligne par auditeur, avec les colonnes matricule, décision (admis, autorisé à soutenir ou ajourné), moyenne et option. '
                .'L\'option (ACFP, EPGP, FFCP, MPP, GTFP) est nécessaire quand ACMA porte plusieurs inscriptions la même année. '
                .'Seules les années sans décision dans ACMA reçoivent celle du PV. Un aperçu s\'affiche avant tout enregistrement.')
            ->form([
                Forms\Components\Select::make('annee')->label('Année')->required()->native(false)
                    ->options(fn (): array => AcmaInscription::query()->distinct()->orderByDesc('annee')->pluck('annee', 'annee')->all()),
                Forms\Components\Select::make('niveau')->label('Niveau')->required()->native(false)->options(['M1' => 'M1', 'M2' => 'M2']),
                Forms\Components\TextInput::make('reference')->label('Référence du PV signé')->required()->maxLength(100)->placeholder('PV n° …'),
                Forms\Components\Textarea::make('motif')->label('Motif')->required()->minLength(ArchivesAcma::MOTIF_MINIMUM)->maxLength(500)->rows(2),
                Forms\Components\FileUpload::make('fichier')->label('Fichier du PV (Excel ou CSV)')->required()->storeFiles(false)
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'text/plain', 'application/csv'])
                    ->maxSize(10240)
                    ->helperText('Le modèle est dans le menu « Décisions des PV ». Le fichier n\'est pas conservé.'),
            ])
            ->modalSubmitActionLabel('Lire le fichier')
            ->action(function (array $data, Action $action): void {
                abort_unless(self::autorise(), 403);
                /** @var TemporaryUploadedFile $fichier */
                $fichier = $data['fichier'];
                try {
                    $lignes = app(ImportDecisionsPv::class)->lire((string) $fichier->getRealPath(), $fichier->getClientOriginalName());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Fichier refusé')->body($e->getMessage())->send();

                    return;
                } finally {
                    $fichier->delete();
                }
                $jeton = (string) Str::uuid();
                Cache::put(self::cle($jeton), [
                    'utilisateur' => auth()->id(), 'annee' => (string) $data['annee'], 'niveau' => (string) $data['niveau'],
                    'reference' => (string) $data['reference'], 'motif' => (string) $data['motif'], 'lignes' => $lignes,
                ], now()->addMinutes(self::DUREE_APERCU_MINUTES));
                $action->getLivewire()->replaceMountedAction(self::CONFIRMER, ['jeton' => $jeton]);
            });
    }

    /** Aperçu puis enregistrement : action de la page, ouverte seulement par importer(). */
    public static function confirmer(): Action
    {
        // Un seul calcul par requête : le contenu, le libellé et l'état du bouton lisent le même aperçu.
        $apercus = [];
        $apercu = function (array $arguments) use (&$apercus): ?array {
            $jeton = (string) ($arguments['jeton'] ?? '');
            if (! array_key_exists($jeton, $apercus)) {
                $import = self::import($arguments);
                $apercus[$jeton] = $import === null ? null : app(ImportDecisionsPv::class)->apercu($import['annee'], $import['niveau'], $import['lignes']);
            }

            return $apercus[$jeton];
        };

        return Action::make(self::CONFIRMER)
            ->visible(fn (): bool => self::autorise())
            ->modalHeading(fn (array $arguments): string => ($import = self::import($arguments)) === null ? 'Aperçu expiré'
                : 'Aperçu : '.$import['reference'].' · '.$import['annee'].' · '.$import['niveau'])
            ->modalContent(fn (array $arguments): View => view('filament.archives.apercu-import-pv', [
                'apercu' => $apercu($arguments), 'categories' => ImportDecisionsPv::CATEGORIES, 'limite' => self::LIGNES_AFFICHEES,
            ]))
            ->modalSubmitActionLabel(fn (array $arguments): string => 'Enregistrer '.self::libelleDecisions((int) ($apercu($arguments)['comptes']['a_transcrire'] ?? 0)))
            ->modalSubmitAction(fn (StaticAction $action, array $arguments): StaticAction => $action->disabled((int) ($apercu($arguments)['comptes']['a_transcrire'] ?? 0) === 0))
            ->modalWidth('3xl')
            ->action(function (array $arguments): void {
                abort_unless(self::autorise(), 403);
                $import = self::import($arguments);
                // Le jeton ne sert qu'une fois : un double clic ne relance pas l'écriture.
                Cache::forget(self::cle((string) ($arguments['jeton'] ?? '')));
                if ($import === null) {
                    Notification::make()->warning()->title('Aperçu expiré')->body('Relancez l\'import du fichier.')->send();

                    return;
                }
                try {
                    $comptes = app(ImportDecisionsPv::class)->enregistrer($import['annee'], $import['niveau'], $import['lignes'], $import['reference'], $import['motif'], auth()->user());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Rien n\'a été enregistré')->body($e->getMessage().' Relancez l\'import du fichier.')->send();

                    return;
                }
                Notification::make()->success()->title(ucfirst(self::libelleDecisions($comptes['a_transcrire'])).' enregistrée'.($comptes['a_transcrire'] > 1 ? 's' : ''))
                    ->body(trim(($comptes['differente'] > 0 ? $comptes['differente'].' différente(s) d\'ACMA restent à arbitrer depuis la fiche de chaque dossier. ' : '')
                        .($comptes['ambigu'] > 0 ? $comptes['ambigu'].' ligne(s) sans option ou à l\'option différente d\'ACMA : complétez la colonne option et relancez l\'import.' : '')) ?: null)
                    ->send();
            });
    }

    /** Modèle de fichier : les seuls en-têtes, aucune donnée. */
    public static function modele(): Action
    {
        return Action::make('modeleDecisionsPv')
            ->label('Modèle de fichier')
            ->icon('heroicon-o-document-arrow-down')
            ->visible(fn (): bool => self::autorise())
            ->action(function (): StreamedResponse {
                abort_unless(self::autorise(), 403);
                $classeur = new Spreadsheet;
                $classeur->getActiveSheet()->setTitle('PV')->fromArray([['matricule', 'decision', 'moyenne', 'option']]);

                return response()->streamDownload(function () use ($classeur): void {
                    (new Xlsx($classeur))->save('php://output');
                }, 'modele-decisions-pv.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
            });
    }

    private static function autorise(): bool
    {
        return (bool) auth()->user()?->can(ArchivesAcma::COMPLETER);
    }

    /**
     * Import en attente de l'utilisateur courant, ou null (jeton absent, expiré ou d'un autre compte).
     *
     * @param  array<string, mixed>  $arguments
     * @return array{utilisateur: int, annee: string, niveau: string, reference: string, motif: string, lignes: list<array{ligne: int, matricule: string, decision: string, moyenne: string, option?: string}>}|null
     */
    private static function import(array $arguments): ?array
    {
        $jeton = $arguments['jeton'] ?? null;
        $import = is_string($jeton) && Str::isUuid($jeton) ? Cache::get(self::cle($jeton)) : null;

        return is_array($import) && ($import['utilisateur'] ?? null) === auth()->id() ? $import : null;
    }

    private static function cle(string $jeton): string
    {
        return 'acma:import-pv:'.$jeton;
    }

    private static function libelleDecisions(int $n): string
    {
        return $n === 1 ? '1 décision' : $n.' décisions';
    }
}
