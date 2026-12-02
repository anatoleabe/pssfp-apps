<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Concerns\RestrictedToModule;
use App\Filament\Navigation\GroupeNavigation;
use App\Filament\Resources\UserResource\Pages;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AlertesSecurite;
use App\Services\Audit\RevueHabilitations;
use App\Services\Audit\VerrouillageComptes;
use App\Support\BelongsToModule;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Exceptions\Halt;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gestion des comptes back-office (créer un agent, changer ses rôles, réinitialiser
 * son accès) — remplace la création de comptes par seeder / tinker.
 *
 * Périmètre volontairement limité aux comptes disposant d'un rôle back-office
 * (cf. User::NON_PANEL_ROLES) : les milliers de comptes `candidat` créés par
 * apply.pssfp.org n'ont rien à faire dans cet écran, ils se gèrent via les
 * candidatures. Un filtre permet malgré tout de les retrouver ponctuellement.
 */
#[BelongsToModule('administration')]
class UserResource extends Resource
{
    use RestrictedToModule;

    protected static ?string $model = User::class;

    protected static ?string $modelLabel = 'Utilisateur';

    protected static ?string $pluralModelLabel = 'Utilisateurs';

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = GroupeNavigation::ADMINISTRATION;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('roles');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Identité')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nom complet')
                        ->required()
                        ->maxLength(150),
                    Forms\Components\TextInput::make('email')
                        ->label('Adresse email professionnelle')
                        ->email()
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->maxLength(150),
                    Forms\Components\TextInput::make('phone_e164')
                        ->label('Téléphone (format international)')
                        ->tel()
                        ->maxLength(20)
                        ->placeholder('+237699000000'),
                    Forms\Components\TextInput::make('phone_country')
                        ->label('Pays du numéro')
                        ->maxLength(2)
                        ->default('CM'),
                ]),

            Forms\Components\Section::make('Accès')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('password')
                        ->label('Mot de passe')
                        ->password()
                        ->revealable()
                        ->minLength(12)
                        ->required(fn (string $operation): bool => $operation === 'create')
                        // Le cast `hashed` du modèle chiffre déjà la valeur :
                        // ne pas rehacher ici sous peine de double hash.
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->helperText(fn (string $operation): string => $operation === 'create'
                            ? '12 caractères minimum. À transmettre à l\'agent par un canal sûr ; il pourra le changer ensuite.'
                            : 'Laisser vide pour conserver le mot de passe actuel.')
                        ->suffixAction(
                            Forms\Components\Actions\Action::make('generer')
                                ->label('Générer')
                                ->icon('heroicon-m-sparkles')
                                ->action(fn (Forms\Set $set) => $set('password', Str::password(16))),
                        ),
                    Forms\Components\Select::make('roles')
                        ->label('Rôles')
                        // Tous les rôles back-office, y compris ceux créés
                        // depuis l'écran des rôles — la liste ne se maintient
                        // plus dans le code.
                        ->relationship(
                            name: 'roles',
                            titleAttribute: 'name',
                            modifyQueryUsing: fn (Builder $query): Builder => $query
                                ->whereNotIn('name', User::NON_PANEL_ROLES)
                                ->orderBy('label'),
                        )
                        ->getOptionLabelFromRecordUsing(fn (Role $record): string => $record->display_name)
                        ->multiple()
                        ->preload()
                        ->required()
                        ->helperText('Un compte cumule les droits de tous ses rôles. Le détail du périmètre se règle dans Administration → Rôles.')
                        // Seul un super_admin fabrique un autre super_admin.
                        ->disableOptionWhen(fn (string $value): bool => $value === 'super_admin'
                            && auth()->user()?->hasRole('super_admin') !== true)
                        ->columnSpanFull(),
                    Forms\Components\Toggle::make('email_verified_at')
                        ->label('Compte actif (email vérifié)')
                        ->default(true)
                        ->helperText('Décocher bloque la connexion tant que l\'agent n\'a pas vérifié son adresse.')
                        ->formatStateUsing(fn (mixed $state): bool => $state !== null)
                        // On conserve l'horodatage d'origine pour ne pas
                        // réécrire la date de vérification à chaque édition.
                        ->dehydrateStateUsing(fn (bool $state, ?User $record): mixed => $state
                            ? ($record?->email_verified_at ?? now())
                            : null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        // Résolu une fois par rendu de table plutôt qu'une fois par badge :
        // une requête, et jamais de libellé périmé après un renommage.
        $roleLabels = Role::query()->pluck('label', 'name')->filter()->all();

        return $table
            ->defaultSort('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nom')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')->label('Email')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('roles.name')
                    ->label('Rôles')
                    ->badge()
                    // L'état reste l'identifiant technique (couleur fiable même
                    // si le rôle est renommé) ; seul l'affichage est traduit.
                    ->formatStateUsing(fn (string $state): string => $roleLabels[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'super_admin' => 'danger',
                        'admin' => 'warning',
                        'candidat' => 'gray',
                        default => 'primary',
                    }),
                Tables\Columns\IconColumn::make('two_factor_confirmed_at')
                    ->label('2FA')
                    ->boolean()
                    ->tooltip(fn (User $record): string => $record->two_factor_confirmed_at === null
                        ? 'Double authentification non configurée'
                        : 'Double authentification active'),
                Tables\Columns\IconColumn::make('email_verified_at')
                    ->label('Actif')
                    ->boolean(),
                Tables\Columns\IconColumn::make('verrouille_le')
                    ->label('Verrou')
                    ->state(fn (User $record): bool => VerrouillageComptes::estVerrouille($record))
                    ->icon(fn (bool $state): ?string => $state ? 'heroicon-s-lock-closed' : null)
                    ->color('danger')
                    ->tooltip(fn (User $record): ?string => ! VerrouillageComptes::estVerrouille($record) ? null
                        : 'Verrouillé le '.$record->verrouille_le->setTimezone('Africa/Douala')->format('d/m/Y à H:i')
                        .($record->verrouille_jusqua ? ' jusqu\'à '.$record->verrouille_jusqua->setTimezone('Africa/Douala')->format('H:i') : ' (levée manuelle)')
                        .' — '.$record->verrouille_motif),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('roles')
                    ->label('Rôle')
                    ->relationship('roles', 'name')
                    ->multiple()
                    ->preload(),
                Tables\Filters\TernaryFilter::make('email_verified_at')
                    ->label('Compte actif')
                    ->nullable(),
                // Actif par défaut : sans lui, les milliers de comptes candidats
                // rendraient l'écran inutilisable. Décocher pour tout voir.
                Tables\Filters\Filter::make('agents_seulement')
                    ->label('Comptes back-office uniquement')
                    ->toggle()
                    ->default(true)
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'roles',
                        fn (Builder $roles): Builder => $roles->whereNotIn('name', User::NON_PANEL_ROLES),
                    )),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('reset_2fa')
                    ->label('Réinitialiser la 2FA')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('L\'agent devra reconfigurer sa double authentification à sa prochaine connexion. À n\'utiliser qu\'en cas de perte du téléphone.')
                    ->visible(fn (User $record): bool => auth()->user()?->hasRole('super_admin') === true
                        && $record->two_factor_secret !== null)
                    ->action(function (User $record): void {
                        $record->forceFill([
                            'two_factor_secret' => null,
                            'two_factor_recovery_codes' => null,
                            'two_factor_confirmed_at' => null,
                        ])->save();
                        // Lot 14d-4 : nouveau jeton de rappel et alerte au titulaire (téléphone perdu, ou usurpation).
                        app(AlertesSecurite::class)->signaler($record, 'double authentification réinitialisée par un administrateur');
                        activity('comptes')->causedBy(auth()->user())->performedOn($record)->event('double_authentification_reinitialisee')
                            ->log('Double authentification réinitialisée');

                        Notification::make()
                            ->title('Double authentification réinitialisée')
                            ->body('L\'agent devra la reconfigurer à sa prochaine connexion.')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('revue_habilitations')
                    ->label('Revue des habilitations')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->color('gray')
                    ->visible(fn (User $record): bool => ! $record->is(auth()->user()) && auth()->user()?->can('update', $record) === true
                        && app(RevueHabilitations::class)->rolesRevisables($record) !== [])
                    ->modalDescription('Revue annuelle : décochez les rôles dont ce compte n\'a plus besoin ; ils lui seront retirés.')
                    ->fillForm(fn (User $record): array => ['maintenus' => app(RevueHabilitations::class)->rolesRevisables($record)])
                    ->form(fn (User $record): array => [
                        Forms\Components\CheckboxList::make('maintenus')->label('Rôles maintenus')
                            ->options(array_combine($r = app(RevueHabilitations::class)->rolesRevisables($record), $r)),
                        Forms\Components\Textarea::make('commentaire')->label('Commentaire (obligatoire si un rôle est retiré)')->maxLength(1000),
                    ])
                    ->action(function (User $record, array $data): void {
                        /** @var User $auteur */
                        $auteur = auth()->user();
                        try {
                            app(RevueHabilitations::class)->reviser($record, array_values((array) ($data['maintenus'] ?? [])), $data['commentaire'] ?? null, $auteur);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->danger()->title('Revue refusée')->body($e->getMessage())->send();

                            throw new Halt;
                        }
                        Notification::make()->title('Habilitations revues')->success()->send();
                    }),
                Tables\Actions\Action::make('deverrouiller')
                    ->label('Déverrouiller')
                    ->icon('heroicon-o-lock-open')
                    ->color('warning')
                    ->visible(fn (User $record): bool => VerrouillageComptes::estVerrouille($record)
                        && auth()->user()?->can(VerrouillageComptes::PERMISSION_DEVERROUILLER) === true)
                    ->modalDescription('Vérifiez d\'abord dans le journal des connexions qu\'il ne s\'agit pas d\'une tentative d\'intrusion. Le titulaire recevra un lien pour choisir un nouveau mot de passe ; l\'ancien ne fonctionnera plus.')
                    ->form([Forms\Components\Textarea::make('motif')->label('Motif')->required()->minLength(10)->maxLength(500)])
                    ->action(function (User $record, array $data): void {
                        /** @var User $auteur */
                        $auteur = auth()->user();
                        app(VerrouillageComptes::class)->deverrouiller($record, $auteur, (string) $data['motif']);
                        Notification::make()->title('Compte déverrouillé')->success()->send();
                    }),
                Tables\Actions\DeleteAction::make()
                    ->using(fn (User $record): bool => self::supprimer($record))
                    ->failureNotificationTitle(self::SUPPRESSION_REFUSEE),
            ])
            ->bulkActions([]);
    }

    /** Compte référencé (reprise d'ACMA, arbitrage, complément…) : la base garde ces traces (RESTRICT). */
    public const SUPPRESSION_REFUSEE = 'Ce compte a laissé des traces (reprise d\'ACMA, arbitrage, complément…) : il ne peut pas être supprimé. Retirez-lui plutôt ses rôles.';

    /** Supprime un compte, ou rend false si la base le refuse parce qu'il est référencé : jamais d'erreur 500. */
    public static function supprimer(User $user): bool
    {
        try {
            return (bool) DB::transaction(fn () => $user->delete());
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23503') {
                return false;
            }
            throw $e;
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
