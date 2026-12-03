<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchiveAcmaResource;

use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\DocumentDelivre;
use App\Services\Acma\DocumentsHistoriques;
use App\Services\Lmd\DocumentsOfficiels;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « Relevé de notes » d'après l'archive (lot 15e, §5.4), sur la fiche d'archive. Le relevé déjà délivré est rendu tel
 * quel ; sinon il est délivré, si ses préalables sont remplis (motif notifié sinon).
 */
final class ReleveHistoriqueActions
{
    public static function releve(): Action
    {
        return Action::make('releveHistorique')
            ->label('Relevé de notes')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can(DocumentsHistoriques::PERMISSION))
            ->modalHeading('Relevé de notes d\'après l\'archive')
            ->modalDescription('Au format du relevé officiel, numéroté et vérifiable. Un relevé déjà délivré est rendu tel quel.')
            ->form(fn (AcmaDossier $record): array => [
                Forms\Components\Select::make('inscription')->label('Année et niveau')->required()->native(false)
                    ->options(self::options($record)),
            ])
            ->modalSubmitActionLabel('Télécharger')
            ->action(function (array $data, AcmaDossier $record, Action $action): ?StreamedResponse {
                $inscription = $record->inscriptions()->where('uuid', (string) $data['inscription'])->first();
                if ($inscription === null) {
                    $action->halt();

                    return null;
                }

                return self::telecharger($inscription, $action);
            });
    }

    /** Aperçu filigrané, avant la délivrance : mêmes contrôles sauf le gel de l'archive. */
    public static function apercu(): Action
    {
        return Action::make('apercuReleve')
            ->label('Aperçu du relevé')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can(DocumentsHistoriques::PERMISSION))
            ->modalHeading('Aperçu du relevé de notes')
            ->modalDescription('Pour relecture : filigrané, sans numéro ni valeur. Rien n\'est délivré.')
            ->form(fn (AcmaDossier $record): array => [
                Forms\Components\Select::make('inscription')->label('Année et niveau')->required()->native(false)
                    ->options(self::options($record)),
            ])
            ->modalSubmitActionLabel('Voir l\'aperçu')
            ->action(function (array $data, AcmaDossier $record, Action $action): ?StreamedResponse {
                $inscription = $record->inscriptions()->where('uuid', (string) $data['inscription'])->first();
                if ($inscription === null) {
                    $action->halt();

                    return null;
                }

                return self::telechargerApercu($inscription, $action);
            });
    }

    /** Aperçu du relevé, ou notification du motif d'indisponibilité. */
    public static function telechargerApercu(AcmaInscription $inscription, ?Action $action = null): ?StreamedResponse
    {
        try {
            $pdf = app(DocumentsHistoriques::class)->apercu($inscription, auth()->user());
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->danger()->title('Aperçu indisponible')->body($e->getMessage())->send();
            $action?->halt();

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'apercu-releve-'.$inscription->annee.'-'.$inscription->niveau.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Téléchargement du relevé, ou notification du motif d'indisponibilité. */
    public static function telecharger(AcmaInscription $inscription, ?Action $action = null): ?StreamedResponse
    {
        try {
            $document = app(DocumentsHistoriques::class)->obtenir($inscription, auth()->user());
            $pdf = app(DocumentsOfficiels::class)->contenu($document);
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->danger()->title('Relevé indisponible')->body($e->getMessage())->send();
            $action?->halt();

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'releve-'.$document->numero.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** @return array<string, string> inscriptions vivantes, avec le relevé en vigueur s'il existe */
    private static function options(AcmaDossier $dossier): array
    {
        $releves = DocumentDelivre::query()->where('type', DocumentDelivre::RELEVE_HISTORIQUE)->whereNull('revoque_at')
            ->whereIn('acma_inscription_id', $dossier->inscriptions()->select('id'))->pluck('numero', 'acma_inscription_id');

        return $dossier->inscriptions()->whereNull('retire_de_la_source_at')->orderBy('annee')->orderBy('niveau_acma')->get()
            ->mapWithKeys(fn (AcmaInscription $i): array => [$i->uuid => $i->annee.' · '.$i->niveau.' ('.$i->niveau_acma.')'
                .(isset($releves[$i->id]) ? ' — délivré : '.$releves[$i->id] : '')])
            ->all();
    }
}
