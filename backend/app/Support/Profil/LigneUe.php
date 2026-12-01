<?php

declare(strict_types=1);

namespace App\Support\Profil;

/** UE d'une tranche du profil académique, quelle qu'en soit la source (plateforme ou archive ACMA). */
final readonly class LigneUe
{
    public const ACQUISE = 'acquise';

    /** Acquise par décision du jury. */
    public const JURY = 'jury';

    /** Acquise une année précédente : ne compte pas de nouveau (R3). */
    public const CAPITALISEE = 'capitalisee';

    public const NON_ACQUISE = 'non_acquise';

    /** Notes contradictoires dans l'archive, non arbitrées : hors crédits et hors moyennes. */
    public const CONFLIT = 'conflit';

    public function __construct(
        public string $code,
        public string $intitule,
        public ?string $intituleEn,
        public ?int $credits,
        public ?float $note,
        public ?string $grade,
        public string $semestre,
        public string $session,
        public string $mode,
        public ?string $anneeAcquisition = null,
    ) {}

    /** Acquise cette année-là (la capitalisée l'a été avant). */
    public function acquiseCetteAnnee(): bool
    {
        return in_array($this->mode, [self::ACQUISE, self::JURY], true);
    }

    public function acquise(): bool
    {
        return $this->acquiseCetteAnnee() || $this->mode === self::CAPITALISEE;
    }
}
