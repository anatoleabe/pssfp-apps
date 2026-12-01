<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Lot 15e (spec module-4-lot15e-releves-acma, §5.4) : relevés de notes délivrés d'après l'archive ACMA. Le document
 * porte l'inscription d'archive (pas d'inscription de la plateforme) ; l'auditeur est renseigné si le dossier est lié.
 * Un seul relevé en vigueur par inscription d'archive. SQL brut limité aux contraintes et à l'index partiel (ADR-0011).
 */
return new class extends Migration
{
    private const TYPES_AVANT = "'releve_notes', 'attestation_reussite', 'certificat_scolarite', 'autorisation_depot', 'pv_deliberation', 'attestation_recherche', 'lettre_stage'";

    private const OBJET_AVANT = "(type = 'pv_deliberation' AND deliberation_id IS NOT NULL AND auditeur_id IS NULL AND inscription_annuelle_id IS NULL)
            OR (type <> 'pv_deliberation' AND auditeur_id IS NOT NULL AND inscription_annuelle_id IS NOT NULL)";

    public function up(): void
    {
        // Verrou exclusif bref : ne pas attendre derrière une longue transaction (délivrance d'un document).
        DB::statement("SET LOCAL lock_timeout = '5s'");
        Schema::table('documents_delivres', function (Blueprint $table): void {
            $table->foreignId('acma_inscription_id')->nullable()->after('deliberation_id')->constrained('acma_inscriptions')->restrictOnDelete();
            $table->index('acma_inscription_id');
        });
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_type_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_type_check CHECK (type IN ('.self::TYPES_AVANT.", 'releve_historique'))");
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_objet_check');
        DB::statement("ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_objet_check CHECK (
            (type = 'pv_deliberation' AND deliberation_id IS NOT NULL AND auditeur_id IS NULL AND inscription_annuelle_id IS NULL AND acma_inscription_id IS NULL)
            OR (type = 'releve_historique' AND acma_inscription_id IS NOT NULL AND inscription_annuelle_id IS NULL AND deliberation_id IS NULL)
            OR (type NOT IN ('pv_deliberation', 'releve_historique') AND auditeur_id IS NOT NULL AND inscription_annuelle_id IS NOT NULL AND acma_inscription_id IS NULL)
        )");
        DB::statement("CREATE UNIQUE INDEX documents_delivres_historique_unique ON documents_delivres (acma_inscription_id) WHERE type = 'releve_historique' AND revoque_at IS NULL");
    }

    public function down(): void
    {
        if (DB::table('documents_delivres')->where('type', 'releve_historique')->exists()) {
            throw new RuntimeException('Des relevés historiques ont été délivrés : ils restent vérifiables, la migration ne se défait pas.');
        }
        DB::statement('DROP INDEX IF EXISTS documents_delivres_historique_unique');
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_objet_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_objet_check CHECK ('.self::OBJET_AVANT.')');
        DB::statement('ALTER TABLE documents_delivres DROP CONSTRAINT documents_delivres_type_check');
        DB::statement('ALTER TABLE documents_delivres ADD CONSTRAINT documents_delivres_type_check CHECK (type IN ('.self::TYPES_AVANT.'))');
        Schema::table('documents_delivres', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('acma_inscription_id');
        });
    }
};
