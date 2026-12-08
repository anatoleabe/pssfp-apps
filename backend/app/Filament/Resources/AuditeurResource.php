<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Concerns\RestrictedToModule;
use App\Filament\Navigation\GroupeNavigation;
use App\Filament\Resources\AuditeurResource\AccesAnticipe;
use App\Filament\Resources\AuditeurResource\Pages;
use App\Filament\Resources\AuditeurResource\ParcoursActions;
use App\Filament\Resources\AuditeurResource\RelationManagers\VersementsRelationManager;
use App\Filament\Resources\CandidatureResource\ComptesEcampusActions;
use App\Filament\Resources\CandidatureResource\DocumentsAuditeursActions;
use App\Filament\Resources\CandidatureResource\IdentifiantsMoodleActions;
use App\Livewire\HistoriqueAuditeur;
use App\Livewire\NotesAcmaAuditeur;
use App\Livewire\ProfilAcademiqueVue;
use App\Models\AcmaDossier;
use App\Models\AcmaInscription;
use App\Models\Auditeur;
use App\Models\BaremeScolarite;
use App\Models\CampagneCandidature;
use App\Models\DocumentDelivre;
use App\Models\ResultatAnnuel;
use App\Services\Acma\ArchivesAcma;
use App\Services\DocumentsAuditeurs\ParametresLettres;
use App\Services\Lmd\PermissionsLmd;
use App\Services\Scolarite\AccesEcampus;
use App\Services\Scolarite\AnneeEnCours;
use App\Services\Scolarite\CriteresListe;
use App\Services\Scolarite\LibelleSituation;
use App\Support\BelongsToModule;
use Filament\Actions\MountableAction;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Vie académique > Auditeurs (spec module 4, lot 1).
 *
 * Lecture seule : l'identité vient de la candidature et ne se modifie pas ici,
 * l'argent passe par les actions de la fiche. Ni mot de passe FOAD, ni lien
 * vers le dossier pour qui n'a pas déjà le droit de le voir.
 */
#[BelongsToModule('scolarite')]
class AuditeurResource extends Resource
{
    use RestrictedToModule;

    protected static ?string $model = Auditeur::class;

    protected static ?string $modelLabel = 'Auditeur';

    protected static ?string $pluralModelLabel = 'Auditeurs';

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?string $navigationGroup = GroupeNavigation::SCOLARITE;

