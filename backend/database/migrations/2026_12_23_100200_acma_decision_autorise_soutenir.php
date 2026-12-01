<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Profil académique (02/12/2026) : les PV du M2 portent « AS » (autorisé à soutenir, partie écrite acquise) en plus de
 * « AD » et « AJ ». La décision transcrite d'un PV accepte donc « autorise_soutenir ». SQL brut : la contrainte du lot
 * 15d (ADR-0014, décision 8).
 */
return new class extends Migration
{
    private const MOYENNE = " OR (champ = 'moyenne' AND inscription_id IS NOT NULL AND resultat_id IS NULL AND CASE WHEN valeur ~ '^[0-9]{1,2}(\\.[0-9]{1,2})?$' THEN valeur::numeric BETWEEN 0 AND 20 ELSE valeur = 'sans_moyenne' END)"
        ." OR (champ = 'note_retenue' AND inscription_id IS NOT NULL AND resultat_id IS NOT NULL AND valeur = 'retenue')";

    private const NAISSANCE = "(champ = 'date_naissance' AND inscription_id IS NULL AND resultat_id IS NULL AND valeur ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')";

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE acma_complements DROP CONSTRAINT acma_complements_cible_check');
        DB::statement('ALTER TABLE acma_complements ADD CONSTRAINT acma_complements_cible_check CHECK ('.self::NAISSANCE
            ." OR (champ = 'decision' AND inscription_id IS NOT NULL AND resultat_id IS NULL AND valeur IN ('admis', 'non_admis', 'autorise_soutenir'))"
            .self::MOYENNE.')');
    }

    public function down(): void
    {
        if (DB::table('acma_complements')->where('champ', 'decision')->where('valeur', 'autorise_soutenir')->exists()) {
            throw new RuntimeException('Des décisions « autorisé à soutenir » ont été transcrites : la migration ne se défait pas.');
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE acma_complements DROP CONSTRAINT acma_complements_cible_check');
        DB::statement('ALTER TABLE acma_complements ADD CONSTRAINT acma_complements_cible_check CHECK ('.self::NAISSANCE
            ." OR (champ = 'decision' AND inscription_id IS NOT NULL AND resultat_id IS NULL AND valeur IN ('admis', 'non_admis'))"
            .self::MOYENNE.')');
    }
};
