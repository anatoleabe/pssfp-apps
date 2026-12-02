<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Profil académique, étape 5 : demande de relevé ou de profil, délivrée sur autorisation (P5). */
return new class extends Migration
{
    private const ANCIENS = "'lettre_stage', 'attestation_stage', 'pv_soutenance', 'autre'";

    public function up(): void
    {
        Schema::table('requetes', function (Blueprint $table): void {
            $table->foreignId('deliberation_id')->nullable()->constrained('deliberations')->restrictOnDelete();
            $table->foreignId('acma_inscription_id')->nullable()->constrained('acma_inscriptions')->restrictOnDelete();
            $table->foreignId('document_delivre_id')->nullable()->constrained('documents_delivres')->restrictOnDelete();

            $table->index('deliberation_id');
            $table->index('acma_inscription_id');
            $table->index('document_delivre_id');
        });

        // SQL brut, ADR-0011 : types fermés, et l'objet de la demande suit son type.
        DB::statement('ALTER TABLE requetes DROP CONSTRAINT requetes_document_check');
        DB::statement("ALTER TABLE requetes ADD CONSTRAINT requetes_document_check CHECK (type <> 'document' OR type_document IN ("
            .self::ANCIENS.", 'releve_notes', 'releve_archive', 'profil_synthetique', 'profil_detaille'))");
        DB::statement("ALTER TABLE requetes ADD CONSTRAINT requetes_officiel_check CHECK (
            (deliberation_id IS NOT NULL) = (type = 'document' AND coalesce(type_document, '') = 'releve_notes')
            AND (acma_inscription_id IS NOT NULL) = (type = 'document' AND coalesce(type_document, '') = 'releve_archive')
            AND (document_delivre_id IS NULL OR (type = 'document' AND statut = 'document_disponible'
                AND type_document IN ('releve_notes', 'releve_archive', 'profil_synthetique', 'profil_detaille')))
        )");
        // Une seule demande ouverte par objet, même si deux dépôts se croisent.
        DB::statement("CREATE UNIQUE INDEX requetes_officielle_ouverte_unique ON requetes
            (auditeur_id, type_document, coalesce(deliberation_id, 0), coalesce(acma_inscription_id, 0))
            WHERE statut = 'en_traitement' AND type_document IN ('releve_notes', 'releve_archive', 'profil_synthetique', 'profil_detaille')");
    }

    public function down(): void
    {
        if (DB::table('requetes')->whereIn('type_document', ['releve_notes', 'releve_archive', 'profil_synthetique', 'profil_detaille'])->exists()) {
            throw new RuntimeException('Des demandes de relevé ou de profil existent : retour arrière refusé.');
        }
        DB::statement('DROP INDEX IF EXISTS requetes_officielle_ouverte_unique');
        DB::statement('ALTER TABLE requetes DROP CONSTRAINT requetes_officiel_check');
        DB::statement('ALTER TABLE requetes DROP CONSTRAINT requetes_document_check');
        DB::statement("ALTER TABLE requetes ADD CONSTRAINT requetes_document_check CHECK (type <> 'document' OR type_document IN (".self::ANCIENS.'))');
        Schema::table('requetes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('deliberation_id');
            $table->dropConstrainedForeignId('acma_inscription_id');
            $table->dropConstrainedForeignId('document_delivre_id');
        });
    }
};
