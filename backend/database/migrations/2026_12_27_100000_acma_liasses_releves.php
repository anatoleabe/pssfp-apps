<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lot 15e, PR 4 : liasses d'impression des relevés d'une année (spec §5.5). Non scellées, purgées après 7 jours. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acma_liasses_releves', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('auteur_id')->constrained('users')->restrictOnDelete();
            $table->string('annee', 9);
            $table->string('niveau', 2);
            $table->string('statut', 12)->default('en_attente');
            // Inscriptions retenues au lancement, dans l'ordre alphabétique du nom : ordre de la liasse.
            $table->jsonb('inscriptions');
            // Par inscription : {"r": "delivre|reutilise|refuse", "m": motif}. Un résultat noté n'est jamais réécrit.
            $table->jsonb('resultats')->default(DB::raw("'{}'::jsonb"));
            $table->unsignedInteger('nb_delivres')->default(0);
            $table->unsignedInteger('nb_reutilises')->default(0);
            $table->unsignedInteger('nb_refuses')->default(0);
            $table->string('chemin')->nullable();
            $table->timestampTz('termine_at')->nullable();
            $table->timestampTz('expire_at');
            $table->timestampsTz();

            $table->index(['auteur_id', 'created_at']);
            $table->index('expire_at');
        });

        // SQL brut, ADR-0011 : statuts fermés, et une seule liasse en cours par auteur, année et niveau.
        DB::statement("ALTER TABLE acma_liasses_releves ADD CONSTRAINT acma_liasses_releves_statut_check
            CHECK (statut IN ('en_attente', 'en_cours', 'prete', 'echec') AND niveau IN ('M1', 'M2'))");
        DB::statement("CREATE UNIQUE INDEX acma_liasses_releves_en_cours_unique ON acma_liasses_releves (auteur_id, annee, niveau)
            WHERE statut IN ('en_attente', 'en_cours')");
    }

    public function down(): void
    {
        Schema::dropIfExists('acma_liasses_releves');
    }
};
