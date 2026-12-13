<?php

namespace App\Filament\Pages\Auth;

use App\Actions\Authentication\DispatchPasswordRecovery;
use App\Actions\Authentication\ManageUserProfilePhoto;
use App\Actions\Authentication\UserSessionService;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Fortify\UpdateUserPassword;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Student\Pages\Profile as StudentProfilePage;
use App\Models\PendingEmailChange;
use App\Models\User;
use App\Support\DisplayDateTime;
use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use SensitiveParameter;

class AccountSecurity extends EditProfile
{
    protected static ?string $title = 'Profile';

    protected static ?string $slug = 'account-profile';

    protected string $view = 'filament.pages.profile';

    #[Locked]
    public bool $editingCredentials = false;

    public function startEditingCredentials(): void
    {
        $this->editingCredentials = true;
    }

    public function content(Schema $schema): Schema
    {
        $user = $this->getUser();
        $showMfa = $user instanceof User && ($user->isStaffCapable()
            || collect(Filament::getMultiFactorAuthenticationProviders())
                ->contains(fn (MultiFactorAuthenticationProvider $provider): bool => $provider->isEnabled($user)));

        $mfaComponents = $showMfa ? Arr::wrap($this->getMultiFactorAuthenticationContentComponent()) : [];

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 12])->schema([
                Section::make('Email and password')
                    ->description(fn (): string => $this->editingCredentials
                        ? 'Confirm your current password when saving changes.'
                        : 'Your sign-in identity and verified email address.')
                    ->headerActions([
                        Action::make('editCredentials')
                            ->label(fn (): string => $this->getUser() instanceof User && $this->getUser()->isStaffCapable()
                                ? 'Change password'
                                : 'Update email or password')
                            ->icon('heroicon-o-key')
                            ->color('gray')
                            ->size('sm')
                            ->visible(fn (): bool => ! $this->editingCredentials)
                            ->action(fn () => $this->startEditingCredentials()),
                    ])
                    ->extraAttributes(['class' => 'tala-profile-credentials-section'])
                    ->schema([$this->getFormContentComponent()])
                    ->columnSpan(['default' => 1, 'lg' => 7]),
                Grid::make(1)->schema([
                    ...$mfaComponents,
                    Section::make('Access and sessions')
                        ->compact()
                        ->extraAttributes(['class' => 'tala-profile-access-section'])
                        ->schema([
                            Grid::make(1)
                                ->extraAttributes(['class' => 'tala-profile-access-grid'])
                                ->schema([
                                    TextEntry::make('accountStatus')
                                        ->label('Account status')
                                        ->state(fn (): string => $this->accessAndSessions()['accountStatus'])
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('emailVerification')
                                        ->label('Email verification')
                                        ->state(fn (): string => $this->accessAndSessions()['emailVerification'])
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('lastSignIn')
                                        ->label('Last sign-in')
                                        ->state(fn (): string => $this->accessAndSessions()['lastSignIn'])
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('pendingEmailChange')
                                        ->label('Pending email change')
                                        ->state(fn (): ?string => $this->accessAndSessions()['pendingEmailChange'])
                                        ->visible(fn (): bool => filled($this->accessAndSessions()['pendingEmailChange']))
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('availableWorkspaces')
                                        ->label('Available workspaces')
                                        ->state(fn (): ?string => $this->accessAndSessions()['availableWorkspaces'])
                                        ->visible(fn (): bool => filled($this->accessAndSessions()['availableWorkspaces']))
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('automaticSignOut')
                                        ->label('Automatic sign-out')
                                        ->state(fn (): string => $this->accessAndSessions()['automaticSignOut'])
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                    TextEntry::make('rememberDevice')
                                        ->label('Remember device')
                                        ->state(fn (): ?string => $this->accessAndSessions()['rememberDevice'])
                                        ->visible(fn (): bool => filled($this->accessAndSessions()['rememberDevice']))
                                        ->extraEntryWrapperAttributes(['class' => 'tala-profile-access-item']),
                                ]),
                        ]),
                ])->columnSpan(['default' => 1, 'lg' => 5]),
            ]),
        ]);
    }

    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        if (! Filament::hasMultiFactorAuthentication()) {
            return null;
        }

        $user = Filament::auth()->user();

        return Section::make(__('filament-panels::auth/pages/edit-profile.multi_factor_authentication.label'))
            ->compact()
            ->extraAttributes(['class' => 'tala-profile-mfa-section'])
            ->schema(collect(Filament::getMultiFactorAuthenticationProviders())
                ->sort(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider): int => $multiFactorAuthenticationProvider->isEnabled($user) ? 0 : 1)
                ->map(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider): Component => Group::make($multiFactorAuthenticationProvider->getManagementSchemaComponents())
                    ->statePath($multiFactorAuthenticationProvider->getId())
                    ->extraAttributes(['class' => 'tala-profile-mfa-box']))
                ->all());
    }

    public function changePhotoAction(): Action
    {
        return Action::make('changePhoto')
            ->label(fn (): string => filled($this->getUser()->avatar_path) ? 'Change photo' : 'Upload photo')
            ->icon('heroicon-o-camera')
            ->color('gray')
            ->modalHeading('Profile photo')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Choose a photo for your account profile. Your photo stays private.')
            ->modalSubmitActionLabel('Save photo')
            ->authorize(function (): bool {
                $user = $this->getUser();

                return $user instanceof User
                    && $user->canAuthenticate()
                    && (! $user->hasRole('student') || $user->hasAccessibleStudentProfile() || $user->isStaffCapable());
            })
            ->schema([
                ManageUserProfilePhoto::fileUploadField(),
            ])
            ->action(function (array $data): void {
                $actor = $this->getUser();
                abort_unless(
                    $actor instanceof User
                    && $actor->canAuthenticate()
                    && (! $actor->hasRole('student') || $actor->hasAccessibleStudentProfile() || $actor->isStaffCapable()),
                    403,
                );
                app(ManageUserProfilePhoto::class)->upload($actor, $data['photo'] ?? null);
                Notification::make()->title('Profile photo updated')->success()->send();
            });
    }

    public function removePhotoAction(): Action
    {
        return Action::make('removePhoto')
            ->label('Remove photo')
            ->icon('heroicon-o-trash')
            ->color('gray')
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalHeading('Remove profile photo')
            ->modalDescription('Your account will return to showing your initials.')
            ->modalSubmitActionLabel('Remove photo')
            ->visible(fn (): bool => $this->getUser() instanceof User && filled($this->getUser()->avatar_path))
            ->authorize(fn (): bool => $this->getUser() instanceof User && $this->getUser()->canAuthenticate())
            ->action(function (): void {
                $actor = $this->getUser();
                abort_unless($actor instanceof User && $actor->canAuthenticate(), 403);
                app(ManageUserProfilePhoto::class)->remove($actor);
                Notification::make()->title('Profile photo removed')->success()->send();
            });
    }

    /**
     * @return array{
     *     accountStatus: string,
     *     emailVerification: string,
     *     lastSignIn: string,
     *     pendingEmailChange: ?string,
     *     availableWorkspaces: ?string,
     *     automaticSignOut: string,
     *     rememberDevice: ?string,
     * }
     */
    public function accessAndSessions(): array
    {
        $user = $this->getUser();
        abort_unless($user instanceof User, 403);

        $user->loadMissing([
            'pendingEmailChanges' => fn ($query) => $query
                ->whereNull('verified_at')
                ->whereNull('superseded_at')
                ->where('expires_at', '>', now())
                ->latest('id'),
        ]);

        $pendingChange = $user->pendingEmailChanges
            ->sortByDesc('id')
            ->first(fn (PendingEmailChange $change): bool => $change->verified_at === null
                && $change->superseded_at === null
                && $change->expires_at?->isFuture() === true);

        $contexts = app(WorkspaceContextResolver::class)->availableContexts($user);
        $sessionService = app(UserSessionService::class);

        return [
            'accountStatus' => User::statusLabel($user->status),
            'emailVerification' => $user->email_verified_at !== null
                ? 'Verified · '.DisplayDateTime::format($user->email_verified_at, 'M j, Y')
                : 'Not verified',
            'lastSignIn' => DisplayDateTime::format($user->last_successful_sign_in_at, 'M j, Y, g:i A', 'No sign-in recorded'),
            'pendingEmailChange' => $pendingChange instanceof PendingEmailChange
                ? $pendingChange->new_email.' · expires '.DisplayDateTime::format($pendingChange->expires_at, 'M j, Y, g:i A')
                : null,
            'availableWorkspaces' => count($contexts) > 1
                ? collect($contexts)->pluck('label')->implode(', ')
                : null,
            'automaticSignOut' => $sessionService->idleTimeoutMinutes($user).' minutes of inactivity',
            'rememberDevice' => $sessionService->rememberAllowed($user)
                ? 'Optional at sign-in'
                : null,
        ];
    }

    /**
     * @return array{
     *     name: string,
     *     email: string,
     *     initials: string,
     *     photoUrl: ?string,
     *     identifier: string,
     *     identifierLabel: ?string,
     *     roleBadge: string,
     *     roleBadges: list<array{role: ?string, label: string, color: string, icon: ?string}>,
     *     isStudentPanel: bool,
     *     accountProfileUrl: ?string,
     *     studentProfileUrl: ?string,
     *     switchWorkspaceUrl: ?string,
     * }
     */
    public function profileIdentity(): array
    {
        $user = $this->getUser();
        abort_unless($user instanceof User, 403);

        $user->loadMissing(['roles', 'staffAccessProfile', 'studentProfile', 'currentAdmissionApplication']);

        $name = $user->getFilamentName();
        $resolver = app(WorkspaceContextResolver::class);
        $contexts = $resolver->availableContexts($user);
        $selected = $resolver->selected($user) ?? array_key_first($contexts);

        $roleBadge = match (true) {
            is_string($selected) && isset(User::staffRoleOptions()[$selected]) => User::staffRoleOptions()[$selected],
            $selected === 'student' || $user->hasRole('student') => 'Student',
            $user->isStaffCapable() => 'Staff',
            default => 'Applicant',
        };

        $canonicalOrder = array_flip(array_keys(UsersTable::roleOptions()));
        $roleBadges = $user->roles
            ->pluck('name')
            ->filter(fn (mixed $role): bool => is_string($role) && trim($role) !== '')
            ->unique()
            ->sortBy(fn (string $role): int => $canonicalOrder[$role] ?? PHP_INT_MAX)
            ->values()
            ->map(fn (string $role): array => [
                'role' => $role,
                'label' => UsersTable::roleLabel($role),
                'color' => UsersTable::roleColor($role),
                'icon' => UsersTable::roleIcon($role),
            ])
            ->all();

        if ($roleBadges === []) {
            $roleBadges = [[
                'role' => null,
                'label' => $roleBadge,
                'color' => 'gray',
                'icon' => null,
            ]];
        }

        $identifier = '';
        $identifierLabel = null;
        if ($user->isStaffCapable() && filled($user->staffAccessProfile?->staff_identifier)) {
            $identifier = (string) $user->staffAccessProfile->staff_identifier;
            $identifierLabel = 'Staff ID';
        } elseif ($user->hasRole('student') && filled($user->studentProfile?->student_number)) {
            $identifier = (string) $user->studentProfile->student_number;
            $identifierLabel = 'Student number';
        } elseif (filled($user->currentAdmissionApplication?->application_reference)) {
            $identifier = (string) $user->currentAdmissionApplication->application_reference;
            $identifierLabel = 'Application reference';
        }

        $initials = $this->resolveInitials($user, $name);

        $isStudentPanel = Filament::getCurrentPanel()?->getId() === 'student';

        $studentProfileUrl = $user->studentProfile !== null
            && ($isStudentPanel || array_key_exists('student', $contexts))
            ? StudentProfilePage::getUrl(panel: 'student')
            : null;

        return [
            'name' => $name,
            'email' => (string) $user->email,
            'initials' => $initials,
            'photoUrl' => $user->getFilamentAvatarUrl(),
            'identifier' => $identifier,
            'identifierLabel' => $identifierLabel,
            'roleBadge' => $roleBadge,
            'roleBadges' => $roleBadges,
            'isStudentPanel' => $isStudentPanel,
            'accountProfileUrl' => $isStudentPanel ? self::getUrl(panel: 'student') : null,
            'studentProfileUrl' => $studentProfileUrl,
            'switchWorkspaceUrl' => count($contexts) > 1 ? route('workspace-chooser') : null,
        ];
    }

    private function resolveInitials(User $user, string $name): string
    {
        if ($user->hasCanonicalNameParts()) {
            return mb_strtoupper(mb_substr((string) $user->first_name, 0, 1).mb_substr((string) $user->last_name, 0, 1));
        }

        $words = preg_split('/\s+/', trim($name)) ?: [];
        if (count($words) >= 2) {
            return mb_strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[count($words) - 1], 0, 1));
        }

        return mb_strtoupper(mb_substr(trim($name), 0, 2)) ?: 'U';
    }

    /** @return array<Action> */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction()->visible(fn (): bool => $this->editingCredentials),
            $this->getSaveFormAction()->label('Save changes')->visible(fn (): bool => $this->editingCredentials),
        ];
    }

    public function getFormActionsAlignment(): string|Alignment
    {
        return Alignment::End;
    }

    protected function getCancelFormAction(): Action
    {
        return Action::make('cancelChanges')
            ->label('Cancel')
            ->color('gray')
            ->action(fn () => $this->discardPendingCredentialEdits());
    }

    public function discardPendingCredentialEdits(): void
    {
        $this->fillForm();
        $this->clearCredentialSecrets();
        $this->resetValidation();
        $this->editingCredentials = false;
    }

    public function save(): void
    {
        $this->resetErrorBag([
            'data.currentPassword',
            'data.password',
            'data.passwordConfirmation',
            'data.email',
        ]);

        if (! $this->hasPendingCredentialSubmission()) {
            $message = $this->getUser() instanceof User && $this->getUser()->isStaffCapable()
                ? 'Enter your current password and a new password to save changes.'
                : 'Change your sign-in email or enter a new password before saving.';

            throw ValidationException::withMessages([
                'data.password' => $message,
            ]);
        }

        parent::save();

        $this->clearCredentialSecrets();
        $this->editingCredentials = false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        $passwordChanged = filled($data['password'] ?? null);

        $updated = parent::handleRecordUpdate($record, $data);

        if ($passwordChanged && $updated instanceof User) {
            app(UpdateUserPassword::class)->completePasswordChange(
                $updated,
                request()->hasSession() ? request()->session()->getId() : null,
            );
        }

        return $updated;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->inlineLabel(false)
            ->columns(1)
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                Fieldset::make('Change password')
                    ->columns(1)
                    ->visible(fn (): bool => $this->editingCredentials)
                    ->extraAttributes(['class' => 'tala-profile-password-box'])
                    ->schema([
                        $this->getCurrentPasswordFormComponent(),
                        $this->getPasswordFormComponent(),
                        $this->getPasswordConfirmationFormComponent(),
                    ]),
            ]);
    }

    protected function getNameFormComponent(): TextInput
    {
        return TextInput::make('name')
            ->label('Account identity')
            ->disabled()
            ->dehydrated(false)
            ->formatStateUsing(fn (?string $state): string => $this->getUser() instanceof User ? $this->getUser()->getFilamentName() : (filled($state) ? $state : 'Applicant account'));
    }

    protected function getEmailFormComponent(): TextInput
    {
        $component = parent::getEmailFormComponent();

        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament profile email component must be a text input.');
        }

        return $component
            ->label('Verified sign-in email')
            ->live(condition: false)
            ->disabled(fn (): bool => ! $this->editingCredentials || ($this->getUser() instanceof User && $this->getUser()->isStaffCapable()))
            ->helperText(fn (): string => $this->getUser() instanceof User && $this->getUser()->isStaffCapable()
                ? 'Staff account email changes are managed by a System Administrator.'
                : 'Your current email remains active until the new address is verified.');
    }

    protected function getCurrentPasswordFormComponent(): TextInput
    {
        $component = parent::getCurrentPasswordFormComponent();

        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament profile current-password component must be a text input.');
        }

        return $component
            ->visible(true)
            ->required(fn (Get $get): bool => filled($get('password')) || $this->isEmailChanged($get))
            ->helperText(fn (): string => $this->getUser() instanceof User && $this->getUser()->isStaffCapable()
                ? 'Required to change your password.'
                : 'Required to change your password or sign-in email.')
            ->hintAction(DispatchPasswordRecovery::authenticatedAction())
            ->columnSpanFull();
    }

    protected function getPasswordFormComponent(): TextInput
    {
        $component = parent::getPasswordFormComponent();

        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament profile password component must be a text input.');
        }

        return $component
            ->live(condition: false)
            ->required(fn (Get $get): bool => filled($get('passwordConfirmation')) || (filled($get('currentPassword')) && ! $this->isEmailChanged($get)))
            ->rule(function () {
                return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void {
                    $user = $this->getUser();

                    if (filled($value) && $user instanceof User && Hash::check((string) $value, (string) $user->password)) {
                        $fail('Choose a new password that differs from your current password.');
                    }
                };
            })
            ->helperText('Use 15–64 characters. Spaces and password-manager paste are allowed.')
            ->columnSpanFull();
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        $component = parent::getPasswordConfirmationFormComponent();

        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament profile password confirmation component must be a text input.');
        }

        return $component
            ->visible(true)
            ->required(fn (Get $get): bool => filled($get('password')))
            ->columnSpanFull();
    }

    private function isEmailChanged(Get $get): bool
    {
        return $this->emailChangedFromCurrent($get('email'));
    }

    private function hasPendingCredentialSubmission(): bool
    {
        return $this->emailChangedFromCurrent($this->data['email'] ?? null)
            || filled($this->data['currentPassword'] ?? null)
            || filled($this->data['password'] ?? null)
            || filled($this->data['passwordConfirmation'] ?? null);
    }

    private function emailChangedFromCurrent(mixed $candidateEmail): bool
    {
        $user = $this->getUser();

        if (! $user instanceof User || $user->isStaffCapable()) {
            return false;
        }

        return trim((string) ($candidateEmail ?? '')) !== (string) $user->getAttributeValue('email');
    }

    private function clearCredentialSecrets(): void
    {
        $this->data['currentPassword'] = null;
        $this->data['password'] = null;
        $this->data['passwordConfirmation'] = null;
    }
}
