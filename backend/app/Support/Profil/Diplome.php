<?php

declare(strict_types=1);

namespace App\Support\Profil;

/** Diplôme suivi : le M1, ou le M2 d'une option (R2). Crédits capitalisés sur les seules tranches définitives (R3). */
final readonly class Diplome
{
    /**
     * @param  list<Tranche>  $tranches  par année croissante
     * @param  list<LigneUe>  $uesRestantes  UE non encore acquises, d'après la dernière tranche qui a des notes
     * @param  int|null  $creditsDesUes  crédits comptés sur les UE quand la décision du jury les complète (admis sans toutes les UE)
     */
    public function __construct(
        public string $cle,
        public string $niveau,
        public ?string $option,
        public ?string $optionLibelle,
        public int $creditsCapitalises,
        public int $creditsRequis,
        public array $tranches,
        public array $uesRestantes,
        public ?int $creditsDesUes = null,
    ) {}

    /** Crédits complétés par la décision du jury (lot 15e, R7) : à signaler à l'écran comme dans les documents. */
    public function completeParLeJury(): bool
    {
        return $this->creditsDesUes !== null;
    }

    public function creditsRestants(): int
    {
        return max(0, $this->creditsRequis - $this->creditsCapitalises);
    }

    /** Dernière tranche définitive : la décision du jury en vigueur pour ce diplôme. */
    public function derniereDecision(): ?Tranche
    {
        $definitives = array_values(array_filter($this->tranches, fn (Tranche $t): bool => $t->definitive()));

        return $definitives === [] ? null : $definitives[count($definitives) - 1];
    }
}