    protected static ?int $navigationSort = 10;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'candidature.campagne',
            'inscriptionCourante' => fn ($q) => $q->with(['bareme', 'deblocageEnCours.accordePar', 'deblocageEnCours.engagement'])->withSum('imputationsActives', 'montant')->withSum('imputationsConfirmees', 'montant'),
        ]);
    }

    public static function table(Table $table): Table
    {
        // Lue une fois (réglage en cache), pas à chaque ligne.
        $anneeEnCours = AnneeEnCours::annee();

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('candidature.matricule')->label('Matricule')->fontFamily('mono')->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::rechercher($query, $search)),
                Tables\Columns\TextColumn::make('nom')->label('Nom')
                    ->getStateUsing(fn (Auditeur $record): string => trim(mb_strtoupper((string) $record->candidature?->nom).' '.$record->candidature?->prenom)),
                Tables\Columns\TextColumn::make('candidature.campagne.promotion_numero')->label('Promotion')
                    ->formatStateUsing(fn ($state): string => $state === null ? '—' : $state.'e'),
                Tables\Columns\TextColumn::make('inscriptionCourante.niveau')->label('Niveau')->placeholder('—')
                    // Dernière inscription : son année est rappelée quand ce n'est pas l'année en cours (30/11/2026).
                    ->description(fn (Auditeur $record): ?string => ($a = $record->inscriptionCourante?->annee_academique) !== null && $a !== $anneeEnCours ? $a : null),
                Tables\Columns\TextColumn::make('verse')->label('Versé')->alignEnd()
                    ->getStateUsing(fn (Auditeur $record): ?string => ($s = $record->inscriptionCourante?->situation()) === null ? null : LibelleSituation::fcfa($s->verse))
                    // Versements à confirmer par la scolarité (15/11/2026) : ils ne comptent pas encore pour la situation.
                    ->description(fn (Auditeur $record): ?string => ($a = (int) $record->inscriptionCourante?->situation()->aConfirmer) > 0 ? 'dont '.LibelleSituation::fcfa($a).' à confirmer' : null)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('reste')->label('Reste à payer')->alignEnd()
                    ->getStateUsing(fn (Auditeur $record): ?string => ($s = $record->inscriptionCourante?->situation()) === null ? null : LibelleSituation::fcfa($s->reste))
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('situation')->label('Situation')->badge()
                    ->getStateUsing(fn (Auditeur $record): string => LibelleSituation::libelle($record->inscriptionCourante))
                    ->color(fn (Auditeur $record): string => LibelleSituation::couleur(LibelleSituation::cle($record->inscriptionCourante))),
                Tables\Columns\TextColumn::make('statut')->label('Statut')->badge()
                    ->formatStateUsing(fn (string $state): string => Auditeur::STATUTS[$state] ?? $state)
                    ->color(fn (string $state): string => self::couleurStatut($state))
                    ->toggleable(),
                AccesAnticipe::colonne(),
                Tables\Columns\TextColumn::make('retrait')->label('')
                    ->getStateUsing(fn (Auditeur $record): ?string => $record->candidature?->withdrawn_at === null ? null : 'Retiré')
                    ->badge()->color('gray'),
                AuditeurResource\EtiquettesActions::colonne(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('promotion')->label('Promotion')
                    ->options(fn (): array => CampagneCandidature::query()->whereHas('candidatures.auditeur')->orderByDesc('promotion_numero')
                        ->pluck('promotion_numero', 'id')->map(fn ($n): string => $n.'e promotion')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('candidature', fn (Builder $c) => $c->where('campagne_id', $data['value']))),
                Tables\Filters\SelectFilter::make('statut')->label('Statut')->options(Auditeur::STATUTS),
                Tables\Filters\SelectFilter::make('niveau')->label('Niveau (dernière inscription)')->options(BaremeScolarite::NIVEAUX)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->where('niveau', $data['value']))),
                Tables\Filters\SelectFilter::make('situation')->label('Situation')
                    ->options([
                        LibelleSituation::NON_SOLDEE => 'Inscription non soldée',
                        // Tous ceux qui ont réglé l'inscription : en retard, à jour ou tout payé (07/12/2026).
                        CriteresListe::INSCRIPTION_SOLDEE => 'Droits d\'inscription soldés',
                        CriteresListe::TRANCHE1_NON_SOLDEE => CriteresListe::SITUATIONS[CriteresListe::TRANCHE1_NON_SOLDEE],
                        CriteresListe::TRANCHE2_NON_SOLDEE => CriteresListe::SITUATIONS[CriteresListe::TRANCHE2_NON_SOLDEE],
                        LibelleSituation::EN_RETARD => 'En retard (inscription soldée, tranche échue)',
                        LibelleSituation::A_JOUR => 'À jour',
                        LibelleSituation::SOLDEE => 'Soldé (toute l\'année)',
                        LibelleSituation::SUSPENDUE => 'Année suspendue (reste non réclamé)',
                        LibelleSituation::SANS_INSCRIPTION => 'Barème manquant',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        // Même priorité que le badge : une année suspendue (et non soldée) n'est que « suspendue ».
                        LibelleSituation::NON_SOLDEE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->inscriptionNonSoldee()->whereNull('suspendue_at')),
                        // Même priorité que le badge : une inscription non soldée n'est pas « en retard ».
                        LibelleSituation::EN_RETARD => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->inscriptionSoldee()->enRetard()),
                        LibelleSituation::A_JOUR => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->inscriptionSoldee()->whereNull('suspendue_at')
                            ->whereNot(fn (Builder $q) => $q->enRetard())
                            ->whereNot(fn (Builder $q) => $q->entierementSoldee())),
                        CriteresListe::INSCRIPTION_SOLDEE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->inscriptionSoldee()),
                        CriteresListe::TRANCHE1_NON_SOLDEE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->tranche1NonSoldee()),
                        CriteresListe::TRANCHE2_NON_SOLDEE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->tranche2NonSoldee()),
                        LibelleSituation::SOLDEE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->entierementSoldee()),
                        LibelleSituation::SUSPENDUE => $query->whereHas('inscriptionCourante', fn (Builder $i) => $i->whereNotNull('suspendue_at')
                            ->whereNot(fn (Builder $q) => $q->entierementSoldee())),
                        LibelleSituation::SANS_INSCRIPTION => $query->doesntHave('inscriptions'),
                        default => $query,
                    }),
                AccesAnticipe::filtre(),
                AuditeurResource\EtiquettesActions::filtre(),
            ])
            ->actions([
                AuditeurResource\MenuLigne::actions(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    AuditeurResource\AuditeurActions::message(),
                    AuditeurResource\EtiquettesActions::ajouterGroupe(),
                    AuditeurResource\EtiquettesActions::retirerGroupe(),
                    ComptesEcampusActions::creerGroupe(self::gardeAdmissions(Tables\Actions\BulkAction::make('creerComptesEcampus'))),
                    IdentifiantsMoodleActions::envoyerGroupe(self::gardeAdmissions(Tables\Actions\BulkAction::make('envoyerIdentifiantsMoodleBulk'))),
                    DocumentsAuditeursActions::selection(self::gardeAdmissions(Tables\Actions\BulkAction::make('lettresAdmissionBulk')), ParametresLettres::DOCUMENT_ADMISSION),
                    DocumentsAuditeursActions::selection(self::gardeAdmissions(Tables\Actions\BulkAction::make('accesFoadBulk')), ParametresLettres::DOCUMENT_ACCES),
                ])->label('Actions sur la sélection'),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            // Fiche en onglets (lot 32, choix du Chef de projet du 25/11/2026) : un bandeau résumé sous le nom (page), puis
            // une rubrique par onglet ; l'onglet ouvert reste dans l'adresse (?onglet=…).
            Infolists\Components\Tabs::make('fiche')->persistTabInQueryString('onglet')->columnSpanFull()->tabs([
                Infolists\Components\Tabs\Tab::make('Identité')->icon('heroicon-o-identification')->schema([
                    Infolists\Components\Section::make('Identité')->columns(3)->schema([
                        Infolists\Components\TextEntry::make('candidature.matricule')->label('Matricule')->fontFamily('mono')->copyable()
                            // Q2 (16/11/2026) : après la reprise du matricule ACMA, l'ancien reste lisible (reçus déjà émis, identifiant eCampus).
                            ->helperText(fn (Auditeur $record): ?string => ($ancien = $record->candidature?->reinscriptionAcma?->ancien_matricule) !== null
                                ? 'Ancien matricule : '.$ancien.' (reçus émis avant la reprise ; identifiant eCampus inchangé)' : null),
                        Infolists\Components\TextEntry::make('nom')->label('Nom et prénom')
                            ->getStateUsing(fn (Auditeur $record): string => trim(mb_strtoupper((string) $record->candidature?->nom).' '.$record->candidature?->prenom)),
                        Infolists\Components\TextEntry::make('candidature.phone_e164')->label('Téléphone'),
                        Infolists\Components\TextEntry::make('candidature.campagne.promotion_numero')->label('Promotion')
                            ->formatStateUsing(fn ($state): string => $state.'e promotion'),
                        AuditeurResource\SpecialiteActions::entree(),
                        Infolists\Components\TextEntry::make('candidature.withdrawn_at')->label('Dossier de candidature')
                            ->getStateUsing(fn (Auditeur $record): string => $record->candidature?->withdrawn_at === null ? 'En cours' : 'Retiré le '.$record->candidature->withdrawn_at->timezone('Africa/Douala')->format('d/m/Y'))
                            ->badge()->color(fn (Auditeur $record): string => $record->candidature?->withdrawn_at === null ? 'success' : 'gray'),
                        AuditeurResource\EtiquettesActions::entree(),
                    ]),
                    Infolists\Components\Section::make('Statut')->columns(3)
                        ->visible(fn (Auditeur $record): bool => $record->statut !== Auditeur::STATUT_ACTIF || $record->statut_depuis !== null)
                        ->schema([
                            Infolists\Components\TextEntry::make('statut')->label('Statut')->badge()
                                ->formatStateUsing(fn (string $state): string => Auditeur::STATUTS[$state] ?? $state)
                                ->color(fn (string $state): string => self::couleurStatut($state)),
                            Infolists\Components\TextEntry::make('statut_depuis')->label('Depuis le')->date('d/m/Y')->placeholder('—'),
                            Infolists\Components\TextEntry::make('statut_motif')->label('Motif')->placeholder('—'),
                            Infolists\Components\TextEntry::make('suspension')->label('Suspension sur demande écrite')->columnSpanFull()
                                ->getStateUsing(fn (Auditeur $record): ?string => AuditeurResource\SuspensionActions::resume($record))
                                ->visible(fn (Auditeur $record): bool => $record->suspensions()->exists()),
                        ]),
                ]),
                Infolists\Components\Tabs\Tab::make('Finances')->icon('heroicon-o-banknotes')->schema([
                    Infolists\Components\Section::make('Situation financière')
                        ->description(fn (Auditeur $record): ?string => $record->inscriptionCourante === null ? null
                            : $record->inscriptionCourante->annee_academique.' · '.(BaremeScolarite::NIVEAUX[$record->inscriptionCourante->niveau] ?? $record->inscriptionCourante->niveau))
                        ->schema([
                            Infolists\Components\ViewEntry::make('situation')->hiddenLabel()->view('filament.scolarite.situation'),
                        ]),
                    // La liste des versements et des reçus, avec ses gestes, dans l'onglet (auparavant sous la fiche).
                    // Chargée après la fiche (rapidité, 01/12/2026) : 151 Ko sur les 520 Ko d'une fiche en prod.
                    Infolists\Components\Livewire::make(VersementsRelationManager::class, fn (Auditeur $record): array => ['ownerRecord' => $record, 'pageClass' => Pages\ViewAuditeur::class])
                        ->key('versements')->lazy()
                        ->visible(fn (Auditeur $record): bool => VersementsRelationManager::canViewForRecord($record, Pages\ViewAuditeur::class)),
                ]),
                Infolists\Components\Tabs\Tab::make('Parcours et notes')->icon('heroicon-o-academic-cap')
                    ->visible(fn (): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER) || (bool) auth()->user()?->can(ArchivesAcma::CONSULTER))
                    ->schema([
                        Infolists\Components\Section::make('Parcours LMD')
                            ->visible(fn (): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER))
                            ->schema([
                                Infolists\Components\TextEntry::make('parcours_lmd')->hiddenLabel()
                                    ->getStateUsing(fn (Auditeur $record): string => ParcoursActions::resume($record)),
                            ]),
                        Infolists\Components\Section::make('Notes de l\'année')
                            ->visible(fn (Auditeur $record): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER) && $record->inscriptionCourante?->parcours_id !== null)
                            ->schema([
                                Infolists\Components\ViewEntry::make('notes_lmd')->hiddenLabel()->view('filament.lmd.notes-auditeur'),
                            ]),
                        Infolists\Components\Section::make('Résultats arrêtés')
                            ->visible(fn (Auditeur $record): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER) && $record->inscriptionCourante !== null
                                && ResultatAnnuel::query()->where('inscription_annuelle_id', $record->inscriptionCourante->id)->exists())
                            ->schema([
                                Infolists\Components\TextEntry::make('resultats_lmd')->hiddenLabel()->listWithLineBreaks()
                                    ->getStateUsing(fn (Auditeur $record): array => ResultatAnnuel::query()->where('inscription_annuelle_id', $record->inscriptionCourante?->id)
                                        ->whereHas('deliberation', fn ($q) => $q->where('statut', 'arretee'))->with('deliberation')->get()
                                        ->map(fn (ResultatAnnuel $r): string => sprintf('%s (%s) : %s, %d crédits, moyenne %s%s',
                                            $r->deliberation->numero_pv, ($r->deliberation->estSemestrielle() ? mb_strtolower((string) $r->deliberation->libelleSemestre()).', ' : '')
                                                .($r->deliberation->session === 'rattrapage' ? 'rattrapage' : 'session normale'),
                                            $r->deliberation->decisions()[$r->decision] ?? $r->decision, $r->credits_acquis,
                                            $r->moyenne === null ? '—' : number_format((float) $r->moyenne, 2, ',', ' '),
                                            $r->deliberation->publiee_at ? ' · publié' : ' · non publié'))->all()),
                            ]),
                        // Lot 15d : années reprises d'ACMA quand un dossier d'archive est lié à cet auditeur (lecture seule).
                        Infolists\Components\Section::make('Historique ACMA')
                            ->description('Années reprises de l\'ancien logiciel ACMA, en lecture seule. Les décisions sont celles d\'ACMA ou transcrites d\'un PV signé.')
                            ->visible(fn (Auditeur $record): bool => (bool) auth()->user()?->can(ArchivesAcma::CONSULTER)
                                && AcmaDossier::query()->where('auditeur_id', $record->id)->whereNull('retire_de_la_source_at')->exists())
                            ->schema([
                                Infolists\Components\RepeatableEntry::make('dossiers_acma')->hiddenLabel()->columns(4)
                                    ->getStateUsing(fn (Auditeur $record) => AcmaDossier::query()->where('auditeur_id', $record->id)->whereNull('retire_de_la_source_at')
                                        ->with(['inscriptions' => fn ($q) => $q->whereNull('retire_de_la_source_at'), 'complements.auteur:id,name'])->get())
                                    ->schema([
                                        Infolists\Components\TextEntry::make('matricule')->label('Dossier d\'archive')->fontFamily('mono')
                                            ->url(fn (AcmaDossier $record): ?string => ArchiveAcmaResource::canAccess() ? ArchiveAcmaResource::getUrl('view', ['record' => $record]) : null),
                                        Infolists\Components\TextEntry::make('annees_acma')->label('Années')->columnSpan(3)->listWithLineBreaks()
                                            ->getStateUsing(fn (AcmaDossier $record): array => $record->inscriptions->sortBy(['annee', 'niveau_acma'])
                                                ->map(fn (AcmaInscription $i): string => $i->annee.' · '.$i->niveau.' ('.$i->niveau_acma.') : '.ArchivesAcma::decision($i, $record->complements)['libelle']
                                                    .($i->credits_acquis === null ? '' : ', crédits '.$i->credits_acquis.' / '.($i->credits_programme ?? '?')))
                                                ->values()->all()),
                                    ]),
                                // Lot 15e : notes par UE, chargées après la fiche.
                                Infolists\Components\Livewire::make(NotesAcmaAuditeur::class, fn (Auditeur $record): array => ['auditeur' => $record])
                                    ->key('notes-acma')->lazy(),
                            ]),
                    ]),
                // Profil académique (spec du profil, étape 3) : administrateur et scolarité, chargé après la fiche.
                Infolists\Components\Tabs\Tab::make('Profil académique')->icon('heroicon-o-chart-bar')
                    ->visible(fn (): bool => ProfilAcademiqueVue::peutVoirProfil())
                    ->schema([
                        Infolists\Components\Livewire::make(ProfilAcademiqueVue::class, fn (Auditeur $record): array => ['auditeur' => $record])
                            ->key('profil-academique')->lazy(),
                    ]),
                Infolists\Components\Tabs\Tab::make('Documents')->icon('heroicon-o-document-text')
                    ->visible(fn (): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER))
                    ->schema([
                        Infolists\Components\Section::make('Documents officiels délivrés')
                            ->visible(fn (): bool => (bool) auth()->user()?->can(PermissionsLmd::CONSULTER))
                            ->schema([
                                Infolists\Components\TextEntry::make('documents_lmd')->hiddenLabel()->listWithLineBreaks()->placeholder('Aucun document officiel délivré.')
                                    ->getStateUsing(fn (Auditeur $record): array => DocumentDelivre::query()->where('auditeur_id', $record->id)->latest('id')->get()
                                        ->map(fn (DocumentDelivre $d): string => sprintf('%s — %s, délivré le %s%s', $d->numero, DocumentDelivre::TYPES[$d->type],
                                            $d->created_at?->timezone('Africa/Douala')->format('d/m/Y'),
                                            $d->estRevoque() ? ' · révoqué le '.$d->revoque_at->timezone('Africa/Douala')->format('d/m/Y').' ('.$d->revoque_motif.')' : ''))->all()),
                            ]),
                    ]),
                Infolists\Components\Tabs\Tab::make('Accès eCampus')->icon('heroicon-o-key')->schema([
                    Infolists\Components\Section::make('Accès à eCampus')->columns(2)->schema([
                        Infolists\Components\TextEntry::make('acces')->label('État')->badge()
                            ->getStateUsing(fn (Auditeur $record): string => self::libelleAcces($record))
                            ->color(fn (Auditeur $record): string => match ($record->candidature === null ? null : AccesEcampus::etat($record->candidature)) {
                                AccesEcampus::DISPONIBLE => 'success',
                                AccesEcampus::EN_PREPARATION => 'warning',
                                AccesEcampus::BLOQUE => 'danger',
                                default => 'gray',
                            }),
                        Infolists\Components\TextEntry::make('inscriptionCourante.acces_notifie_at')->label('SMS « accès disponibles »')
                            ->getStateUsing(fn (Auditeur $record): string => $record->inscriptionCourante?->acces_notifie_at === null ? 'Pas encore envoyé'
                                : 'Envoyé le '.$record->inscriptionCourante->acces_notifie_at->timezone('Africa/Douala')->format('d/m/Y à H:i')),
                        AccesAnticipe::encadre(),
                    ]),
                ]),
                Infolists\Components\Tabs\Tab::make('Historique')->icon('heroicon-o-clock')->schema([
                    Infolists\Components\Section::make('Historique')
                        ->description('Les 100 dernières entrées du journal : fiche, inscriptions, versements et dossier.')
                        ->schema([
                            Infolists\Components\Livewire::make(HistoriqueAuditeur::class, fn (Auditeur $record): array => ['auditeur' => $record])
                                ->key('historique')->lazy(),
                        ]),
                ]),
            ]),
        ]);
    }

    /**
     * Gestes des admissions repris ici : ils exigent aussi l'accès au module des
     * admissions, comme depuis la liste des candidatures (cf. ModuleAccess).
     *
     * @template T of \Filament\Actions\MountableAction
     *
     * @param  T  $action
     * @return T
     */
    public static function gardeAdmissions(MountableAction $action): MountableAction
    {
        return $action->hidden(fn (): bool => ! CandidatureResource::canAccess());
    }

    public static function couleurStatut(string $statut): string
    {
        return match ($statut) {
            Auditeur::STATUT_ACTIF => 'success',
            Auditeur::STATUT_DIPLOME => 'info',
            Auditeur::STATUT_SUSPENDU => 'warning',
            default => 'danger',
        };
    }

    /** État de l'accès eCampus en quelques mots, pour le bandeau de la fiche et la recherche globale. */
    public static function libelleAccesCourt(Auditeur $record): string
    {
        return match ($record->candidature === null ? null : AccesEcampus::etat($record->candidature)) {
            AccesEcampus::DISPONIBLE => 'disponible',
            AccesEcampus::EN_PREPARATION => 'compte à créer',
            AccesEcampus::BLOQUE => 'bloqué',
            default => 'dossier retiré',
        };
    }

    /**
     * Recherche globale (lot 32) : la barre du haut trouve les auditeurs par la même règle que la liste (matricule, nom,
     * prénom, téléphone) et ouvre leur fiche.
     *
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['candidature.matricule', 'candidature.nom', 'candidature.prenom', 'candidature.phone_e164'];
    }

    public static function getGlobalSearchResults(string $search): Collection
    {
        return self::rechercher(static::getGlobalSearchEloquentQuery()->with(['candidature', 'inscriptionCourante.parcours']), $search)
            ->limit(static::getGlobalSearchResultsLimit())->get()
            ->map(function (Auditeur $a): ?GlobalSearchResult {
                $url = static::getGlobalSearchResultUrl($a);
                if ($url === null) {
                    return null;
                }
                $i = $a->inscriptionCourante;

                return new GlobalSearchResult(
                    title: trim(($a->candidature?->matricule ?? 'sans matricule').' — '.mb_strtoupper((string) $a->candidature?->nom).' '.$a->candidature?->prenom),
                    url: $url,
                    details: array_filter([
                        'Année' => $i === null ? null : $i->annee_academique.' · '.(BaremeScolarite::NIVEAUX[$i->niveau] ?? $i->niveau)
                            .($i->parcours !== null ? ' · '.$i->parcours->libelle : ''),
                        'Statut' => Auditeur::STATUTS[$a->statut] ?? $a->statut,
                    ]),
                );
            })
            ->filter()->values();
    }

    public static function libelleAcces(Auditeur $record): string
    {
        $anticipe = $record->candidature !== null && AccesEcampus::accesAnticipe($record->candidature) !== null;

        return match ($record->candidature === null ? null : AccesEcampus::etat($record->candidature)) {
            AccesEcampus::DISPONIBLE => 'Disponible dans l\'espace de l\'auditeur'.($anticipe ? ' — accès accordé avant paiement' : ''),
            AccesEcampus::EN_PREPARATION => ($anticipe ? 'Accès accordé avant paiement' : 'Inscription soldée').', compte eCampus à créer : prévenez l\'USI',
            AccesEcampus::BLOQUE => 'Bloqué : inscription non soldée',
            default => 'Dossier retiré',
        };
    }

    public static function getRelations(): array
    {
        return [VersementsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAuditeurs::route('/'),
            'view' => Pages\ViewAuditeur::route('/{record}'),
        ];
    }

    /** Matricule, nom, prénom ou téléphone (chiffres seuls). */
    private static function rechercher(Builder $query, string $search): Builder
    {
        $terme = '%'.addcslashes(trim($search), '%_\\').'%';
        $chiffres = (string) preg_replace('/\D+/', '', $search);

        return $query->whereHas('candidature', fn (Builder $c) => $c->where(function (Builder $q) use ($terme, $chiffres): void {
            $q->where('matricule', 'ilike', $terme)
                ->orWhere('nom', 'ilike', $terme)
                ->orWhere('prenom', 'ilike', $terme);
            if (strlen($chiffres) >= 4) {
                $q->orWhere('phone_e164', 'like', '%'.$chiffres.'%');
            }
        }));
    }
}
