<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Profil académique, étape 4 (spec module-4-profil-academique) : profils synthétique (PS-) et détaillé (PD-) délivrés.
 * Un profil porte l'auditeur, ou le dossier d'archive d'un ancien sans compte (l'un ou l'autre) ; jamais une inscription.
 * L'empreinte des données rend la même édition tant que rien n'a changé ; sinon la nouvelle édition révoque la précédente,
 * qui reste vérifiable (« révoqué »). SQL brut limité aux contraintes (ADR-0011).
 */
return new class extends Migration
{
    private const TYPES_AVANT = "'releve_notes', 'attestation_reussite', 'certificat_scolarite', 'autorisation_depot', 'pv_deliberation', 'attestation_recherche', 'lettre_stage', 'releve_historique'";

    private const OBJET_AVANT = "(type = 'pv_deliberation' AND deliberation_id IS NOT NULL AND auditeur_id IS NULL AND inscription_annuelle_id IS NULL AND acma_inscription_id IS NULL)
            OR (type = 'releve_historique' AND acma_inscription_id IS NOT NULL AND inscription_annuelle_id IS NULL AND deliberation_id IS NULL)
            OR (type NOT IN ('pv_deliberation', 'releve_historique') AND auditeur_id IS NOT NULL AND inscription_annuelle_id IS NOT NULL AND acma_inscription_id IS NULL)";

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        Schema::table('documents_delivres', function (Blueprint $table): void {
            $table->foreignId('acma_dossier_id')->nullable()->after('acma_inscription_id')->constrained('acma_dossiers')->restrictOnDelete();
            $table->index('acma_dossier_id');
            $table->char('empreinte_donnees', 64)->nullable()->after('sha256');
        });
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_type_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_type_check CHECK (type IN ('.self::TYPES_AVANT.", 'profil_synthetique', 'profil_detaille'))");
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_objet_check');
        DB::statement("ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_objet_check CHECK (
            (type = 'pv_deliberation' AND deliberation_id IS NOT NULL AND auditeur_id IS NULL AND inscription_annuelle_id IS NULL AND acma_inscription_id IS NULL AND acma_dossier_id IS NULL)
            OR (type = 'releve_historique' AND acma_inscription_id IS NOT NULL AND inscription_annuelle_id IS NULL AND deliberation_id IS NULL AND acma_dossier_id IS NULL)
            OR (type IN ('profil_synthetique', 'profil_detaille') AND ((auditeur_id IS NULL) <> (acma_dossier_id IS NULL))
                AND inscription_annuelle_id IS NULL AND acma_inscription_id IS NULL AND deliberation_id IS NULL
                AND empreinte_donnees ~ '^[0-9a-f]{64}$')
            OR (type NOT IN ('pv_deliberation', 'releve_historique', 'profil_synthetique', 'profil_detaille') AND auditeur_id IS NOT NULL
                AND inscription_annuelle_id IS NOT NULL AND acma_inscription_id IS NULL AND acma_dossier_id IS NULL)
        )");
        // Une seule édition en vigueur par type et par titulaire : la nouvelle remplace (révoque) la précédente.
        DB::statement("CREATE UNIQUE INDEX documents_delivres_profil_auditeur_unique ON documents_delivres (type, auditeur_id)
            WHERE type IN ('profil_synthetique', 'profil_detaille') AND revoque_at IS NULL AND auditeur_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX documents_delivres_profil_dossier_unique ON documents_delivres (type, acma_dossier_id)
            WHERE type IN ('profil_synthetique', 'profil_detaille') AND revoque_at IS NULL AND acma_dossier_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        if (DB::table('documents_delivres')->whereIn('type', ['profil_synthetique', 'profil_detaille'])->exists()) {
            throw new RuntimeException('Des profils académiques ont été délivrés : ils restent vérifiables, la migration ne se défait pas.');
        }
        DB::statement('DROP INDEX IF EXISTS documents_delivres_profil_auditeur_unique');
        DB::statement('DROP INDEX IF EXISTS documents_delivres_profil_dossier_unique');
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_objet_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_objet_check CHECK ('.self::OBJET_AVANT.')');
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_type_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_type_check CHECK (type IN ('.self::TYPES_AVANT.'))');
        Schema::table('documents_delivres', function (Blueprint $table): void {
            $table->dropColumn('empreinte_donnees');
            $table->dropConstrainedForeignId('acma_dossier_id');
        });
    }
};
