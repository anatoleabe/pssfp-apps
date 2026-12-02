<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Requête d'un auditeur (D26 à D28) : de note (une par ECUE) ou de document.
 * Le statut ne change que par App\Services\Lmd\Requetes, avec un événement à chaque étape.
 */
class Requete extends Model
{
    use HasUuids;

    public const NOTE = 'note';

    public const DOCUMENT = 'document';

    public const MOTIFS = [
        'non_publication' => 'Non-publication de la note',
        'erreur_report' => 'Erreur de report',
        'absence_note' => 'Absence de note',
        'autre' => 'Autre',
    ];

    public const NOTES_VISEES = ['cc' => 'Contrôle continu', 'assiduite' => 'Assiduité', 'examen' => 'Examen'];

    public const DOCUMENTS = [
        'lettre_stage' => 'Lettre de stage',
        'attestation_stage' => 'Attestation de stage',
        'pv_soutenance' => 'PV de soutenance',
        'autre' => 'Autre document',
    ];

    public const RELEVE = 'releve_notes';

    public const RELEVE_ARCHIVE = 'releve_archive';

    /** Relevés et profils : délivrés sur autorisation, jamais cotés (spec du profil académique, étape 5). */
    public const OFFICIELS = [
        self::RELEVE => 'Relevé de notes',
        self::RELEVE_ARCHIVE => 'Relevé de notes (années antérieures)',
        DocumentDelivre::PROFIL_SYNTHETIQUE => 'Profil académique (synthèse)',
        DocumentDelivre::PROFIL_DETAILLE => 'Profil académique (détaillé)',
    ];

    public const MENTIONS = ['fondee' => 'Fondée', 'partiellement_fondee' => 'Partiellement fondée', 'non_fondee' => 'Non fondée'];

    /** Libellés publics des étapes, tels que l'auditeur les voit (D27). */
    public const STATUTS = [
        'deposee' => 'Déposée',
        'cotee' => 'Confiée à un agent',
        'en_instruction' => 'En vérification',
        'instruite' => 'Vérification terminée',
        'au_jury' => 'Inscrite au jury des requêtes',
        'statuee' => 'Examinée par le jury',
        'validee' => 'Décision validée',
        'appliquee' => 'Appliquée',
        'cloturee' => 'Clôturée',
        'irrecevable' => 'Irrecevable',
        'annulee' => 'Annulée',
        'en_traitement' => 'En traitement',
        'document_disponible' => 'Document disponible',
        'rejetee' => 'Rejetée',
    ];

    public const OUVERTS = ['deposee', 'cotee', 'en_instruction', 'instruite', 'au_jury', 'statuee', 'validee', 'en_traitement'];

    protected $guarded = ['id'];

    protected $attributes = ['statut' => 'deposee'];

    protected $casts = ['note_retenue' => 'decimal:2'];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function auditeur(): BelongsTo
    {
        return $this->belongsTo(Auditeur::class);
    }

    public function inscriptionAnnuelle(): BelongsTo
    {
        return $this->belongsTo(InscriptionAnnuelle::class);
    }

    public function ecue(): BelongsTo
    {
        return $this->belongsTo(MaquetteEcue::class, 'maquette_ecue_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function deliberation(): BelongsTo
    {
        return $this->belongsTo(Deliberation::class);
    }

    public function acmaInscription(): BelongsTo
    {
        return $this->belongsTo(AcmaInscription::class);
    }

    public function documentDelivre(): BelongsTo
    {
        return $this->belongsTo(DocumentDelivre::class);
    }

    public function seance(): BelongsTo
    {
        return $this->belongsTo(SeanceRequetes::class, 'seance_requetes_id');
    }

    public function pieces(): HasMany
    {
        return $this->hasMany(RequetePiece::class)->orderBy('id');
    }

    public function evenements(): HasMany
    {
        return $this->hasMany(RequeteEvenement::class)->orderBy('id');
    }

    public function estOuverte(): bool
    {
        return in_array($this->statut, self::OUVERTS, true);
    }

    /** Demande de relevé ou de profil : elle attend une autorisation, pas un agent. */
    public function estOfficielle(): bool
    {
        return $this->type === self::DOCUMENT && array_key_exists((string) $this->type_document, self::OFFICIELS);
    }

    /** Tant que personne ne l'a prise en charge ; une demande officielle, tant qu'elle n'est ni autorisée ni refusée. */
    public function estAnnulable(): bool
    {
        return in_array($this->statut, ['deposee', 'cotee'], true) || ($this->estOfficielle() && $this->statut === 'en_traitement');
    }

    public function objet(): string
    {
        return $this->type === self::NOTE
            ? sprintf('%s — %s (%s)', $this->ecue?->code, self::NOTES_VISEES[$this->note_visee] ?? $this->note_visee, $this->session === 'rattrapage' ? 'rattrapage' : 'session normale')
            : ($this->estOfficielle() ? $this->objetOfficiel() : (self::DOCUMENTS[$this->type_document] ?? 'Document'));
    }

    private function objetOfficiel(): string
    {
        $precision = match ($this->type_document) {
            self::RELEVE => $this->deliberation?->libelle(),
            self::RELEVE_ARCHIVE => trim($this->acmaInscription?->annee.' '.$this->acmaInscription?->niveau.' '.($this->acmaInscription?->niveau === 'M2' ? $this->acmaInscription->parcours : '')),
            default => null,
        };

        return self::OFFICIELS[$this->type_document].(blank($precision) ? '' : ' · '.$precision);
    }
}
