<?php

use App\Models\AcmaLiasseReleves;
use App\Models\DocumentDownload;
use App\Models\ErreurTechnique;
use App\Models\SearchLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Bibliothèque (ADR-0003) : réindexation hebdomadaire complète, filet de
 * sécurité si une indexation en file a échoué. Sans effet hors Meilisearch.
 */
Schedule::command('scout:import', ['App\\Models\\Document'])
    ->weeklyOn(0, '03:30')
    ->when(fn (): bool => config('scout.driver') === 'meilisearch')
    ->withoutOverlapping();

// Contrôle de cohérence base/index, une heure après la réindexation hebdomadaire.
Schedule::command('library:check-index')
    ->weeklyOn(0, '04:30')
    ->when(fn (): bool => config('scout.driver') === 'meilisearch')
    ->withoutOverlapping();

// RGPD (spec V1 §5.1) : recherches purgées à 90 jours, téléchargements à 180 jours.
// Erreurs techniques (journal de l'administration) : purgées à 90 jours.
// Liasses de relevés d'archive (lot 15e, §5.5) : purgées, fichier compris, 7 jours après leur création.
Schedule::command('model:prune', ['--model' => [SearchLog::class, DocumentDownload::class, ErreurTechnique::class, AcmaLiasseReleves::class]])
    ->dailyAt('02:00')
    ->withoutOverlapping();

// Envois temporaires de Livewire (dont les exports WhatsApp, lot 13b-2) : un envoi non utilisé ne reste pas plus
// d'une heure sur le disque (le nettoyage de Livewire n'agit qu'après 24 h et seulement lors d'un nouvel envoi).
Schedule::call(function (): void {
    $disque = Storage::disk((string) (config('livewire.temporary_file_upload.disk') ?? 'local'));
    $limite = now()->subHour()->getTimestamp();
    foreach ($disque->files((string) (config('livewire.temporary_file_upload.directory') ?? 'livewire-tmp')) as $f) {
        if ($disque->lastModified($f) < $limite) {
            $disque->delete($f);
        }
    }
})->name('purge-envois-livewire')->everyFifteenMinutes()->withoutOverlapping();

// Contrôle interne (lot 14a, D30) : anomalies ouvertes, mises à jour, fermées chaque matin avant l'arrivée des agents.
Schedule::command('supervision:executer')->dailyAt('05:30')->withoutOverlapping();

// Accès anticipé (Scolarité, lot A1) : relance des déblocages échus, à 08:00 heure de Yaoundé.
Schedule::command('scolarite:relancer-deblocages')->dailyAt('08:00')->timezone('Africa/Douala')->withoutOverlapping();

// Versements non confirmés par la scolarité depuis 7 jours (décision du 15/11/2026) : relance de l'auditeur, à 08:00 heure de Yaoundé.
Schedule::command('scolarite:relancer-confirmations')->dailyAt('08:00')->timezone('Africa/Douala')->withoutOverlapping();

// Tranches échues (spec lot 23) : relance des auditeurs en retard, à 08:30 heure de Yaoundé, si le réglage est allumé dans Paramètres.
Schedule::command('scolarite:relancer-tranches')->dailyAt('08:30')->timezone('Africa/Douala')->withoutOverlapping();

// Messagerie interne (lot 14b-1, D31) : copies externes (courriel, SMS) des messages, trois tentatives au plus.
Schedule::command('messagerie:envoyer')->everyFiveMinutes()->withoutOverlapping();

// Chaîne d'empreintes du journal (lot 14d-1, D30) : les nouvelles entrées sont scellées chaque minute.
Schedule::command('audit:sceller-journal')->everyMinute()->withoutOverlapping();
