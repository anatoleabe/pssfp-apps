<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AppSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Accès en lecture/écriture aux réglages éditables depuis l'admin.
 *
 * Les valeurs sont mises en cache car elles sont lues à chaque soumission de
 * candidature. Toute écriture invalide l'entrée correspondante.
 */
final class AppSettings
{
    /** Adresses mises en copie cachée de la notification « candidature soumise ». */
    public const KEY_CANDIDATURE_NOTIFICATION_BCC = 'candidature.notification_bcc';

    /**
     * La valeur est rangée dans une enveloppe : Cache::rememberForever ne garde
     * pas une valeur nulle, et un réglage jamais enregistré était relu en base
     * à chaque appel (6 à 8 fois par page de l'administration). Le préfixe a
     * changé avec le format pour ne pas relire les anciennes entrées nues.
     */
    private const CACHE_PREFIX = 'app_settings:v2:';

    /** Ancien préfixe, effacé lui aussi le temps d'une version (worker de file encore sur l'ancien code, retour arrière). */
    private const ANCIEN_PREFIXE = 'app_settings:';

    /**
     * Filet de sécurité : une lecture concurrente d'une écriture pourrait remettre l'ancienne valeur en cache.
     */
    private const DUREE_CACHE = 86400;

    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            $value = Cache::remember(
                self::CACHE_PREFIX.$key,
                self::DUREE_CACHE,
                static fn (): array => ['valeur' => AppSetting::query()->where('key', $key)->value('value')],
            )['valeur'] ?? null;
        } catch (QueryException) {
            // Table absente (migration pas encore jouée) : on ne casse jamais un
            // envoi d'email pour un réglage optionnel.
            return $default;
        }

        return $value ?? $default;
    }

    public static function set(string $key, mixed $value, ?int $userId = null): void
    {
        AppSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $userId],
        );

        self::forget($key);
        // Dans une transaction, une lecture avant la validation remettrait l'ancienne valeur en cache.
        DB::afterCommit(static fn () => self::forget($key));
    }

    public static function forget(string $key): void
    {
        Cache::forget(self::CACHE_PREFIX.$key);
        Cache::forget(self::ANCIEN_PREFIXE.$key);
    }

    /**
     * Liste nettoyée des adresses en copie cachée des notifications de
     * candidature. Les entrées invalides sont ignorées silencieusement plutôt
     * que de faire échouer la notification du candidat.
     *
     * @return list<string>
     */
    public static function candidatureNotificationBcc(): array
    {
        $raw = self::get(self::KEY_CANDIDATURE_NOTIFICATION_BCC, []);

        if (! is_array($raw)) {
            return [];
        }

        $emails = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $email = mb_strtolower(trim($entry));

            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }
}
