<?php

declare(strict_types=1);

namespace Tests\Support\Acma;

use App\Models\AcmaInscription;
use App\Models\AcmaResultatUe;
use App\Services\Acma\Reprise\RepriseAcma;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M2 de 90EFP001 fait sur deux années : AU301 (22 crédits) acquise en 2025-2026, AU302 acquise l'année précédente.
 * L'écriture de l'archive est réservée à la reprise : le mode est rendu à la fin.
 */
final class M2SurDeuxAnnees
{
    public static function construire(int $credits = 38, string $parcours = 'ACFP', ?string $decision = 'non_admis'): AcmaInscription
    {
        $m2 = AcmaInscription::query()->where('cle_source', '90EFP001|2025-2026|AUCO5')->firstOrFail();
        RepriseAcma::mode(true);
        $id = DB::table('acma_inscriptions')->insertGetId([
            ...collect($m2->getRawOriginal())->except('id')->all(),
            'uuid' => (string) Str::uuid(), 'cle_source' => '90EFP001|2024-2025|AUCO5', 'annee' => '2024-2025', 'parcours' => $parcours,
            'decision' => $decision ?? 'non_enregistree', 'admis_acma' => false, 'moyenne_acma' => null, 'credits_acquis' => $credits,
        ]);
        $source = AcmaResultatUe::query()->where('inscription_id', $m2->id)->whereHas('unite', fn ($u) => $u->where('code_ue', 'AU302'))->firstOrFail();
        DB::table('acma_resultats_ue')->insert([
            ...collect($source->getRawOriginal())->except('id')->all(),
            'cle_source' => 'n:deux-annees', 'id_note_acma' => null, 'inscription_id' => $id, 'credits' => $credits, 'moyenne' => 16, 'acquise' => true, 'session' => 'normale',
        ]);
        RepriseAcma::mode(false);

        return $m2->refresh();
    }
}
