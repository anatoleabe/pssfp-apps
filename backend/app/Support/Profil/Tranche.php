<?php

declare(strict_types=1);

namespace App\Support\Profil;

/**
 * Une année, un niveau, une option (R2) : la tranche du profil. Moyenne et décision sont celles du jury (R4), jamais
 * une moyenne recalculée ; une tranche provisoire (délibération arrêtée non publiée) ne sort jamais dans un PDF (R6).
 */
final readonly class Tranche
{
    public const PLATEFORME = 'plateforme';

    public const ACMA = 'acma';

    public const DEFINITIVE = 'definitive';

    public const PROVISOIRE = 'provisoire';

    public const SANS_DECISION = 'sans_decision';

    public const ADMIS = 'admis';

    public const AUTORISE_SOUTENIR = 'autorise_soutenir';

    public const NON_ADMIS = 'non_admis';

    /**
     * @param  list<LigneUe>  $ues
     * @param  list<array{semestre: string, moyenne: ?float, decision: string}>  $semestres  délibérations semestrielles publiées
     * @param  list<string>  $signalements
     * @param  int|null  $rang  rang de la délibération (plateforme) : à l'écran seulement, jamais dans un PDF (P6)
     */
    public function __construct(
        public string $annee,
        public string $niveau,
        public ?string $option,
        public ?string $optionLibelle,
        public string $diplome,
        public string $source,
        public string $statut,
        public array $ues,
        public ?float $moyenne,
        public ?float $mgp,
        public ?string $mention,
        public ?string $decision,
        public ?string $decisionLibelle,
        public ?int $creditsAcquis,
        public string $provenance,
        public ?string $reference,
        public array $semestres = [],
        public array $signalements = [],
        public ?int $rang = null,
    ) {}

    public function definitive(): bool
    {
        return $this->statut === self::DEFINITIVE;
    }

    public function admise(): bool
    {
        return $this->definitive() && $this->decision === self::ADMIS;
    }
}
