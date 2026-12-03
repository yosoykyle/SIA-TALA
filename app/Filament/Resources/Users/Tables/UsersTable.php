<?php

namespace App\Filament\Resources\Users\Tables;

use App\Actions\Authentication\DispatchPasswordRecovery;
use App\Actions\Authentication\StaffMfaService;
use App\Actions\SystemAdministration\StaffInvitationService;
use App\Actions\SystemAdministration\UserAccessService;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Support\DisplayDateTime;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UsersTable
{
    /** @return array<string, string> */
    public static function roleOptions(): array
    {
        return [
            ...User::staffRoleOptions(),
            'student' => 'Student',
            'applicant' => 'Applicant',
        ];
    }

    public static function roleLabel(mixed $role): string
    {
        if (! is_string($role) || trim($role) === '') {
            return 'Unassigned';
        }

        return self::roleOptions()[$role] ?? str($role)->replace(['-', '_'], ' ')->headline()->toString();
    }

    public static function roleColor(mixed $role): string
    {
        return match ($role) {
            User::StaffRoleSystemSuperAdmin => 'danger',
            User::StaffRoleAccounting, User::StaffRoleAcademicHead => 'warning',
            User::StaffRoleRegistrar, User::StaffRoleFaculty => 'primary',
            default => 'gray',
        };
    }

    public static function roleIcon(mixed $role): ?string
    {
        return match ($role) {
            User::StaffRoleSystemSuperAdmin => 'heroicon-m-shield-check',
            User::StaffRoleAccounting => 'heroicon-m-banknotes',
            User::StaffRoleAcademicHead => 'heroicon-m-scale',
            User::StaffRoleRegistrar => 'heroicon-m-clipboard-document-check',
            User::StaffRoleFaculty => 'heroicon-m-academic-cap',
            'student' => 'heroicon-m-user',
            'applicant' => 'heroicon-m-identification',
            default => null,
        };
    }

    public static function displayName(User $record): string
    {
        return filled($record->name) ? (string) $record->name : 'Applicant account #'.$record->getKey();
    }

    public static function initials(User $record): string
    {
        if (filled($record->first_name) && filled($record->last_name)) {
            return Str::upper(mb_substr(trim((string) $record->first_name), 0, 1).mb_substr(trim((string) $record->last_name), 0, 1));
        }

        $name = trim((string) $record->name);

        if ($name !== '') {
            $words = preg_split('/\s+/', $name) ?: [];
            $first = mb_substr($words[0] ?? '', 0, 1);
            $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : mb_substr($words[0] ?? '', 1, 1);
            $initials = Str::upper($first.$last);

            if ($initials !== '') {
                return $initials;
            }
        }

        return 'AC';
    }

    /**
     * @return array{label: ?string, value: ?string, pill: string}
     */
    public static function institutionalIdentity(User $record): array
    {
        $staffId = filled($record->staffAccessProfile?->staff_identifier)
            ? trim((string) $record->staffAccessProfile->staff_identifier)
            : null;
        $studentNumber = filled($record->studentProfile?->student_number)
            ? trim((string) $record->studentProfile->student_number)
            : null;
        $applicationReference = filled($record->currentAdmissionApplication?->application_reference)
            ? trim((string) $record->currentAdmissionApplication->application_reference)
            : null;

        if ($record->isStaffCapable() && $staffId !== null) {
            return ['label' => 'Staff ID', 'value' => $staffId, 'pill' => 'Staff ID: '.$staffId];
        }

        if ($record->hasAssignedRole('student') && $studentNumber !== null) {
            return ['label' => 'Student No.', 'value' => $studentNumber, 'pill' => 'Student No.: '.$studentNumber];
        }

        if ($record->hasAssignedRole('applicant') && $applicationReference !== null) {
            return ['label' => 'App Ref', 'value' => $applicationReference, 'pill' => 'App Ref: '.$applicationReference];
        }

        if ($staffId !== null) {
            return ['label' => 'Staff ID', 'value' => $staffId, 'pill' => 'Staff ID: '.$staffId];
        }

        if ($studentNumber !== null) {
            return ['label' => 'Student No.', 'value' => $studentNumber, 'pill' => 'Student No.: '.$studentNumber];
        }

        if ($applicationReference !== null) {
            return ['label' => 'App Ref', 'value' => $applicationReference, 'pill' => 'App Ref: '.$applicationReference];
        }

        return ['label' => null, 'value' => null, 'pill' => 'Not assigned'];
    }

    public static function accountSubtitle(User $record): string
    {
        $identity = self::institutionalIdentity($record);

        return $identity['value'] !== null
            ? $record->email.' · '.$identity['pill']
            : (string) $record->email;
    }

    private static function accountSubtitleHtml(User $record): HtmlString
    {
        $identity = self::institutionalIdentity($record);
        $email = '<span style="display:block;overflow-wrap:anywhere;">'.e((string) $record->email).'</span>';

        if ($identity['value'] === null) {
            return new HtmlString($email);
        }

        return new HtmlString($email.'<span style="display:block;margin-top:0.125rem;">'.e($identity['pill']).'</span>');
    }

    public static function mfaStatusLabel(User $record): string
    {
        if (! $record->isStaffCapable()) {
            return 'Not required';
        }

        return filled($record->two_factor_confirmed_at) ? 'Enrolled' : 'Setup required';
    }

    public static function mfaStatusColor(User $record): string
    {
        if (! $record->isStaffCapable()) {
            return 'gray';
        }

        return filled($record->two_factor_confirmed_at) ? 'success' : 'warning';
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Account')
                    ->state(fn (User $record): string => self::displayName($record))
                    ->description(fn (User $record): HtmlString => self::accountSubtitleHtml($record))
                    ->weight('semibold')
                    ->wrap()
                    ->extraCellAttributes(['style' => 'max-width: 13.5rem; white-space: normal; overflow-wrap: anywhere;'])
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $identity) use ($search): void {
                        $identity->where('name', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%')
                            ->orWhere('username', 'like', '%'.$search.'%')
                            ->orWhereHas('staffAccessProfile', fn (Builder $profile): Builder => $profile->where('staff_identifier', 'like', '%'.$search.'%'))
                            ->orWhereHas('studentProfile', fn (Builder $student): Builder => $student->where('student_number', 'like', '%'.$search.'%'))
                            ->orWhereHas('admissionApplications', fn (Builder $applications): Builder => $applications->where('application_reference', 'like', '%'.$search.'%'));
                    }))
                    ->sortable(),
                TextColumn::make('roles.name')
                    ->label('Role')
                    ->state(fn (User $record): array => $record->roles->pluck('name')->values()->all())
                    ->formatStateUsing(fn (mixed $state, User $record): string => is_string($state) && $record->isRoleSuspended($state)
                        ? self::roleLabel($state).' (Suspended)'
                        : self::roleLabel($state))
                    ->badge()
                    ->color(fn (mixed $state, User $record): string => is_string($state) && $record->isRoleSuspended($state)
                        ? 'gray'
                        : self::roleColor($state))
                    ->icon(fn (mixed $state): ?string => self::roleIcon($state))
                    ->wrap()
                    ->placeholder('Unassigned'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => User::statusLabel($state))
                    ->color(fn (?string $state): string => User::statusColor($state))
                    ->wrap(),
                TextColumn::make('two_factor_confirmed_at')
                    ->label('MFA')
                    ->state(fn (User $record): string => self::mfaStatusLabel($record))
                    ->badge()
                    ->color(fn (User $record): string => self::mfaStatusColor($record))
                    ->wrap(),
                TextColumn::make('last_successful_sign_in_at')
                    ->label('Last sign-in')
                    ->state(fn (User $record): string => DisplayDateTime::format($record->last_successful_sign_in_at, 'M j, Y', 'Never'))
                    ->description(fn (User $record): ?string => $record->last_successful_sign_in_at !== null
                        ? DisplayDateTime::format($record->last_successful_sign_in_at, 'g:i A')
                        : null)
                    ->sortable()
                    ->visibleFrom('xl')
                    ->extraCellAttributes(['class' => 'tabular-nums', 'style' => 'white-space: normal;']),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label('Role / workspace')
                    ->options(self::roleOptions())
                    ->multiple()
                    ->columnSpanFull()
                    ->query(function (Builder $query, array $data): Builder {
                        $values = array_values(array_filter(
                            (array) ($data['values'] ?? (filled($data['value'] ?? null) ? [$data['value']] : [])),
                            static fn (mixed $role): bool => is_string($role) && trim($role) !== '',
                        ));

                        return $values !== []
                            ? $query->whereHas('roles', fn (Builder $roles): Builder => $roles->whereIn('name', $values))
                            : $query;
                    }),
                SelectFilter::make('status')
                    ->label('Account status')
                    ->options([
                        User::StatusInvitationPending => 'Invitation pending',
                        User::StatusVerificationRequired => 'Verification required',
                        User::StatusActive => 'Active',
                        User::StatusDisabled => 'Disabled',
                    ]),
                SelectFilter::make('verification')
                    ->label('Verification status')
                    ->options([
                        'verified' => 'Verified',
                        'pending' => 'Pending verification',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'verified' => $query->whereNotNull('email_verified_at'),
                        'pending' => $query->whereNull('email_verified_at'),
                        default => $query,
                    }),
                Filter::make('created_at')
                    ->label('Created date')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            DatePicker::make('from')->label('Created from'),
                            DatePicker::make('until')->label('Created until'),
                        ]),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('Created from '.Carbon::parse($data['from'])->toFormattedDateString())
                                ->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('Created until '.Carbon::parse($data['until'])->toFormattedDateString())
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
                Filter::make('last_successful_sign_in_at')
                    ->label('Last sign-in')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            DatePicker::make('from')->label('Signed in from'),
                            DatePicker::make('until')->label('Signed in until'),
                        ]),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('last_successful_sign_in_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('last_successful_sign_in_at', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('Signed in from '.Carbon::parse($data['from'])->toFormattedDateString())
                                ->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('Signed in until '.Carbon::parse($data['until'])->toFormattedDateString())
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->filtersLayout(FiltersLayout::Dropdown)
            ->filtersFormColumns(2)
            ->deferFilters(false)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filters')->size(Size::Small))
            ->filtersResetAction(fn (Action $action, Table $table): Action => $action->visible(fn (): bool => $table->isFiltered()))
            ->columnManager(false)
            ->searchPlaceholder('Search name, email, or ID')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['roles', 'activeRoleSuspensions', 'staffAccessProfile', 'staffInvitations', 'studentProfile', 'currentAdmissionApplication'])
                ->orderByRaw("CASE status WHEN 'invitation_pending' THEN 0 WHEN 'verification_required' THEN 1 WHEN 'disabled' THEN 2 ELSE 3 END")
                ->orderBy('name'))
            ->recordActions([
                ViewAction::make()
                    ->button()
                    ->size(Size::Small)
                    ->color('gray'),
                ActionGroup::make([
                    self::resendInvitationAction(),
                    self::correctPendingEmailAction(),
                    self::resendVerificationAction(),
                    self::sendRecoveryLinkAction(),
                    self::editRoleAndDetailsAction(),
                    self::suspendRoleAction(),
                    self::restoreRoleAction(),
                    self::changeSignInEmailAction(),
                    self::reactivateAction(),
                    self::resetMfaAction(),
                    self::cancelInvitationAction(),
                    self::disableAction(),
                ])
                    ->label('Actions')
                    ->icon(Heroicon::OutlinedChevronDown)
                    ->iconPosition(IconPosition::After)
                    ->button()
                    ->size(Size::Small)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ])
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn ($livewire): string => filled($livewire->getTableSearch()) || count($livewire->getTable()->getFilterIndicators()) > 0
                ? 'No matching accounts'
                : 'No accounts in this view')
            ->emptyStateDescription(fn ($livewire): string => filled($livewire->getTableSearch()) || count($livewire->getTable()->getFilterIndicators()) > 0
                ? 'Clear the search or adjust the filters to see other accounts.'
                : 'Invited staff and registered learner accounts matching this queue appear here.')
            ->toolbarActions([
                self::assignRoleAction(),
                self::inviteStaffAction(),
            ]);
    }

    public static function assignRoleAction(): Action
    {
        return Action::make('assignRole')
            ->label('Assign role')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn ($livewire): bool => $livewire instanceof ListUsers
                && in_array($livewire->normalizedQueue(), ['all', 'multi-role'], true))
            ->modalHeading('Assign staff role to existing user')
            ->modalDescription('Grant one or more Staff roles directly to an active, email-verified Student or Staff account. Existing roles stay intact, a canonical Staff ID is assigned automatically if needed, and MFA enrollment is enforced on next Staff sign-in.')
            ->modalSubmitActionLabel('Assign roles')
            ->modalCancelActionLabel('Cancel')
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->schema([
                Select::make('user_id')
                    ->label('Existing account')
                    ->searchable()
                    ->placeholder('Search active Student or Staff by name, email, or ID')
                    ->searchPrompt('Type a name, email, Staff ID, or Student No.')
                    ->getSearchResultsUsing(fn (string $search): array => self::assignableUserOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::assignableUserOptionLabel($value))
                    ->required(),
                Select::make('roles')
                    ->label('Assigned staff roles')
                    ->options(User::staffRoleOptions())
                    ->multiple()
                    ->required()
                    ->helperText('Select one or more Staff workspaces to grant to this existing account.'),
                Textarea::make('reason')
                    ->label('Reason (optional)')
                    ->placeholder('Optional note on why Staff roles are being granted (minimum 10 characters if entered).')
                    ->rows(2)
                    ->maxLength(500),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Assigned automatically by']),
            ])
            ->action(function (array $data, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                $target = User::query()->find((int) ($data['user_id'] ?? 0));

                if (! $target instanceof User) {
                    Notification::make()
                        ->title('Role assignment failed')
                        ->body('Select an existing active account before continuing.')
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->grantStaffRolesToExistingUser(
                            $target,
                            (array) ($data['roles'] ?? []),
                            $actor,
                            filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                        );
                    },
                    failureTitle: 'Role assignment blocked',
                    fieldMap: ['target' => 'user_id'],
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Staff role assigned')
                    ->body('The selected Staff roles were granted while preserving existing account roles.')
                    ->success()
                    ->send();
            });
    }

    public static function inviteStaffAction(): Action
    {
        return Action::make('inviteStaff')
            ->label('Invite staff')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->size(Size::Small)
            ->modalHeading('Invite a staff member')
            ->modalDescription('TALA emails an activation link so this staff member sets their own password and MFA.')
            ->modalSubmitActionLabel('Send staff invitation')
            ->modalCancelActionLabel('Cancel')
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->schema([
                TextInput::make('email')
                    ->label('Institutional email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->helperText('Existing verified accounts with this email are reused safely.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('first_name')
                        ->label('First name')
                        ->required()
                        ->maxLength(100),
                    TextInput::make('last_name')
                        ->label('Last name')
                        ->required()
                        ->maxLength(100),
                ]),
                Select::make('roles')
                    ->label('Assigned staff roles')
                    ->options(User::staffRoleOptions())
                    ->multiple()
                    ->required()
                    ->helperText('Select one or more workspaces this staff member is approved to access.'),
            ])
            ->action(function (array $data, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $data): void {
                        app(StaffInvitationService::class)->invite($actor, $data);
                    },
                    failureTitle: 'Invitation could not be sent',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Staff invitation sent')
                    ->body('The invitation is recorded and emailed. If the address had a typo, open Actions and choose Correct email & resend.')
                    ->success()
                    ->send();
            });
    }

    public static function resendInvitationAction(): Action
    {
        return Action::make('resendInvitation')
            ->label('Resend invitation')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('primary')
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Resend staff invitation')
            ->modalDescription('This will invalidate the prior activation link and send a new link to the recorded staff email. The account, assigned roles, and invitation history stay unchanged if delivery fails; resend again or contact the account owner after checking the recorded state.')
            ->modalSubmitActionLabel('Invalidate and resend')
            ->modalCancelActionLabel('Cancel')
            ->modalContent(fn (?User $record, $livewire): ?View => self::targetContextView(
                $record,
                $livewire,
                'Invalidates the prior activation link and emails a fresh activation link to this pending account.',
            ))
            ->visible(fn (?User $record, $livewire): bool => self::resolveUserRecord($record, $livewire)?->status === User::StatusInvitationPending)
            ->action(function (?User $record, $livewire, Action $action): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    null,
                    static function () use ($actor, $target): void {
                        $invitation = $target->staffInvitations()->latest()->firstOrFail();
                        app(StaffInvitationService::class)->resend($invitation, $actor);
                    },
                    failureTitle: 'Invitation could not be resent',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()->title('Invitation resent')->success()->send();
            });
    }

    public static function correctPendingEmailAction(): Action
    {
        return Action::make('correctPendingEmail')
            ->label('Correct email & resend')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalWidth(Width::Large)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Correct pending invitation email')
            ->modalDescription('Update the sign-in email for this unactivated staff invitation, invalidate the prior activation link, and send a fresh link to the corrected address.')
            ->modalSubmitActionLabel('Update email and resend')
            ->modalCancelActionLabel('Cancel')
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User
                    && $target->status === User::StatusInvitationPending
                    && $target->password === null
                    && $target->last_successful_sign_in_at === null;
            })
            ->fillForm(fn (?User $record, $livewire): array => [
                'new_email' => self::resolveUserRecord($record, $livewire)?->email,
            ])
            ->schema([
                self::targetContextSchemaView('Updates the sign-in email for this unactivated invitation and emails a fresh link.'),
                TextInput::make('new_email')
                    ->label('Corrected institutional email')
                    ->email()
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(StaffInvitationService::class)->correctPendingEmailAndResend(
                            $target,
                            (string) $data['new_email'],
                            $actor,
                        );
                    },
                    failureTitle: 'Invitation email could not be updated',
                    fieldMap: ['email' => 'new_email'],
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Invitation email updated and resent')
                    ->body('The prior activation link was invalidated and a new link was emailed to the corrected address.')
                    ->success()
                    ->send();
            });
    }

    public static function cancelInvitationAction(): Action
    {
        return Action::make('cancelInvitation')
            ->label('Cancel invitation')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Cancel pending staff invitation')
            ->modalDescription('Cancelling removes this never-activated pending invitation and its placeholder account so the email can be invited cleanly later. An audit entry is preserved. Cancel this dialog to leave the pending invitation active.')
            ->modalSubmitActionLabel('Cancel invitation')
            ->modalCancelActionLabel('Keep invitation')
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User
                    && $target->status === User::StatusInvitationPending
                    && $target->password === null
                    && $target->last_successful_sign_in_at === null;
            })
            ->schema([
                self::targetContextSchemaView('Removes this pending invitation and placeholder account while preserving an audit entry.'),
                Textarea::make('reason')
                    ->label('Reason (optional)')
                    ->placeholder('e.g., Entered wrong email address or invitation no longer needed')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(StaffInvitationService::class)->cancelPendingInvitation(
                            $target,
                            $actor,
                            filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                        );
                    },
                    failureTitle: 'Invitation could not be cancelled',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Pending invitation cancelled')
                    ->body('The unactivated invitation and placeholder account were removed and logged.')
                    ->success()
                    ->send();
            });
    }

    public static function resendVerificationAction(): Action
    {
        return Action::make('resendVerification')
            ->label('Resend verification')
            ->icon(Heroicon::OutlinedEnvelopeOpen)
            ->color('primary')
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Resend email verification')
            ->modalDescription('Send a fresh verification email to this account’s recorded address. Assigned roles and account status stay unchanged until the account owner completes verification.')
            ->modalSubmitActionLabel('Send verification email')
            ->modalCancelActionLabel('Cancel')
            ->modalContent(fn (?User $record, $livewire): ?View => self::targetContextView(
                $record,
                $livewire,
                'Sends a fresh email verification link without changing roles or account status.',
            ))
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User
                    && $target->email_verified_at === null
                    && ! in_array($target->status, [User::StatusInvitationPending, User::StatusDisabled], true);
            })
            ->action(function (?User $record, $livewire): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);
                $target->sendEmailVerificationNotification();
                Notification::make()
                    ->title('Verification email sent')
                    ->body('A fresh verification link was emailed to the recorded address.')
                    ->success()
                    ->send();
            });
    }

    public static function sendRecoveryLinkAction(): Action
    {
        return Action::make('sendRecoveryLink')
            ->label('Send password reset link')
            ->icon(Heroicon::OutlinedKey)
            ->color('gray')
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Send password reset link')
            ->modalDescription('Send a password reset email to the recorded sign-in address. This does not change the password, roles, or account state; the account owner completes recovery from the valid link or requests another link if it expires.')
            ->modalSubmitActionLabel('Send password reset link')
            ->modalCancelActionLabel('Cancel')
            ->modalContent(fn (?User $record, $livewire): ?View => self::targetContextView(
                $record,
                $livewire,
                'Sends a password reset email without changing current credentials, roles, or account state.',
            ))
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User
                    && $target->password !== null
                    && $target->status !== User::StatusDisabled
                    && $target->canAuthenticate();
            })
            ->action(function (?User $record, $livewire, Action $action): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                if ($target->password === null || $target->status === User::StatusDisabled || ! $target->canAuthenticate()) {
                    Notification::make()
                        ->title('Password reset link unavailable')
                        ->body('A password reset link cannot be sent for this account in its current state.')
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $status = app(DispatchPasswordRecovery::class)->sendViaBroker(
                    ['email' => $target->email],
                    expectedUser: $target,
                );

                if ($status === Password::RESET_THROTTLED) {
                    Notification::make()
                        ->title('Please wait before requesting another link')
                        ->body('A password reset link was recently requested for this account. Wait a moment before trying again.')
                        ->danger()
                        ->send();

                    return;
                }

                if ($status !== Password::RESET_LINK_SENT) {
                    Notification::make()
                        ->title('Password reset link could not be sent')
                        ->body('No recovery email was dispatched. Check the account status and email settings.')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()->title('Password reset link sent')->success()->send();
            });
    }

    public static function changeSignInEmailAction(): Action
    {
        return Action::make('changeSignInEmail')
            ->label('Change sign-in email')
            ->icon(Heroicon::OutlinedAtSymbol)
            ->color('gray')
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User
                    && ! $target->isStaffCapable()
                    && $target->status !== User::StatusInvitationPending;
            })
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Change sign-in email')
            ->modalDescription('Send a verification link to confirm a new sign-in email for this account. The current verified email remains active and receives a security alert until the new address is verified. Cancel or let the link expire to keep the current address.')
            ->modalSubmitActionLabel('Send verification link')
            ->modalCancelActionLabel('Cancel')
            ->schema([
                self::targetContextSchemaView('Current verified email stays active and receives a security alert until the new address is verified.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('new_email')
                        ->label('New sign-in email')
                        ->email()
                        ->required()
                        ->maxLength(255),
                    TextInput::make('current_password')
                        ->label('Your current password')
                        ->password()
                        ->revealable()
                        ->autocomplete('current-password')
                        ->currentPassword()
                        ->required(),
                ]),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why this sign-in email replacement is being requested (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for this change.',
                        'min' => 'Enter at least 10 characters explaining why this change is needed.',
                    ])
                    ->rows(3)
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->requestEmailChange(
                            $actor,
                            $target,
                            (string) $data['new_email'],
                            (string) $data['current_password'],
                            (string) $data['reason'],
                        );
                    },
                    failureTitle: 'Email change request blocked',
                    fieldMap: ['email' => 'new_email'],
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Email verification sent')
                    ->body('The current sign-in email remains active until the new address is verified.')
                    ->success()
                    ->send();
            });
    }

    public static function editRoleAndDetailsAction(): Action
    {
        return Action::make('editRoleAndDetails')
            ->label('Manage roles')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                if (! $target instanceof User) {
                    return false;
                }

                if ($target->isStaffCapable()) {
                    return true;
                }

                return $target->hasAssignedRole('student')
                    && $target->status === User::StatusActive
                    && $target->email_verified_at !== null;
            })
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Manage roles')
            ->modalDescription('Update assigned Staff workspaces, Staff ID, or request a sign-in email change under recorded approval. If you enter a new email, the current verified email remains active until the new address is verified. Learner roles, linked records, and access history stay intact; cancel to preserve the current Staff access.')
            ->modalSubmitActionLabel('Save changes')
            ->modalCancelActionLabel('Cancel')
            ->fillForm(function (?User $record, $livewire): array {
                $target = self::resolveUserRecord($record, $livewire);

                return [
                    'roles' => $target?->roles()->whereIn('name', User::staffRoleNames())->pluck('name')->all() ?? [],
                    'staff_identifier' => $target?->staffAccessProfile?->staff_identifier,
                    'new_email' => null,
                    'current_password' => null,
                    'authority' => null,
                ];
            })
            ->schema([
                self::targetContextSchemaView('Updates Staff workspaces, Staff ID, or requests a verified sign-in email change.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    Select::make('roles')
                        ->label('Assigned staff roles')
                        ->options(User::staffRoleOptions())
                        ->multiple()
                        ->required(function (?User $record, $livewire): bool {
                            $target = self::resolveUserRecord($record, $livewire);

                            if (! $target instanceof User || ! $target->isStaffCapable()) {
                                return true;
                            }

                            return ! $target->hasAnyAssignedRole(['applicant', 'student']);
                        })
                        ->disabled(function (?User $record, $livewire): bool {
                            $target = self::resolveUserRecord($record, $livewire);
                            $actor = auth()->user();

                            return $actor instanceof User && $target instanceof User && $actor->is($target);
                        })
                        ->dehydrated()
                        ->helperText(function (?User $record, $livewire): ?string {
                            $target = self::resolveUserRecord($record, $livewire);
                            $actor = auth()->user();

                            if ($actor instanceof User && $target instanceof User && $actor->is($target)) {
                                return 'You cannot change your own staff roles.';
                            }

                            if ($target instanceof User && ! $target->isStaffCapable()) {
                                return 'Grants one or more Staff workspaces while keeping this Student role intact.';
                            }

                            if ($target instanceof User && $target->hasAnyAssignedRole(['applicant', 'student'])) {
                                return 'Replaces this account’s current Staff workspaces. Clear all Staff roles to return this account to learner-only access.';
                            }

                            return 'Replaces this account’s current Staff workspaces.';
                        }),
                    TextInput::make('staff_identifier')
                        ->label('Staff ID')
                        ->placeholder('System-managed STF-YYYY-NNNN')
                        ->maxLength(100)
                        ->visible(fn (?User $record, $livewire): bool => (bool) self::resolveUserRecord($record, $livewire)?->isStaffCapable()),
                ]),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('new_email')
                        ->label('New sign-in email (optional)')
                        ->email()
                        ->maxLength(255)
                        ->helperText('Leave blank to keep the current email. A verification link is sent before the address changes.'),
                    TextInput::make('current_password')
                        ->label('Your current password')
                        ->password()
                        ->revealable()
                        ->autocomplete('current-password')
                        ->currentPassword(fn (Get $get): bool => filled($get('new_email')))
                        ->required(fn (Get $get): bool => filled($get('new_email')))
                        ->helperText('Required only when requesting a new sign-in email.'),
                ]),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why these account details or roles are changing (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for this change.',
                        'min' => 'Enter at least 10 characters explaining why this change is needed.',
                    ])
                    ->rows(3)
                    ->columnSpanFull(),
                Section::make('Optional reference')
                    ->description('Add a ticket or directive note only if needed.')
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->schema([
                        TextInput::make('authority')
                            ->label('Reference (optional)')
                            ->hiddenLabel()
                            ->placeholder('Optional memo, ticket, or approval note')
                            ->maxLength(255),
                    ])
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $service = app(UserAccessService::class);
                $wasStaffCapable = $target->isStaffCapable();
                $currentRoles = $target->roles()
                    ->whereIn('name', User::staffRoleNames())
                    ->pluck('name')
                    ->sort()
                    ->values()
                    ->all();
                $requestedRoles = collect($data['roles'] ?? [])
                    ->filter(static fn (mixed $role): bool => is_string($role) && trim($role) !== '')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                $rolesChanged = ! $actor->is($target) && $requestedRoles !== $currentRoles;

                $currentStaffId = filled($target->staffAccessProfile?->staff_identifier)
                    ? trim((string) $target->staffAccessProfile->staff_identifier)
                    : null;
                $requestedStaffId = filled($data['staff_identifier'] ?? null)
                    ? Str::squish((string) $data['staff_identifier'])
                    : null;
                $staffIdChanged = $wasStaffCapable && $requestedStaffId !== $currentStaffId;

                $requestedEmail = filled($data['new_email'] ?? null)
                    ? Str::lower(trim((string) $data['new_email']))
                    : null;
                $emailChanged = $requestedEmail !== null && $requestedEmail !== Str::lower((string) $target->email);

                if (! $rolesChanged && ! $staffIdChanged && ! $emailChanged) {
                    Notification::make()
                        ->title('No changes to save')
                        ->body('Roles, Staff ID, and sign-in email are unchanged.')
                        ->send();

                    return;
                }

                $reason = (string) $data['reason'];
                $authority = filled($data['authority'] ?? null) ? trim((string) $data['authority']) : null;

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($service, $actor, $target, $wasStaffCapable, $rolesChanged, $requestedRoles, $staffIdChanged, $requestedStaffId, $emailChanged, $requestedEmail, $data, $reason, $authority): void {
                        if ($rolesChanged) {
                            if ($wasStaffCapable) {
                                $service->changeStaffRoles(
                                    $actor,
                                    $target,
                                    $requestedRoles,
                                    $reason,
                                    $authority,
                                );
                            } else {
                                $service->grantStaffRolesToExistingUser(
                                    $target,
                                    $requestedRoles,
                                    $actor,
                                    $reason,
                                    $authority,
                                );
                            }
                        }

                        if ($staffIdChanged) {
                            $service->updateStaffIdentifier(
                                $actor,
                                $target,
                                $requestedStaffId,
                                $reason,
                                $authority,
                            );
                        }

                        if ($emailChanged) {
                            $service->requestEmailChange(
                                $actor,
                                $target,
                                $requestedEmail,
                                (string) ($data['current_password'] ?? ''),
                                $reason,
                                $authority,
                            );
                        }
                    },
                    failureTitle: 'Staff details could not be updated',
                    fieldMap: ['email' => 'new_email', 'target' => 'roles'],
                );

                if (! $succeeded) {
                    return;
                }

                $summary = array_values(array_filter([
                    $rolesChanged ? ($requestedRoles === [] ? 'Staff roles removed; learner access preserved.' : 'Staff roles updated.') : null,
                    $staffIdChanged ? 'Staff ID updated.' : null,
                    $emailChanged ? 'Email verification requested; the current sign-in email stays active until verified.' : null,
                ]));

                Notification::make()
                    ->title('Staff details updated')
                    ->body(implode(' ', $summary))
                    ->success()
                    ->send();
            });
    }

    public static function suspendRoleAction(): Action
    {
        return Action::make('suspendRole')
            ->label('Suspend role')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('warning'))
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Suspend role')
            ->modalDescription('Temporarily suspend workspace access for one assigned role without removing the role or blocking this account\'s other active workspaces.')
            ->modalSubmitActionLabel('Suspend role')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (?User $record, $livewire): bool => self::suspendableRoleOptions(self::resolveUserRecord($record, $livewire), auth()->user()) !== [])
            ->fillForm(function (?User $record, $livewire): array {
                $options = self::suspendableRoleOptions(self::resolveUserRecord($record, $livewire), auth()->user());

                return [
                    'role' => count($options) === 1 ? array_key_first($options) : null,
                ];
            })
            ->schema([
                self::targetContextSchemaView('Suspends only the selected role while keeping all other assigned roles, records, and active workspaces intact.'),
                Select::make('role')
                    ->label('Role to suspend')
                    ->options(fn (?User $record, $livewire): array => self::suspendableRoleOptions(self::resolveUserRecord($record, $livewire), auth()->user()))
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why access for this role is being suspended (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for suspending this role.',
                        'min' => 'Enter at least 10 characters explaining why this role is being suspended.',
                    ])
                    ->rows(3)
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->suspendRole(
                            $target,
                            (string) ($data['role'] ?? ''),
                            (string) ($data['reason'] ?? ''),
                            $actor,
                        );
                    },
                    failureTitle: 'Role suspension blocked',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Role suspended')
                    ->body('Access to the selected workspace was suspended while other active roles remain intact.')
                    ->success()
                    ->send();
            });
    }

    public static function restoreRoleAction(): Action
    {
        return Action::make('restoreRole')
            ->label('Restore role')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Restore suspended role')
            ->modalDescription('Lift the suspension on a previously suspended role so this account can access that workspace again.')
            ->modalSubmitActionLabel('Restore role')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (?User $record, $livewire): bool => self::restorableRoleOptions(self::resolveUserRecord($record, $livewire)) !== [])
            ->fillForm(function (?User $record, $livewire): array {
                $options = self::restorableRoleOptions(self::resolveUserRecord($record, $livewire));

                return [
                    'role' => count($options) === 1 ? array_key_first($options) : null,
                ];
            })
            ->schema([
                self::targetContextSchemaView('Restores workspace access for the selected suspended role.'),
                Select::make('role')
                    ->label('Suspended role to restore')
                    ->options(fn (?User $record, $livewire): array => self::restorableRoleOptions(self::resolveUserRecord($record, $livewire)))
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason (optional)')
                    ->placeholder('Optional note explaining why this role is being restored (minimum 10 characters if entered).')
                    ->rows(2)
                    ->maxLength(500)
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->restoreRole(
                            $target,
                            (string) ($data['role'] ?? ''),
                            $actor,
                            filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                        );
                    },
                    failureTitle: 'Role restoration blocked',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('Role restored')
                    ->body('The selected role suspension was lifted and workspace access restored.')
                    ->success()
                    ->send();
            });
    }

    public static function resetMfaAction(): Action
    {
        return Action::make('resetMfa')
            ->label('Reset MFA')
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->color('danger')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);

                return $target instanceof User && $target->isStaffCapable() && filled($target->two_factor_secret);
            })
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->modalHeading('Reset staff MFA')
            ->modalDescription('Confirm the approved external identity check is complete before proceeding. Resetting ends active sessions, invalidates the current authenticator and recovery codes, and requires staff MFA re-enrollment at next sign-in. Cancel to preserve the current factor.')
            ->modalSubmitActionLabel('Reset MFA and end sessions')
            ->modalCancelActionLabel('Cancel')
            ->schema([
                self::targetContextSchemaView('Ends all active sessions, invalidates existing authenticator and recovery codes, and requires MFA re-enrollment.'),
                TextInput::make('current_password')
                    ->label('Your current password')
                    ->password()
                    ->revealable()
                    ->autocomplete('current-password')
                    ->currentPassword()
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why Staff MFA is being reset (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for resetting MFA.',
                        'min' => 'Enter at least 10 characters explaining why MFA is being reset.',
                    ])
                    ->rows(3),
                SchemaView::make('filament.components.auto-attribution-strip'),
            ])
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(StaffMfaService::class)->reset(
                            $actor,
                            $target,
                            (string) ($data['current_password'] ?? ''),
                            (string) ($data['reason'] ?? ''),
                        );
                    },
                    failureTitle: 'MFA reset blocked',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()
                    ->title('MFA reset; re-enrollment required')
                    ->body('Active sessions were ended and the prior authenticator and recovery codes were invalidated.')
                    ->success()
                    ->send();

                if ($actor->is($target)) {
                    Filament::auth()->logout();

                    if (request()->hasSession()) {
                        request()->session()->invalidate();
                        request()->session()->regenerateToken();
                    }

                    $action->successRedirectUrl(Filament::getLoginUrl());
                }
            });
    }

    public static function disableAction(): Action
    {
        return Action::make('disable')
            ->label('Disable account')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->schema([
                self::targetContextSchemaView('Immediately ends active sessions and blocks sign-in across every workspace while preserving roles and records.'),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why this account is being disabled (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for disabling this account.',
                        'min' => 'Enter at least 10 characters explaining why this account is being disabled.',
                    ])
                    ->rows(3)
                    ->columnSpanFull(),
                Section::make('Optional reference')
                    ->description('Add a ticket or directive note only if needed.')
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->schema([
                        TextInput::make('authority')
                            ->label('Reference (optional)')
                            ->hiddenLabel()
                            ->placeholder('Optional memo, ticket, or approval note')
                            ->maxLength(255),
                    ])
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->requiresConfirmation()
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalHeading('Disable account')
            ->modalDescription('Disabling immediately ends active sessions and blocks every authorized workspace while preserving roles, linked records, and access history. An authorized reactivation is the recovery path. Cancel to leave the account active.')
            ->modalSubmitActionLabel('Disable account and end sessions')
            ->modalCancelActionLabel('Cancel')
            ->visible(function (?User $record, $livewire): bool {
                $target = self::resolveUserRecord($record, $livewire);
                $actor = auth()->user();

                return $target instanceof User
                    && $target->status !== User::StatusDisabled
                    && ! ($actor instanceof User && $actor->is($target));
            })
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->disable(
                            $actor,
                            $target,
                            (string) $data['reason'],
                            filled($data['authority'] ?? null) ? (string) $data['authority'] : null,
                        );
                    },
                    failureTitle: 'Account could not be disabled',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()->title('Account disabled')->success()->send();
            });
    }

    public static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Reactivate account')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->extraModalWindowAttributes(['class' => 'tala-user-access-modal'], merge: true)
            ->schema([
                self::targetContextSchemaView('Restores sign-in with preserved roles and linked records. Staff MFA and session rules still apply.'),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('State why this account is being reactivated (minimum 10 characters).')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->validationMessages([
                        'required' => 'Enter a brief reason for reactivating this account.',
                        'min' => 'Enter at least 10 characters explaining why this account is being reactivated.',
                    ])
                    ->rows(3)
                    ->columnSpanFull(),
                Section::make('Optional reference')
                    ->description('Add a ticket or directive note only if needed.')
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->schema([
                        TextInput::make('authority')
                            ->label('Reference (optional)')
                            ->hiddenLabel()
                            ->placeholder('Optional memo, ticket, or approval note')
                            ->maxLength(255),
                    ])
                    ->columnSpanFull(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->columnSpanFull(),
            ])
            ->requiresConfirmation()
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalHeading('Reactivate account')
            ->modalDescription('Reactivation restores sign-in through the account\'s preserved roles and linked records without broadening access. Staff MFA and session rules still apply. You can disable again through the recorded process if approval is withdrawn.')
            ->modalSubmitActionLabel('Reactivate account')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (?User $record, $livewire): bool => self::resolveUserRecord($record, $livewire)?->status === User::StatusDisabled)
            ->action(function (array $data, ?User $record, $livewire, Action $action, ?Schema $schema = null): void {
                $actor = auth()->user();
                $target = self::resolveUserRecord($record, $livewire);
                abort_unless($actor instanceof User && $target instanceof User, 403);

                $succeeded = self::runAccessAction(
                    $action,
                    $schema,
                    static function () use ($actor, $target, $data): void {
                        app(UserAccessService::class)->reactivate(
                            $actor,
                            $target,
                            (string) $data['reason'],
                            filled($data['authority'] ?? null) ? (string) $data['authority'] : null,
                        );
                    },
                    failureTitle: 'Account could not be reactivated',
                );

                if (! $succeeded) {
                    return;
                }

                Notification::make()->title('Account reactivated')->success()->send();
            });
    }

    private static function targetContextSchemaView(?string $consequenceSummary = null): SchemaView
    {
        return SchemaView::make('filament.admin.users.action-target-context')
            ->viewData(fn (?User $record, $livewire): array => self::targetContextData($record, $livewire, $consequenceSummary));
    }

    private static function targetContextView(?User $record, mixed $livewire, ?string $consequenceSummary = null): ?View
    {
        $data = self::targetContextData($record, $livewire, $consequenceSummary);

        if (! $data['target'] instanceof User) {
            return null;
        }

        return view('filament.admin.users.action-target-context', $data);
    }

    /**
     * @return array{
     *     target: ?User,
     *     displayName: string,
     *     initials: string,
     *     email: string,
     *     identityPill: ?string,
     *     statusLabel: string,
     *     statusColor: string,
     *     showMfaBadge: bool,
     *     mfaLabel: string,
     *     mfaColor: string,
     *     roles: list<array{label: string, color: string, icon: ?string}>,
     *     consequenceSummary: ?string,
     * }
     */
    private static function targetContextData(?User $record, mixed $livewire, ?string $consequenceSummary = null): array
    {
        $target = self::resolveUserRecord($record, $livewire);

        if (! $target instanceof User) {
            return [
                'target' => null,
                'displayName' => '',
                'initials' => '',
                'email' => '',
                'identityPill' => null,
                'statusLabel' => '',
                'statusColor' => 'gray',
                'showMfaBadge' => false,
                'mfaLabel' => '',
                'mfaColor' => 'gray',
                'roles' => [],
                'consequenceSummary' => $consequenceSummary,
            ];
        }

        $target->loadMissing([
            'roles',
            'activeRoleSuspensions',
            'staffAccessProfile',
            'studentProfile',
            'currentAdmissionApplication',
        ]);

        $identity = self::institutionalIdentity($target);

        $roles = $target->roles
            ->pluck('name')
            ->values()
            ->map(function (string $role) use ($target): array {
                $suspended = $target->isRoleSuspended($role);

                return [
                    'label' => $suspended ? self::roleLabel($role).' (Suspended)' : self::roleLabel($role),
                    'color' => $suspended ? 'gray' : self::roleColor($role),
                    'icon' => self::roleIcon($role),
                ];
            })
            ->all();

        return [
            'target' => $target,
            'displayName' => self::displayName($target),
            'initials' => self::initials($target),
            'email' => (string) $target->email,
            'identityPill' => $identity['value'] !== null ? $identity['pill'] : null,
            'statusLabel' => User::statusLabel($target->status),
            'statusColor' => User::statusColor($target->status),
            'showMfaBadge' => $target->isStaffCapable(),
            'mfaLabel' => self::mfaStatusLabel($target),
            'mfaColor' => self::mfaStatusColor($target),
            'roles' => $roles,
            'consequenceSummary' => $consequenceSummary,
        ];
    }

    /**
     * Execute a user-access service call and translate ValidationException / AuthorizationException
     * onto the live mounted action fields or a danger notification instead of failing silently.
     *
     * @param  array<string, string>  $fieldMap
     */
    private static function runAccessAction(
        Action $action,
        ?Schema $schema,
        callable $operation,
        string $failureTitle = 'Action could not be completed',
        array $fieldMap = [],
    ): bool {
        try {
            $operation();

            return true;
        } catch (AuthorizationException $exception) {
            Notification::make()
                ->title($failureTitle)
                ->body(filled($exception->getMessage()) ? $exception->getMessage() : 'You are not authorized to perform this action.')
                ->danger()
                ->send();

            $action->halt();

            return false;
        } catch (ValidationException $exception) {
            $statePath = $schema?->getStatePath() ?? "mountedActions.{$action->getNestingIndex()}.data";
            $visibleFields = $schema !== null ? array_keys($schema->getFlatFields(withHidden: false)) : [];

            $mappedErrors = [];
            $unmappedMessages = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetField = $fieldMap[$key] ?? $key;

                if (in_array($targetField, $visibleFields, true)) {
                    $mappedErrors["{$statePath}.{$targetField}"] = $messages;
                } else {
                    foreach ($messages as $message) {
                        $unmappedMessages[] = $message;
                    }
                }
            }

            if ($unmappedMessages !== []) {
                Notification::make()
                    ->title($failureTitle)
                    ->body($unmappedMessages[0])
                    ->danger()
                    ->send();
            }

            if ($mappedErrors !== []) {
                throw ValidationException::withMessages($mappedErrors);
            }

            if ($unmappedMessages === []) {
                Notification::make()
                    ->title($failureTitle)
                    ->body('Please review your entries and try again.')
                    ->danger()
                    ->send();
            }

            $action->halt();

            return false;
        }
    }

    private static function resolveUserRecord(?User $record, mixed $livewire): ?User
    {
        if ($record instanceof User) {
            return $record;
        }

        if (is_object($livewire) && method_exists($livewire, 'getRecord')) {
            $resolved = $livewire->getRecord();

            return $resolved instanceof User ? $resolved : null;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private static function assignableUserOptions(string $search): array
    {
        $needle = trim($search);
        $actorId = auth()->id();

        return User::query()
            ->with(['roles', 'staffAccessProfile', 'studentProfile', 'currentAdmissionApplication'])
            ->where('status', User::StatusActive)
            ->whereNotNull('email_verified_at')
            ->when(is_int($actorId) || is_string($actorId), fn (Builder $query): Builder => $query->whereKeyNot($actorId))
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->whereIn('name', ['student', ...User::staffRoleNames()]))
            ->when($needle !== '', function (Builder $query) use ($needle): void {
                $query->where(function (Builder $identity) use ($needle): void {
                    $identity->where('name', 'like', '%'.$needle.'%')
                        ->orWhere('email', 'like', '%'.$needle.'%')
                        ->orWhereHas('staffAccessProfile', fn (Builder $profile): Builder => $profile->where('staff_identifier', 'like', '%'.$needle.'%'))
                        ->orWhereHas('studentProfile', fn (Builder $student): Builder => $student->where('student_number', 'like', '%'.$needle.'%'));
                });
            })
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->mapWithKeys(fn (User $user): array => [(int) $user->getKey() => self::formatAssignableUserLabel($user)])
            ->all();
    }

    private static function assignableUserOptionLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $user = User::query()
            ->with(['roles', 'staffAccessProfile', 'studentProfile', 'currentAdmissionApplication'])
            ->find((int) $value);

        return $user instanceof User ? self::formatAssignableUserLabel($user) : null;
    }

    private static function formatAssignableUserLabel(User $user): string
    {
        $identity = self::institutionalIdentity($user);

        return $identity['value'] !== null
            ? sprintf('%s (%s) · %s', self::displayName($user), $user->email, $identity['pill'])
            : sprintf('%s (%s)', self::displayName($user), $user->email);
    }

    /**
     * @return array<string, string>
     */
    private static function suspendableRoleOptions(?User $target, mixed $actor): array
    {
        if (! $target instanceof User || $target->status === User::StatusDisabled) {
            return [];
        }

        $target->loadMissing(['roles', 'activeRoleSuspensions']);

        $options = [];

        foreach ($target->activeAssignedRoleNames() as $role) {
            if ($actor instanceof User && $actor->is($target) && $role === User::StaffRoleSystemSuperAdmin) {
                continue;
            }

            $options[$role] = self::roleLabel($role);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function restorableRoleOptions(?User $target): array
    {
        if (! $target instanceof User) {
            return [];
        }

        $target->loadMissing(['roles', 'activeRoleSuspensions']);

        $assigned = $target->roles->pluck('name')->all();
        $options = [];

        foreach ($target->suspendedRoleNames() as $role) {
            if (in_array($role, $assigned, true)) {
                $options[$role] = self::roleLabel($role);
            }
        }

        return $options;
    }
}
