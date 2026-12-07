<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\CandidatureObjectStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Liasse d'impression des relevés d'une année et d'un niveau (lot 15e, §5.5). Ce n'est pas un document délivré : les
 * relevés qu'elle rassemble sont scellés chacun ; elle-même ne l'est pas, et disparaît après 7 jours.
 *
 * @property int $id
 * @property string $uuid
 * @property int $auteur_id
 * @property string $annee
 * @property string $niveau
 * @property string $statut
 * @property list<int> $inscriptions
 * @property array<string, array{r: string, m?: string}> $resultats
 * @property int $nb_delivres
 * @property int $nb_reutilises
 * @property int $nb_refuses
 * @property string|null $chemin
 */
class AcmaLiasseReleves extends Model
{
    use Prunable;

    public const EN_ATTENTE = 'en_attente';

    public const EN_COURS = 'en_cours';

    public const PRETE = 'prete';

    public const ECHEC = 'echec';

    public const STATUTS = [
        self::EN_ATTENTE => 'En attente',
        self::EN_COURS => 'En cours',
        self::PRETE => 'Prête',
        self::ECHEC => 'Échec',
    ];

    public const DUREE_JOURS = 7;

    protected $table = 'acma_liasses_releves';

    protected $guarded = ['id'];

    protected $casts = [
        'inscriptions' => 'array',
        'resultats' => 'array',
        'termine_at' => 'immutable_datetime',
        'expire_at' => 'immutable_datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }

    public function expiree(): bool
    {
        return $this->expire_at->isPast();
    }

    /** Téléchargeable : prête, non expirée, et par son auteur seul. */
    public function telechargeablePar(?User $user): bool
    {
        return $user !== null && $user->id === $this->auteur_id && $this->statut === self::PRETE
            && $this->chemin !== null && ! $this->expiree();
    }

    public function prunable(): Builder
    {
        return static::query()->where('expire_at', '<', now());
    }

    protected function pruning(): void
    {
        if ($this->chemin !== null) {
            Storage::disk(CandidatureObjectStorage::DISK)->delete($this->chemin);
        }
    }
}
