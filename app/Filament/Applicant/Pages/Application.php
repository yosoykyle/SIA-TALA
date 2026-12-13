<?php

namespace App\Filament\Applicant\Pages;

use App\Actions\Admissions\AdmissionEvidenceService;
use App\Actions\Admissions\DiscardAdmissionApplication;
use App\Actions\Admissions\ResolveAdmissionEntryCycle;
use App\Actions\Admissions\ResolveAdmissionRequirementSet;
use App\Actions\Admissions\SaveAdmissionApplication;
use App\Actions\Admissions\SubmitAdmissionApplication;
use App\Actions\Applicants\ApplicantEntryGate;
use App\Actions\Applicants\ApplicantEntryReadinessService;
use App\Filament\Components\ResumableWizard;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApplicationCorrectionRequest;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\DocumentEvidence;
use App\Models\PreliminaryEvidenceReview;
use App\Models\Program;
use App\Models\PsgcLocation;
use App\Models\Term;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Support\AdmissionEvidenceViewer;
use App\Support\SafeUserNotification;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/** @property Schema $form */
class Application extends Page
{
    use RestrictsFileUploadsToSchemaComponents;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Application';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.applicant.pages.application';

    /** @var array<string, mixed> | null */
    public ?array $data = [];

    #[Url(as: 'application')]
    public ?int $sourceApplicationId = null;

    #[Url(as: 'program')]
    public ?int $entryProgramId = null;

    #[Url(as: 'new')]
    public bool $startNewApplication = false;

    #[Locked]
    public ?int $mountedSubmissionVersionId = null;

    #[Locked]
    public bool $savingDraft = false;

    #[Locked]
    public string $saveStatus = 'saved';

    #[Locked]
    public string $saveStatusMessage = 'Saved progress restored.';

    private bool $applicationResolved = false;

    private ?AdmissionApplication $resolvedApplication = null;

    private bool $submissionCommitted = false;

    private ?bool $submittedEditAllowed = null;

    private ?string $submissionOperationId = null;

    public function mount(): void
    {
        if ($this->sourceApplicationId !== null) {
            $source = AdmissionApplication::query()->canonical()
                ->whereBelongsTo($this->applicationOwner(), 'user')
                ->findOrFail($this->sourceApplicationId);
            if (! in_array($source->application_state, [AdmissionApplication::StateDraft, AdmissionApplication::StateActionNeeded], true) && ! $source->allowsSubmittedEdit()) {
                $url = $this->nonDraftRedirectUrl($source);
                $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

                return;
            }
        }

        $this->entryProgramId ??= session('public_entry.program_id');

        // One application per account and Admission Cycle (#94): never open a blank form beside an existing one.
        $owner = $this->applicationOwner();
        // Only for an Applicant opening their own form; assisted staff entry keeps its own eligibility rules.
        if ($this->sourceApplicationId === null && $owner instanceof User && $owner->is($this->actingUser())) {
            $existing = app(ApplicantEntryGate::class)->openCycleApplication($owner);
            if ($existing instanceof AdmissionApplication) {
                if (in_array($existing->application_state, [AdmissionApplication::StateDraft, AdmissionApplication::StateActionNeeded], true)
                    && app(AdmissionDeadlineStatus::class)->for($existing)['status'] !== AdmissionDeadlineStatus::Closed) {
                    $this->sourceApplicationId = $existing->id;
                } elseif (! (self::isTerminalApplication($existing) && static::openCycleWithoutApplication($owner) instanceof AdmissionCycle)) {
                    $url = $this->nonDraftRedirectUrl($existing);
                    $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

                    return;
                }
            }
        }

        $application = $this->currentApplication();
        $this->mountedSubmissionVersionId = $application?->current_submission_version_id;
        $this->saveStatus = $application instanceof AdmissionApplication ? 'saved' : 'not-saved';
        $this->saveStatusMessage = $application instanceof AdmissionApplication
            ? 'Saved progress restored.'
            : 'Draft has not been saved yet.';
        if ($this->isStudentTypeCorrection()) {
            $this->saveStatusMessage = 'Requested correction loaded. Changes stay on this page until you resubmit.';
        }
        $this->form->fill($application instanceof AdmissionApplication
            ? $this->applicationState($application)
            : $this->initialState());
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasRole('applicant');
    }

    public static function getNavigationUrl(): string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return static::getUrl(panel: 'applicant');
        }

        $query = AdmissionApplication::query()->canonical()->with('admissionCycle')->where('user_id', $user->id);
        $sourceId = request()->integer('application');
        $openCycleApplication = self::latestOpenCycleApplication($user);

        if ($sourceId > 0) {
            $sourceApplication = (clone $query)->find($sourceId);
            if ($sourceApplication instanceof AdmissionApplication && self::applicationIsEditable($sourceApplication)) {
                return static::getUrl(['application' => $sourceApplication->id], panel: 'applicant');
            }

            $application = $openCycleApplication instanceof AdmissionApplication && ! self::isTerminalApplication($openCycleApplication)
                ? $openCycleApplication
                : ($sourceApplication ?? $query->latest('updated_at')->latest('id')->first());
        } else {
            $application = $openCycleApplication instanceof AdmissionApplication && ! self::isTerminalApplication($openCycleApplication)
                ? $openCycleApplication
                : $query->latest('updated_at')->latest('id')->first();
        }

        if (! $application instanceof AdmissionApplication) {
            return static::getUrl(panel: 'applicant');
        }

        if (self::isTerminalApplication($application) && static::openCycleWithoutApplication($user) instanceof AdmissionCycle) {
            return static::getUrl(['new' => 1], panel: 'applicant');
        }

        return self::applicationIsEditable($application)
            ? static::getUrl(['application' => $application->id], panel: 'applicant')
            : ($application->current_submission_version_id !== null
                ? SubmissionReceipt::getUrl(['application' => $application->id, 'version' => $application->current_submission_version_id], panel: 'applicant')
                : Dashboard::getUrl(panel: 'applicant'));
    }

    /** @return Builder<AdmissionCycle> */
    public static function openAdmissionCyclesQuery(): Builder
    {
        return AdmissionCycle::query()
            ->where('state', AdmissionCycle::StatePublished)
            ->where('opens_at', '<=', now())
            ->where('closes_at', '>', now())
            ->where(fn (Builder $period): Builder => $period->whereNull('period_ends_at')->orWhere('period_ends_at', '>', now()))
            ->whereHas('term', fn (Builder $term): Builder => $term
                ->whereIn('state', [Term::StateDraft, Term::StateActive])
                ->whereHas('academicYear', fn (Builder $academicYear): Builder => $academicYear
                    ->where('is_operational', true)
                    ->whereNotIn('state', [AcademicYear::StateClosed, AcademicYear::StateArchived])));
    }

    public static function openCycleWithoutApplication(User $user): ?AdmissionCycle
    {
        return static::openAdmissionCyclesQuery()
            ->whereDoesntHave('applications', fn (Builder $query): Builder => $query->canonical()->where('user_id', $user->id))
            ->orderBy('closes_at')
            ->first();
    }

    private static function latestOpenCycleApplication(User $user): ?AdmissionApplication
    {
        return AdmissionApplication::query()
            ->canonical()
            ->with('admissionCycle')
            ->where('user_id', $user->id)
            ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                ->where('state', AdmissionCycle::StatePublished)
                ->where('opens_at', '<=', now())
                ->where('closes_at', '>', now())
                ->where(fn (Builder $period): Builder => $period->whereNull('period_ends_at')->orWhere('period_ends_at', '>', now())))
            ->orderByRaw('case when application_state in (?, ?) then 0 else 1 end', [
                AdmissionApplication::StateDraft,
                AdmissionApplication::StateActionNeeded,
            ])
            ->orderByRaw('case when application_state in (?, ?) then 1 else 0 end', [
                AdmissionApplication::StateNotAdmitted,
                AdmissionApplication::StateWithdrawn,
            ])
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }

    private static function isTerminalApplication(AdmissionApplication $application): bool
    {
        if (in_array($application->application_state, [
            AdmissionApplication::StateNotAdmitted,
            AdmissionApplication::StateWithdrawn,
        ], true)) {
            return true;
        }

        $deadline = app(AdmissionDeadlineStatus::class)->for($application);

        return in_array($deadline['status'], [
            AdmissionDeadlineStatus::Closed,
            AdmissionDeadlineStatus::Expired,
        ], true);
    }

    private static function applicationIsEditable(AdmissionApplication $application): bool
    {
        return (in_array($application->application_state, [
            AdmissionApplication::StateDraft,
            AdmissionApplication::StateActionNeeded,
        ], true) && app(AdmissionDeadlineStatus::class)->for($application)['status'] !== AdmissionDeadlineStatus::Closed)
            || $application->allowsSubmittedEdit();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('saveAndExit')
                ->label('Save and exit')
                ->icon(Heroicon::OutlinedArrowRightOnRectangle)
                ->button()
                ->color('gray')
                ->extraAttributes(['data-application-options' => true])
                ->visible(fn (): bool => $this->showsSaveAndExitAction() && ! $this->requiresCompleteSubmission())
                ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                ->action(function (): void {
                    $this->saveAndExit();
                }),
            Action::make('discardDraft')
                ->modalSubmitActionLabel('Discard draft')
                ->label('Discard draft')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->outlined()
                ->size(Size::Small)
                ->requiresConfirmation()
                ->modalWidth(Width::Large)
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->modalDescription('Only this unsubmitted draft and its temporary uploads will be removed. Submitted history is never deleted.')
                ->visible(function (): bool {
                    $application = $this->currentApplication();

                    return $application instanceof AdmissionApplication
                        && $application->application_state === AdmissionApplication::StateDraft
                        && $application->current_submission_version_id === null;
                })
                ->action(function (): void {
                    $application = $this->currentApplication();
                    $applicant = $this->applicationOwner();
                    $actor = $this->actingUser();
                    abort_unless($application instanceof AdmissionApplication
                        && $applicant instanceof User
                        && $actor instanceof User, 404);

                    app(DiscardAdmissionApplication::class)->execute($application, $applicant, $actor);
                    if ($actor->is($applicant)) {
                        session()->forget('public_entry.program_id');
                    }
                    $this->dispatch('draft-saved');
                    Notification::make()->title('Draft discarded')->success()->send();
                    $url = $this->afterDiscardUrl();
                    $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
                }),
        ];
    }

    /** A heading that says what this visit is for (#94): start, change, fix or just look. */
    public function getTitle(): string
    {
        return match (true) {
            $this->preparesDraftForApplicant() => 'Prepare a draft application',
            $this->isCorrectionMode() => 'Fix your application',
            $this->isSubmittedEdit() => 'Change your application',
            $this->isReadOnlyDraftInspection() => 'Your saved draft',
            default => 'Your application',
        };
    }

    public function getBreadcrumbs(): array
    {
        return [Dashboard::getUrl(['application' => $this->sourceApplicationId ?? $this->currentApplication()?->id]) => 'Application status', 'Application form'];
    }

    public function form(Schema $schema): Schema
    {
        $schema
            ->components([
                ...$this->assistanceComponents(),
                Hidden::make('requirement_set_id'),
                ResumableWizard::make([
                    Step::make('Program and type')
                        ->afterValidation(fn () => $this->saveBeforeContinuing())
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                        ->description(fn (): string => $this->stepDescription(1))
                        ->icon(Heroicon::OutlinedAcademicCap)
                        ->schema([
                            Section::make(fn (): string => $this->isStudentTypeCorrection() ? 'Confirm the requested Student type' : "Let's get your application started.")
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->schema([
                                    Hidden::make('admission_cycle_id'),
                                    Radio::make('application_path')
                                        ->label('Student type')
                                        ->options(AdmissionCycle::studentTypeOptions())
                                        ->extraAttributes(['class' => 'tala-choice-options tala-choice-options--cards'])
                                        ->descriptions([
                                            AdmissionApplication::PathFirstYear => 'Applying to college for the first time.',
                                            AdmissionApplication::PathTransferee => 'Previously attended another college and applying to transfer here.',
                                        ])
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, Get $get): void {
                                            if ($this->fieldIsEditable('credential_basis')) {
                                                $set('credential_basis', $get('application_path') === AdmissionApplication::PathTransferee
                                                    ? AdmissionApplication::CredentialTransfer : null);
                                            }
                                            if ($get('application_path') !== AdmissionApplication::PathTransferee
                                                && $get('lrn_availability') === 'NotIssued'
                                                && $this->fieldIsEditable('lrn_availability')) {
                                                $set('lrn_availability', null);
                                                $set('lrn_not_issued', false);
                                            }
                                            $this->resolveEntryContext($set, $get);
                                            $this->refreshRequirementState(
                                                $set,
                                                (int) $get('admission_cycle_id'),
                                                (string) $get('application_path'),
                                            );
                                        })
                                        ->disabled(fn (): bool => $this->isStudentTypeCorrection() || ! $this->fieldIsEditable('application_path'))
                                        ->dehydrated(fn (): bool => $this->isStudentTypeCorrection() || $this->fieldIsEditable('application_path'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                    Select::make('program_id')
                                        ->label('Program')
                                        ->options(fn (Get $get): array => $this->programOptions(
                                            (int) $get('admission_cycle_id'),
                                            (string) $get('application_path'),
                                        ))
                                        ->searchable()
                                        ->live()
                                        ->afterStateUpdated(fn (Set $set, Get $get) => $this->resolveEntryContext($set, $get))
                                        ->preload()
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('program_id'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                ])
                                ->columns(1)
                                ->columnSpanFull(),
                        ]),
                    Step::make('Identity and contact')
                        ->afterValidation(fn () => $this->saveBeforeContinuing())
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                        ->description(fn (): string => $this->stepDescription(2))
                        ->icon(Heroicon::OutlinedIdentification)
                        ->schema([
                            Section::make('Personal information')
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->schema([
                                    TextInput::make('first_name')->label('First name')->autocomplete('given-name')->disabled(fn (): bool => ! $this->fieldIsEditable('first_name'))->required(fn (): bool => ! $this->savingDraft)->maxLength(100),
                                    TextInput::make('last_name')->label('Last name')->autocomplete('family-name')->disabled(fn (): bool => ! $this->fieldIsEditable('last_name'))->required(fn (): bool => ! $this->savingDraft)->maxLength(100),
                                    TextInput::make('middle_name')->label('Middle name (optional)')->autocomplete('additional-name')->disabled(fn (): bool => ! $this->fieldIsEditable('middle_name'))->maxLength(100),
                                    TextInput::make('extension_name')->label('Suffix (optional)')->autocomplete('honorific-suffix')->placeholder('e.g. Jr., III')->disabled(fn (): bool => ! $this->fieldIsEditable('extension_name'))->maxLength(30),
                                    DatePicker::make('birth_date')->label('Birth date')
                                        ->native()->maxDate(now('Asia/Manila'))->live()
                                        ->extraInputAttributes(['autocomplete' => 'bday'])
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('birth_date'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                    Select::make('citizenship_country_code')->label('Citizenship')
                                        ->options(['PH' => 'Philippines', 'ZZ' => 'Foreign or another citizenship'])
                                        ->helperText(fn (): HtmlString => $this->contactSupportLink('Other citizenship?'))
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('citizenship_country_code'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                ])
                                ->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
                            Section::make('Contact and address')
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->schema([
                                    TextInput::make('email')->label('Email address (verified)')->email()->autocomplete('email')->disabled()->dehydrated(),
                                    TextInput::make('phone')->label('Mobile number')->tel()->autocomplete('tel')->placeholder('09171234567')->regex('/^09\\d{9}$/')
                                        ->validationMessages(['regex' => 'Enter an 11-digit Philippine mobile number beginning with 09.'])
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('phone'))->required(fn (): bool => ! $this->savingDraft)->maxLength(11),
                                    ...$this->addressAreaFields(),
                                    TextInput::make('current_postal_code')->label('Postal code (optional)')->autocomplete('postal-code')->placeholder('e.g. 4023')->inputMode('numeric')->regex('/^\\d{4}$/')->maxLength(4)
                                        ->validationMessages(['regex' => 'Enter exactly four digits, including any leading zeroes.'])
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('current_postal_code')),
                                    TextInput::make('current_street_address')->label('House/unit and street (optional)')->autocomplete('street-address')->placeholder('e.g. 123 Mabini St., Phase 2')->maxLength(160)->disabled(fn (): bool => ! $this->fieldIsEditable('current_street_address'))->columnSpanFull(),
                                ])
                                ->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
                            Section::make('Parent, guardian or emergency contact')
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->description(fn (Get $get): string => $this->isMinor($get('birth_date'))
                                    ? 'You are under 18. Complete all three fields for a parent or guardian.'
                                    : 'Optional for adults. If you add an emergency contact, complete all three fields.')
                                ->schema([
                                    TextInput::make('guardian_full_name')
                                        ->label(fn (Get $get): string => $this->isMinor($get('birth_date'))
                                            ? 'Parent or guardian full name'
                                            : 'Emergency contact name (optional)')
                                        ->placeholder('e.g. Maria Santos')
                                        ->live(onBlur: true)
                                        ->rules([
                                            fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                                if (AdmissionApplication::guardianNameMatchesApplicant(
                                                    is_string($value) ? $value : null,
                                                    $get('first_name'),
                                                    $get('middle_name'),
                                                    $get('last_name'),
                                                    $get('extension_name'),
                                                )) {
                                                    $fail(AdmissionApplication::GuardianIsApplicantMessage);
                                                }
                                            },
                                        ])
                                        ->afterStateUpdated(fn (TextInput $component, ?string $state) => $this->revalidateFieldOnBlur($component, $state))
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('guardian_full_name'))
                                        ->required(fn (Get $get): bool => $this->guardianContactIsRequired($get))
                                        ->maxLength(160)
                                        ->columnSpanFull(),
                                    TextInput::make('guardian_relationship')
                                        ->label(fn (Get $get): string => $this->isMinor($get('birth_date'))
                                            ? 'Relationship'
                                            : 'Relationship (optional)')
                                        ->placeholder('e.g. Mother, Father, Spouse')
                                        ->live(onBlur: true)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('guardian_relationship'))
                                        ->required(fn (Get $get): bool => $this->guardianContactIsRequired($get))
                                        ->minLength(1)
                                        ->maxLength(60),
                                    TextInput::make('guardian_mobile')
                                        ->label(fn (Get $get): string => $this->isMinor($get('birth_date'))
                                            ? 'Parent or guardian mobile'
                                            : 'Emergency contact mobile (optional)')
                                        ->placeholder('09171234567')
                                        ->tel()
                                        ->live(onBlur: true)
                                        ->regex('/^09\d{9}$/')
                                        ->validationMessages(['regex' => 'Enter an 11-digit Philippine mobile number beginning with 09.'])
                                        ->afterStateUpdated(fn (TextInput $component, ?string $state) => $this->revalidateFieldOnBlur($component, $state))
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('guardian_mobile'))
                                        ->required(fn (Get $get): bool => $this->guardianContactIsRequired($get))
                                        ->maxLength(11),
                                ])
                                ->columns(['default' => 1, 'md' => 2])
                                ->columnSpanFull(),
                            Section::make('Optional identity details')
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->schema([
                                    Checkbox::make('optional_identity_consent')
                                        ->label('I agree to the use of my optional sex and civil-status details for identity-record comparison')
                                        ->live()
                                        ->afterStateUpdatedJs(<<<'JS'
                                            if (! $state) {
                                                $set('gender', null);
                                                $set('civil_status', null);
                                            }
                                            JS)
                                        ->afterStateUpdated(function (Set $set, ?bool $state): void {
                                            if ($state !== true) {
                                                $set('gender', null);
                                                $set('civil_status', null);
                                                $application = $this->currentApplication();
                                                if ($application?->application_state === AdmissionApplication::StateDraft && $this->draftWorkIsAvailable()) {
                                                    try {
                                                        $saved = $this->saveApplication(['admission_cycle_id' => $application->admission_cycle_id, 'optional_identity_consent' => false]);
                                                        $this->resolvedApplication = $saved->refresh()->load(['correctionRequests.items', 'evidenceVersions']);
                                                        $this->applicationResolved = true;
                                                        $this->saveStatus = 'saved';
                                                        $this->saveStatusMessage = 'Optional identity details were cleared from this Draft.';
                                                        $this->dispatch('draft-saved');
                                                    } catch (ValidationException $exception) {
                                                        $this->showValidationErrors($exception);
                                                        $this->saveStatus = 'failed';
                                                        $this->saveStatusMessage = $this->firstValidationProblem($exception);
                                                        SafeUserNotification::sendValidationError(body: $this->saveStatusMessage);
                                                    }
                                                }
                                            }
                                        })->columnSpanFull(),
                                    Select::make('gender')->label('Sex (optional)')
                                        ->options(fn (Get $get): array => $this->optionsKeepingRecordedValue(AdmissionApplication::SexChoices, $get('gender')))
                                        ->placeholder('Select sex')
                                        ->visible(fn (Get $get): bool => $get('optional_identity_consent') === true)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('gender')),
                                    Select::make('civil_status')->label('Civil status (optional)')
                                        ->options(fn (Get $get): array => $this->optionsKeepingRecordedValue(AdmissionApplication::CivilStatusChoices, $get('civil_status')))
                                        ->placeholder('Select civil status')
                                        ->visible(fn (Get $get): bool => $get('optional_identity_consent') === true)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('civil_status')),
                                ])
                                ->visible(fn (): bool => $this->actingUser()?->id === $this->applicationOwner()?->id
                                    && ($this->fieldIsEditable('gender') || $this->fieldIsEditable('civil_status')))
                                ->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
                        ]),
                    Step::make('Education')
                        ->afterValidation(fn () => $this->saveBeforeContinuing())
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                        ->description(fn (): string => $this->stepDescription(3))
                        ->icon(Heroicon::OutlinedBuildingLibrary)
                        ->schema([
                            Section::make('Previous school and qualification')
                                ->extraAttributes(['class' => 'tala-form-card'])
                                ->schema([
                                    Select::make('credential_basis')
                                        ->label('Admission qualification')
                                        ->helperText('Choose the qualification supporting your application for first-time college entry.')
                                        ->live()
                                        ->hidden(fn (Get $get): bool => $get('application_path') === AdmissionApplication::PathTransferee)
                                        ->dehydratedWhenHidden()
                                        ->options(fn (Get $get): array => $this->credentialBasisOptions((string) $get('application_path')))
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('credential_basis'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                    TextEntry::make('transfer_admission_qualification')
                                        ->label('Admission qualification')
                                        ->state(AdmissionApplication::admissionQualificationOptions(AdmissionApplication::PathTransferee)[AdmissionApplication::CredentialTransfer])
                                        ->helperText('Transfer credentials are documents from your previous college supporting your transfer application.')
                                        ->visible(fn (Get $get): bool => $get('application_path') === AdmissionApplication::PathTransferee),
                                    Select::make('prior_school_country_code')
                                        ->label('Previous school country')
                                        ->options([
                                            'PH' => 'Philippines',
                                            'ZZ' => 'Outside the supported Philippine Applicant path',
                                        ])
                                        ->helperText(fn (): HtmlString => $this->contactSupportLink('School or qualification not listed?'))
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('prior_school_country_code'))
                                        ->required(fn (): bool => ! $this->savingDraft),
                                    TextInput::make('prior_school_name')
                                        ->label(fn (Get $get): string => $this->isAlsOrPeptQualification($get)
                                            ? 'Learning center or school'
                                            : ($get('application_path') === AdmissionApplication::PathTransferee ? 'Previous college or school attended' : 'Previous school attended'))
                                        ->helperText(fn (Get $get): string => $this->isAlsOrPeptQualification($get)
                                            ? 'Enter your ALS Community Learning Center, testing center, or last school attended.'
                                            : 'Enter the official name of your previous school.')
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('prior_school_name'))
                                        ->required(fn (): bool => ! $this->savingDraft)
                                        ->maxLength(160),
                                    TextInput::make('prior_school_completion_year')
                                        ->label(fn (Get $get): string => $get('application_path') === AdmissionApplication::PathTransferee
                                            ? 'Graduation year (optional)'
                                            : ($this->isAlsOrPeptQualification($get) ? 'Completion or certification year' : 'Graduation year'))
                                        ->placeholder('e.g. '.now('Asia/Manila')->year)
                                        ->inputMode('numeric')->extraInputAttributes(['maxlength' => 4])
                                        ->rules(['integer', 'regex:/^\\d{4}$/', 'max:'.now('Asia/Manila')->year])
                                        ->validationMessages([
                                            'integer' => 'Enter a four-digit graduation year.',
                                            'regex' => 'Enter a four-digit graduation year.',
                                            'max' => 'Graduation year cannot be later than '.now('Asia/Manila')->year.'.',
                                        ])
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('prior_school_completion_year'))
                                        ->required(fn (Get $get): bool => ! $this->savingDraft && $get('application_path') !== AdmissionApplication::PathTransferee),
                                    TextInput::make('prior_school_address')
                                        ->label('School location/address (optional)')->maxLength(160)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('prior_school_address'))
                                        ->columnSpanFull(),
                                    Hidden::make('lrn_availability')
                                        ->dehydrateStateUsing(fn (Get $get, ?string $state): ?string => filled($get('lrn')) ? 'Provided' : $state)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('lrn_availability') && ! $this->fieldIsEditable('lrn'))
                                        ->dehydrated(fn (): bool => $this->fieldIsEditable('lrn_availability') || $this->fieldIsEditable('lrn')),
                                    TextInput::make('lrn')->label('Learner Reference Number (LRN)')->inputMode('numeric')
                                        ->placeholder('12 digits, e.g. 109876543210')
                                        ->helperText(fn (Get $get): string => $this->isAlsOrPeptQualification($get)
                                            ? '12 digits, including leading zeroes. Check your ALS Certificate of Rating, PEPT result, or DepEd learner record.'
                                            : '12 digits, including leading zeroes. Check your Form 137/138, SHS records, or ALS/PEPT certificate.')
                                        ->regex('/^\\d{12}$/')->maxLength(12)
                                        ->validationMessages(['regex' => 'Enter exactly 12 digits, including leading zeroes.', 'required' => 'Enter your 12-digit LRN.'])
                                        ->live(onBlur: true)
                                        ->afterStateUpdated(fn (Set $set, ?string $state) => filled($state) ? $set('lrn_availability', 'Provided') : null)
                                        ->required(fn (Get $get): bool => ! $this->savingDraft
                                            && ($get('lrn_availability') === 'Provided'
                                                || ($this->currentApplication()?->current_submission_version_id === null && $get('lrn_availability') !== 'NotIssued')))
                                        ->hidden(fn (Get $get): bool => $get('application_path') === AdmissionApplication::PathTransferee
                                            && $get('lrn_availability') === 'NotIssued')
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('lrn')),
                                    TextInput::make('prior_college_identifier')
                                        ->label('Previous college ID (optional)')
                                        ->helperText('Student number or ID from your previous college, if you have it.')
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('prior_college_identifier'))
                                        ->maxLength(64)
                                        ->visible(fn (Get $get): bool => $get('application_path') === AdmissionApplication::PathTransferee),
                                    Checkbox::make('lrn_not_issued')
                                        ->label('I was never issued an LRN')
                                        ->helperText('LRNs were issued starting 2012. If you finished high school before then, the Registrar will confirm your identity another way.')
                                        ->dehydrated(false)
                                        ->live()
                                        ->afterStateHydrated(fn (Checkbox $component, Get $get) => $component->state($get('lrn_availability') === 'NotIssued'))
                                        ->afterStateUpdated(function (Set $set, ?bool $state): void {
                                            $set('lrn', null);
                                            $set('lrn_availability', $state ? 'NotIssued' : null);
                                        })
                                        ->visible(fn (Get $get): bool => $get('application_path') === AdmissionApplication::PathTransferee)
                                        ->disabled(fn (): bool => ! $this->fieldIsEditable('lrn') && ! $this->fieldIsEditable('lrn_availability'))
                                        ->columnSpanFull(),
                                ])
                                ->columns(['default' => 1, 'md' => 2])
                                ->columnSpanFull(),
                        ]),
                    Step::make('Review copies')
                        ->afterValidation(fn () => $this->saveBeforeContinuing())
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                        ->description(fn (): string => $this->stepDescription(4))
                        ->icon(Heroicon::OutlinedPaperClip)
                        ->schema(fn (Get $get): array => [
                            Section::make('Upload review copies')
                                ->contained(false)
                                ->extraAttributes(['class' => 'tala-evidence-list'])
                                ->description(fn (): ?string => $this->isCorrectionMode()
                                    ? 'Review the marked copies and replace those requested by the Registrar. Other submitted copies stay unchanged.'
                                    : null)
                                ->schema([
                                    Section::make()
                                        ->extraAttributes(['class' => 'tala-privacy-acknowledgement'])
                                        ->schema([
                                            Checkbox::make('privacy_acknowledged')
                                                ->label(new HtmlString('I acknowledge the current <a class="underline" href="'.e(app(ApplicantEntryReadinessService::class)->officialReferences()['privacy']).'" data-tala-open-auth-modal="privacy" aria-haspopup="dialog" aria-controls="tala-auth-privacy-dialog">Privacy Notice</a> for this application.'))
                                                ->helperText('Required before you continue. The school uses these details and private copies to review your application and check your identity records.')
                                                ->live()->accepted(fn (): bool => ! $this->savingDraft)->required(fn (): bool => ! $this->savingDraft),
                                        ]),
                                    ...$this->evidenceFields(
                                        (int) $get('admission_cycle_id'),
                                        (string) $get('application_path'),
                                    )])
                                ->columns(1)
                                ->columnSpanFull(),
                        ]),
                    Step::make($this->preparesDraftForApplicant() ? 'Review draft' : 'Review and submit')
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable())
                        ->description(fn (): string => $this->stepDescription(5))
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->schema([
                            Section::make($this->preparesDraftForApplicant() ? 'Check the Applicant draft' : 'Here is what you are sending')
                                ->contained(false)
                                ->description(fn (): ?string => $this->preparesDraftForApplicant()
                                    ? 'Check the answers and copies, then save the draft. The Applicant reviews the declarations and submits from their own account.'
                                    : ($this->isCorrectionMode() || $this->isSubmittedEdit()
                                    ? null
                                    : 'Check everything once more, then confirm it is accurate. You get your application number as soon as you submit.'))
                                ->extraAttributes(['class' => 'tala-review-summary'])
                                ->schema([
                                    SchemaView::make('filament.applicant.components.application-review')
                                        ->viewData(fn (Get $get): array => $this->reviewSummary($get))
                                        ->columnSpanFull(),
                                    Section::make('Declaration')
                                        ->icon(Heroicon::OutlinedCheckBadge)
                                        ->compact()
                                        ->visible(fn (): bool => ! $this->preparesDraftForApplicant())
                                        ->extraAttributes(['class' => 'tala-review-card tala-review-card--declaration'])
                                        ->columnSpanFull()
                                        ->schema([
                                            Checkbox::make('accuracy_declared')
                                                ->extraFieldWrapperAttributes(['class' => 'tala-review-declaration'])
                                                ->label('I declare that the submitted information and preliminary evidence are accurate to the best of my knowledge.')
                                                ->accepted(fn (): bool => ! $this->savingDraft)
                                                ->required(fn (): bool => ! $this->savingDraft),
                                        ]),
                                ])
                                ->columns(1)
                                ->columnSpanFull(),
                        ]),
                ])
                    ->contained(false)
                    ->visible(fn (): bool => $this->isWizardVisible())
                    ->nextAction(fn (Action $action): Action => $action->labeledFrom(null)->label($this->isReadOnlyDraftInspection() || $this->requiresCompleteSubmission() ? 'Continue' : 'Save and continue')->icon($this->isReadOnlyDraftInspection() || $this->requiresCompleteSubmission() ? Heroicon::OutlinedArrowRight : Heroicon::OutlinedDocumentCheck)->color('primary'))
                    ->previousAction(fn (Action $action): Action => $action->labeledFrom(null)->label('Previous step')->icon(Heroicon::OutlinedArrowLeft)->button()->color('gray')->outlined())
                    ->skippable(fn (): bool => $this->isReadOnlyDraftInspection())
                    ->startOnStep(fn (): int => $this->resumeStep())
                    ->reachedStep(fn (): int => $this->resumeStep())
                    ->submitAction(($this->preparesDraftForApplicant() ? $this->draftWorkIsAvailable() : $this->submissionIsAvailable())
                        ? view('filament.applicant.components.application-submit-action', [
                            'formSubmitAction' => $this->preparesDraftForApplicant() ? 'saveDraft' : 'submitApplication',
                        ])
                        : null)
                    ->columnSpanFull(),
            ])
            ->statePath('data');

        return $schema;
    }

    protected function getViewData(): array
    {
        if ($this->isCorrectionMode()) {
            $fieldKeys = $this->activeCorrectionRequest()?->items
                ->where('scope_type', ApplicationCorrectionItem::ScopeField)->pluck('scope_key')->all() ?? [];
            $evidenceIds = $this->editableEvidenceRequirementIds();

            foreach ($this->form->getFlatComponents(withHidden: true) as $component) {
                if (! $component instanceof Field) {
                    continue;
                }

                // Address dropdowns stand in for the saved name fields a correction names.
                $name = match ($component->getName()) {
                    'address_province_code' => 'current_province',
                    'address_city_code' => 'current_city_municipality',
                    'address_barangay_code' => 'current_barangay',
                    default => $component->getName(),
                };
                if (in_array($name, $fieldKeys, true)
                    || (str_starts_with($name, 'evidence.') && in_array((int) substr($name, 9), $evidenceIds, true))) {
                    $component->hint($name === 'application_path' && $this->isStudentTypeCorrection() ? 'Requested type' : 'Correction requested')
                        ->hintColor('warning')
                        ->extraFieldWrapperAttributes(['data-correction-requested' => true], merge: true);
                }
            }
        }

        return [
            ...parent::getViewData(),
            'formSubmitAction' => $this->preparesDraftForApplicant() ? 'saveDraft' : 'submitApplication',
            'exitUrl' => $this->afterSaveAndExitUrl(),
            'exitLocation' => $this->failureRecoveryLocation(),
            'assistanceUnavailableReason' => null,
        ];
    }

    public function isWizardVisible(): bool
    {
        return true;
    }

    protected function isReadOnlyDraftInspection(): bool
    {
        return $this->actingUser()?->id === $this->applicationOwner()?->id
            && $this->currentApplication()?->application_state === AdmissionApplication::StateDraft
            && ! $this->draftWorkIsAvailable();
    }

    public function failureRecoveryLocation(): string
    {
        return 'Home';
    }

    /** A locked application opens what was submitted (the receipt), the same destination as the Application form link (#94). */
    protected function nonDraftRedirectUrl(AdmissionApplication $source): string
    {
        return $source->current_submission_version_id !== null
            ? SubmissionReceipt::getUrl(['application' => $source->id, 'version' => $source->current_submission_version_id], panel: 'applicant')
            : Dashboard::getUrl(['application' => $source->id], panel: 'applicant');
    }

    public function saveDraft(): void
    {
        if ($this->persistDraft()) {
            $url = static::getUrl($this->continuationUrlParameters());
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        }
    }

    public function saveAndExit(): void
    {
        if ($this->persistDraft()) {
            $url = $this->afterSaveAndExitUrl();
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        }
    }

    /**
     * The Applicant form keeps "Save and continue" as its single save action;
     * the leave-confirmation modal still offers saving before exit.
     */
    protected function showsSaveAndExitAction(): bool
    {
        return false;
    }

    /**
     * Clears a stale error once a live-on-blur field changes, and re-checks it
     * only when filled so an emptied field waits for the next save.
     */
    protected function revalidateFieldOnBlur(Field $component, mixed $state): void
    {
        $this->resetErrorBag($component->getStatePath());

        if (filled($state)) {
            $messages = [];
            $component->dehydrateValidationMessages($messages);

            $this->validateOnly($component->getStatePath(), messages: $messages);
        }
    }

    protected function saveBeforeContinuing(): void
    {
        if ($this->requiresCompleteSubmission()) {
            $this->saveStatusMessage = 'Changes remain on this page. Review all answers and submit the complete update.';

            return;
        }
        if (! $this->persistDraft()) {
            throw new Halt;
        }
    }

    protected function persistDraft(): bool
    {
        if ($this->isStudentTypeCorrection()) {
            $this->saveStatusMessage = 'The named type correction remains on this page. Review and submit its complete answers and copies together.';

            return false;
        }
        if ($this->isSubmittedEdit()) {
            $this->submitApplication();

            return false;
        }
        $this->savingDraft = true;
        $this->saveStatus = 'saving';
        $this->saveStatusMessage = 'Saving draft…';
        $factsSaved = false;

        try {
            if (! $this->draftWorkIsAvailable()) {
                throw ValidationException::withMessages([$this->currentApplication()?->application_state === AdmissionApplication::StateSubmitted ? 'application_state' : 'admission_cycle_id' => $this->currentApplication()?->application_state === AdmissionApplication::StateSubmitted
                    ? 'Registrar review started or your submitted application changed. Your current submission is unchanged. Keep entered work here, then open Home for the current instruction; only a named correction can reopen reviewed facts.'
                    : 'This application cycle is closed or cancelled. Inspect or discard the Draft, or contact the Registrar for an authorized extension.']);
            }
            $state = $this->form->getState();
            $submittedEdit = $this->isSubmittedEdit();
            $application = $this->saveApplication($state);
            $factsSaved = true;
            $this->sourceApplicationId = $application->id;
            $this->resolvedApplication = $application;
            $this->applicationResolved = true;
            if (! $submittedEdit) {
                $this->persistEvidence($application, (array) ($state['evidence'] ?? []));
            }
            $this->resolvedApplication = $application->refresh()->load(['correctionRequests.items', 'evidenceVersions']);
            $this->saveStatus = 'saved';
            $this->saveStatusMessage = ($this->isCorrectionMode() ? 'Correction progress saved at ' : 'Draft saved at ').now(config('app.display_timezone'))->format('g:i A').'.';
            $this->dispatch('draft-saved');

            return true;
        } catch (ValidationException $exception) {
            $this->showValidationErrors($exception);
            $this->saveStatus = 'failed';
            // Name the step and the reason: the failing field may sit on another step (e.g. a copy on Review copies).
            $problem = $this->firstValidationProblem($exception);
            $this->saveStatusMessage = ($factsSaved
                ? 'Your answers were saved, but a copy was not: '
                : 'Draft could not be saved: ').$problem.' Your entered work remains here.';
            SafeUserNotification::sendValidationError(body: $problem);
        } catch (Throwable $exception) {
            report($exception);
            $recoveryLocation = $this->failureRecoveryLocation();
            $this->saveStatus = 'failed';
            $this->saveStatusMessage = $factsSaved
                ? "Save incomplete. Some answers may have saved before a copy failed. Your entered work remains here; check {$recoveryLocation} before trying again."
                : "Draft could not be saved. Your entered work remains here; check {$recoveryLocation} before trying again.";
            Notification::make()
                ->title('Draft could not be saved')
                ->body($this->saveStatusMessage)
                ->danger()
                ->send();
        } finally {
            $this->savingDraft = false;
        }

        return false;
    }

    public function submitApplication(): void
    {
        $this->savingDraft = false;
        $this->submissionCommitted = false;
        $this->submissionOperationId = (string) Str::uuid();
        $application = null;

        try {
            if ($this->redirectToRecordedSubmission()) {
                return;
            }

            if (! $this->draftWorkIsAvailable()) {
                throw ValidationException::withMessages([$this->currentApplication()?->application_state === AdmissionApplication::StateSubmitted ? 'application_state' : 'admission_cycle_id' => $this->currentApplication()?->application_state === AdmissionApplication::StateSubmitted
                    ? 'Registrar review started or your submitted application changed. Your current submission is unchanged. Keep entered work here, then open Home for the current instruction; only a named correction can reopen reviewed facts.'
                    : 'This application cycle is closed or cancelled. Inspect or discard the Draft, or contact the Registrar for an authorized extension.']);
            }
            $state = $this->form->getState();
            $submittedEdit = $this->requiresCompleteSubmission();
            $application = $this->saveApplication($state);
            $this->sourceApplicationId = $application->id;
            $this->submissionCommitted = $submittedEdit;
            if (! $submittedEdit) {
                $this->persistEvidence($application, (array) ($state['evidence'] ?? []));
            }
            $applicant = Auth::user();
            abort_unless($applicant instanceof User && $this->submissionIsAvailable(), 403);
            if (! $submittedEdit) {
                $application = app(SubmitAdmissionApplication::class)->execute(
                    $application,
                    $applicant,
                    filled($state['requirement_set_id'] ?? null)
                        ? (int) $state['requirement_set_id']
                        : null,
                    operationId: $this->submissionOperationId,
                );
                $this->submissionCommitted = true;
            }
            session()->forget('public_entry.program_id');
            Notification::make()
                ->title('Application submitted')
                ->body('Your Application reference and submission receipt are now available.')
                ->success()
                ->send();
            $this->dispatch('draft-saved');
            $url = SubmissionReceipt::getUrl(['application' => $application->id, 'version' => $application->current_submission_version_id]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        } catch (ValidationException $exception) {
            if ($this->redirectToRecordedSubmission()) {
                return;
            }

            $this->showValidationErrors($exception);
            $this->saveStatus = 'failed';
            $this->saveStatusMessage = $this->firstValidationProblem($exception);
            SafeUserNotification::sendValidationError(body: $this->saveStatusMessage);
        } catch (Throwable $exception) {
            report($exception);
            if ($this->redirectToRecordedSubmission(followUpFailed: true)) {
                return;
            }

            $this->saveStatus = 'failed';
            $this->saveStatusMessage = 'TALA could not submit your application. Your saved Draft and documents remain available; try again or contact the Registrar.';
            Notification::make()
                ->title('Application could not be submitted')
                ->body('TALA could not submit your application. Your last saved Draft and documents remain available; try again or contact the Registrar.')
                ->danger()
                ->send();
        }
    }

    private function redirectToRecordedSubmission(bool $followUpFailed = false): bool
    {
        $applicant = Auth::user();

        if (! $applicant instanceof User || $this->sourceApplicationId === null) {
            return false;
        }

        $submitted = AdmissionApplication::query()
            ->canonical()
            ->whereKey($this->sourceApplicationId)
            ->whereBelongsTo($applicant, 'user')
            ->whereNotNull('current_submission_version_id')
            ->first();

        if (! $submitted instanceof AdmissionApplication) {
            return false;
        }

        $ownSubmission = $this->submissionOperationId === null ? null : $submitted->events()
            ->where('actor_id', $applicant->id)->where('payload->operation_id', $this->submissionOperationId)
            ->latest('id')->first();
        if (! $this->submissionCommitted && $ownSubmission === null) {
            return false;
        }

        $this->resolvedApplication = $submitted->load(['correctionRequests.items', 'evidenceVersions']);
        $this->applicationResolved = true;
        $this->saveStatus = 'saved';
        $this->saveStatusMessage = $followUpFailed
            ? 'Your Application was submitted. A follow-up step could not finish. Open Home to check your submission and notification status.'
            : 'Your Application has been submitted. Open Home to check its current status.';
        $notification = Notification::make()->body($this->saveStatusMessage);
        if ($followUpFailed) {
            $notification->title('Application submitted; follow-up needs attention')->warning();
        } else {
            $notification->title('Application submission recorded')->success();
        }
        $notification->send();
        session()->forget('public_entry.program_id');
        $this->dispatch('draft-saved');
        $url = SubmissionReceipt::getUrl(['application' => $submitted->id, 'version' => $ownSubmission !== null ? $ownSubmission->source_id : $submitted->current_submission_version_id]);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

        return true;
    }

    public function currentApplication(): ?AdmissionApplication
    {
        if ($this->applicationResolved) {
            return $this->resolvedApplication;
        }

        $applicant = $this->applicationOwner();

        if (! $applicant instanceof User) {
            return null;
        }

        $this->applicationResolved = true;
        $this->resolvedApplication = AdmissionApplication::query()
            ->canonical()
            ->with(['admissionCycle', 'correctionRequests.items', 'evidenceVersions'])
            ->whereBelongsTo($applicant, 'user')
            ->when($this->sourceApplicationId !== null, fn (Builder $query): Builder => $query->whereKey($this->sourceApplicationId))
            ->when($this->sourceApplicationId === null && $this->entryProgramId !== null, fn (Builder $query): Builder => $query
                ->where('program_id', $this->entryProgramId)
                ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle->where('state', AdmissionCycle::StatePublished)
                    ->where('opens_at', '<=', now())->where('closes_at', '>', now())))
            ->when(
                $this->sourceApplicationId !== null,
                fn (Builder $query): Builder => $query->whereIn('application_state', [
                    AdmissionApplication::StateDraft,
                    AdmissionApplication::StateActionNeeded,
                    AdmissionApplication::StateSubmitted,
                ]),
                fn (Builder $query): Builder => $query->where(function (Builder $open): void {
                    $open->where(function (Builder $draft): void {
                        $draft->where('application_state', AdmissionApplication::StateDraft)
                            ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                                ->where('state', AdmissionCycle::StatePublished)
                                ->where('opens_at', '<=', now())
                                ->where('closes_at', '>', now())
                                ->where(fn (Builder $period): Builder => $period->whereNull('period_ends_at')->orWhere('period_ends_at', '>', now())));
                    })->orWhere(function (Builder $correction): void {
                        $correction->where('application_state', AdmissionApplication::StateActionNeeded)
                            ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                                ->where(fn (Builder $period): Builder => $period->whereNull('period_ends_at')->orWhere('period_ends_at', '>', now())));
                    });
                }),
            )
            ->latest('id')
            ->first();

        abort_if($this->sourceApplicationId !== null && $this->resolvedApplication === null, 404);

        return $this->resolvedApplication;
    }

    public function admissionsAreOpen(): bool
    {
        return static::openAdmissionCyclesQuery()
            ->when(($this->currentApplication() instanceof AdmissionApplication ? $this->currentApplication()->admission_cycle_id : ($this->data['admission_cycle_id'] ?? null)), fn (Builder $query, int $cycleId): Builder => $query->whereKey($cycleId))
            ->exists();
    }

    public function hasExistingDraft(): bool
    {
        return $this->currentApplication() instanceof AdmissionApplication;
    }

    protected function saveApplication(array $state): AdmissionApplication
    {
        $applicant = $this->applicationOwner();
        $actor = $this->actingUser();
        abort_unless($applicant instanceof User && $actor instanceof User, 403);
        $application = $this->currentApplication();
        $cycle = $application instanceof AdmissionApplication || $actor->id !== $applicant->id
            ? AdmissionCycle::query()->findOrFail($application instanceof AdmissionApplication ? $application->admission_cycle_id : (int) ($state['admission_cycle_id'] ?? 0))
            : app(ResolveAdmissionEntryCycle::class)->resolve((int) ($state['program_id'] ?? 0), (string) ($state['application_path'] ?? ''));
        $payload = collect($state)
            ->except([
                'evidence',
                'email',
                'requirement_set_id',
                'assistance_reason',
                'assistance_authority_reference',
                'assistance_evidence_reference',
            ])
            ->all();
        $assistance = $this->assistanceData();

        return app(SaveAdmissionApplication::class)->execute(
            $applicant,
            $cycle,
            $payload,
            $application,
            $actor->id === $applicant->id ? null : $actor,
            $assistance['reason'],
            $assistance['authority_reference'],
            $assistance['evidence_reference'],
            $this->requiresCompleteSubmission() ? array_filter((array) ($state['evidence'] ?? []), fn (mixed $file): bool => $file !== null && $file !== '') : [],
            $this->mountedSubmissionVersionId ?? 0,
            filled($state['requirement_set_id'] ?? null) ? (int) $state['requirement_set_id'] : null,
            $this->submissionOperationId,
            $this->isStudentTypeCorrection(),
        );
    }

    /** @param array<int|string, mixed> $evidence */
    protected function persistEvidence(AdmissionApplication $application, array $evidence): void
    {
        $actor = $this->actingUser();
        abort_unless($actor instanceof User, 403);

        foreach ($evidence as $requirementId => $file) {
            if ($file === null || $file === '') {
                continue;
            }
            if (! $file instanceof UploadedFile) {
                throw ValidationException::withMessages(["evidence.{$requirementId}" => 'Choose a new private copy, or keep the current saved upload. An existing file reference cannot attach another record’s copy.']);
            }

            $requirement = AdmissionRequirement::query()->findOrFail((int) $requirementId);
            $existing = $application->evidenceVersions()
                ->where('admission_requirement_id', $requirement->id)
                ->latest('id')
                ->first();

            if ($existing) {
                app(AdmissionEvidenceService::class)->replace($existing, $actor, $file);
            } else {
                app(AdmissionEvidenceService::class)->store($application, $requirement, $actor, $file);
            }

            $this->form->getComponentByStatePath("evidence.{$requirementId}")?->state(null);
        }
    }

    /** @return list<Section|Placeholder> */
    protected function evidenceFields(int $cycleId, string $path): array
    {
        if ($cycleId < 1 || ! in_array($path, [AdmissionApplication::PathFirstYear, AdmissionApplication::PathTransferee], true)) {
            return [
                Placeholder::make('choose_scope_first')
                    ->content('Choose a Program and Student type before adding requirements.'),
            ];
        }

        try {
            $set = $this->requirementSetForFormScope($cycleId, $path);
            $set->loadMissing('requirements');
        } catch (ValidationException) {
            $set = null;
        }

        if (! $set instanceof AdmissionRequirementSet) {
            return [
                Placeholder::make('requirements_unavailable')
                    ->content('The published Requirement Set is unavailable. Save no submission and ask the Registrar to correct the cycle.'),
            ];
        }

        $requirements = $set->requirements
            ->where('requires_preliminary_evidence', true)
            ->sortBy('display_order');

        if ($this->isCorrectionMode() && ! $this->isStudentTypeCorrection()) {
            $requirements = $requirements->whereIn('id', $this->editableEvidenceRequirementIds());
        }

        $fields = $requirements
            ->map(fn (AdmissionRequirement $requirement): Section => Section::make($requirement->label)
                ->icon(str_contains(strtolower($requirement->label), 'photo') ? Heroicon::OutlinedPhoto : Heroicon::OutlinedDocumentText)
                ->description(filled($requirement->applicant_instructions) ? $requirement->applicant_instructions : $requirement->purpose)
                ->compact()
                ->extraAttributes(['class' => 'tala-evidence-card'])
                ->schema([
                    TextEntry::make('retained_copy_'.$requirement->id)->label('Current copy')
                        ->badge()
                        ->color(function () use ($requirement): string {
                            $copy = $this->currentEvidence($requirement);
                            if ($copy === null) {
                                return 'gray';
                            }
                            if ($this->isStudentTypeCorrection()) {
                                return 'info';
                            }
                            $review = $copy->preliminaryReviews()->whereDoesntHave('successor')->first();

                            return match ($review?->result) {
                                PreliminaryEvidenceReview::ResultAccepted => 'success',
                                PreliminaryEvidenceReview::ResultActionNeeded => 'warning',
                                default => 'gray',
                            };
                        })
                        ->extraEntryWrapperAttributes(['class' => 'tala-evidence-status-row'])
                        ->state(function () use ($requirement): string {
                            $copy = $this->currentEvidence($requirement);
                            if ($copy !== null && $this->isStudentTypeCorrection()) {
                                return 'Retained private copy — Registrar will review against the updated type';
                            }
                            $review = $copy?->preliminaryReviews()->whereDoesntHave('successor')->first();

                            return $copy === null ? 'No copy saved yet'
                                : ($review === null ? 'Retained — awaiting Registrar review' : ($review->result === PreliminaryEvidenceReview::ResultAccepted ? 'Accepted' : ucfirst(str($review->result)->headline()->lower()->toString())));
                        }),
                    Actions::make([
                        AdmissionEvidenceViewer::configure(Action::make('viewCurrentCopy'.$requirement->id)->label('View current copy')->icon(Heroicon::OutlinedEye)
                            ->color('gray')->outlined()->size('sm')
                            ->extraAttributes(['aria-label' => 'View '.$requirement->label.' current private copy'])
                            ->visible(fn (): bool => AdmissionEvidenceViewer::canView($this->currentEvidence($requirement))),
                            fn (): ?DocumentEvidence => $this->currentEvidence($requirement)),
                        Action::make('downloadCurrentCopy'.$requirement->id)->label('Download')->icon(Heroicon::OutlinedArrowDownTray)
                            ->color('gray')->outlined()->size('sm')
                            ->extraAttributes(['aria-label' => 'Download '.$requirement->label.' current private copy'])
                            ->url(fn (): ?string => ($copy = $this->currentEvidence($requirement)) ? route('admissions.evidence.download', $copy) : null),
                    ])->visible(fn (): bool => $this->currentEvidence($requirement) !== null),
                    FileUpload::make("evidence.{$requirement->id}")
                        ->label(fn (): string => $this->hasEvidence($requirement) ? 'Replacement copy' : 'Upload copy')
                        ->hint(fn (): ?string => $this->isCorrectionMode() ? 'Correction requested' : ($this->hasEvidence($requirement) ? 'Keep the current copy, or choose a replacement.' : null))
                        ->hintColor(fn (): string => $this->isCorrectionMode() ? 'warning' : 'gray')
                        ->placeholder(fn (): string => ($this->data['privacy_acknowledged'] ?? false) !== true
                            ? 'Acknowledge the Privacy Notice above to upload files.'
                            : 'Drop a file or <span class="filepond--label-action">Choose '.e($requirement->label).'</span>')
                        ->helperText(fn (): string => (($this->data['privacy_acknowledged'] ?? false) !== true ? 'Acknowledge the Privacy Notice above to upload files. ' : '').(str_contains(strtolower($requirement->label), 'photo') ? 'JPEG or PNG' : 'PDF, JPEG, or PNG').', up to 10 MB.')
                        ->acceptedFileTypes(str_contains(strtolower($requirement->label), 'photo')
                            ? ['image/jpeg', 'image/png']
                            : ['application/pdf', 'image/jpeg', 'image/png'])
                        ->maxSize(10240)
                        ->maxFiles(1)
                        ->disabled(fn (): bool => ! $this->draftWorkIsAvailable() || ($this->data['privacy_acknowledged'] ?? false) !== true
                            || ($this->isCorrectionMode() && ! in_array($requirement->id, $this->editableEvidenceRequirementIds(), true)))
                        ->storeFiles(false)
                        ->required(fn (): bool => ! $this->savingDraft && ! $this->hasEvidence($requirement)),
                ]))
            ->values()
            ->all();

        return $fields !== [] ? $fields : [
            Placeholder::make('no_preliminary_uploads')
                ->label($this->isCorrectionMode() ? 'Current copies' : 'No preliminary uploads')
                ->content($this->isCorrectionMode()
                    ? 'No review-copy replacement was requested. Previously submitted copies remain unchanged.'
                    : 'This Requirement Set has no preliminary digital upload. Official credential instructions remain visible after submission.'),
        ];
    }

    private function hasEvidence(AdmissionRequirement $requirement): bool
    {
        $application = $this->currentApplication();

        return $application instanceof AdmissionApplication
            && $application->evidenceVersions()
                ->where('admission_requirement_id', $requirement->id)
                ->exists();
    }

    private function currentEvidence(AdmissionRequirement $requirement): ?DocumentEvidence
    {
        return $this->currentApplication()?->evidenceVersions->where('admission_requirement_id', $requirement->id)->sortByDesc('id')->first();
    }

    /**
     * One Review-step card per answer category; "Label: value" lines render the label as a term.
     */
    /**
     * Province, city or municipality, and barangay (#94).
     *
     * With the PSA PSGC list imported these are linked searchable dropdowns that fill the saved name columns;
     * without it they stay plain text fields, so the form never depends on the list being loaded.
     *
     * @return list<Field>
     */
    protected function addressAreaFields(): array
    {
        if (! PsgcLocation::isAvailable()) {
            return [
                TextInput::make('current_province')->label('Province')
                    ->disabled(fn (): bool => ! $this->fieldIsEditable('current_province'))->required(fn (): bool => ! $this->savingDraft)->maxLength(120),
                TextInput::make('current_city_municipality')->label('City or municipality')
                    ->disabled(fn (): bool => ! $this->fieldIsEditable('current_city_municipality'))->required(fn (): bool => ! $this->savingDraft)->maxLength(120),
                TextInput::make('current_barangay')->label('Barangay (optional)')->maxLength(120)->disabled(fn (): bool => ! $this->fieldIsEditable('current_barangay')),
            ];
        }

        $application = $this->currentApplication();
        $savedCodes = $application instanceof AdmissionApplication
            ? PsgcLocation::codesForNames($application->current_province, $application->current_city_municipality, $application->current_barangay)
            : ['province' => null, 'city' => null, 'barangay' => null];

        $cityNeedsPlainFallback = $this->isCorrectionMode()
            && $this->fieldIsEditable('current_city_municipality')
            && ! $this->fieldIsEditable('current_province')
            && $savedCodes['province'] === null;
        $barangayNeedsPlainFallback = $this->isCorrectionMode()
            && $this->fieldIsEditable('current_barangay')
            && ! $this->fieldIsEditable('current_city_municipality')
            && $savedCodes['city'] === null;

        $fields = [
            Select::make('address_province_code')->label('Province')
                ->placeholder('Select a province or Metro Manila')
                ->helperText(function () use ($application, $savedCodes): string {
                    if ($application instanceof AdmissionApplication && filled($application->current_province) && $savedCodes['province'] === null) {
                        return "Saved province: {$application->current_province}. Choose the matching province from the list to update it. Living in Metro Manila? Choose Metro Manila.";
                    }

                    return 'Living in Metro Manila? Choose Metro Manila.';
                })
                ->options(fn (): array => PsgcLocation::provinceOptions())
                ->searchable()
                ->live()
                ->afterStateUpdated(function (Set $set, ?string $state): void {
                    if ($this->fieldIsEditable('current_province')) {
                        $set('current_province', PsgcLocation::provinceOptions()[$state] ?? null);
                    }
                    if ($this->fieldIsEditable('current_city_municipality')) {
                        $set('address_city_code', null);
                        $set('current_city_municipality', null);
                    }
                    if ($this->fieldIsEditable('current_barangay')) {
                        $set('address_barangay_code', null);
                        $set('current_barangay', null);
                    }
                })
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_province'))
                ->dehydrated(false)
                ->required(fn (Get $get): bool => ! $this->savingDraft && blank($get('current_province'))),
            Hidden::make('current_province')
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_province'))
                ->dehydrated(fn (): bool => $this->fieldIsEditable('current_province')),
        ];

        if ($cityNeedsPlainFallback) {
            $fields[] = TextInput::make('current_city_municipality')
                ->label('City or municipality')
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_city_municipality'))
                ->required(fn (): bool => ! $this->savingDraft)
                ->maxLength(120);
        } else {
            $fields[] = Select::make('address_city_code')->label('City or municipality')
                ->placeholder(fn (Get $get): string => blank($get('address_province_code'))
                    ? 'Select a province first'
                    : 'Select a city or municipality')
                ->helperText(function () use ($application, $savedCodes): ?string {
                    if ($application instanceof AdmissionApplication && filled($application->current_city_municipality) && $savedCodes['city'] === null) {
                        return "Saved city or municipality: {$application->current_city_municipality}. Choose from the list to update it.";
                    }

                    return null;
                })
                ->options(fn (Get $get): array => PsgcLocation::cityMunicipalityOptions($get('address_province_code')))
                ->searchable()
                ->live()
                ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                    if ($this->fieldIsEditable('current_city_municipality')) {
                        $set('current_city_municipality', PsgcLocation::cityMunicipalityOptions($get('address_province_code'))[$state] ?? null);
                    }
                    if ($this->fieldIsEditable('current_barangay')) {
                        $set('address_barangay_code', null);
                        $set('current_barangay', null);
                    }
                })
                ->disabled(fn (Get $get): bool => blank($get('address_province_code')) || ! $this->fieldIsEditable('current_city_municipality'))
                ->dehydrated(false)
                ->required(fn (Get $get): bool => ! $this->savingDraft && blank($get('current_city_municipality')));
            $fields[] = Hidden::make('current_city_municipality')
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_city_municipality'))
                ->dehydrated(fn (): bool => $this->fieldIsEditable('current_city_municipality'));
        }

        if ($barangayNeedsPlainFallback) {
            $fields[] = TextInput::make('current_barangay')
                ->label('Barangay (optional)')
                ->maxLength(120)
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_barangay'));
        } else {
            $fields[] = Select::make('address_barangay_code')->label('Barangay (optional)')
                ->placeholder(fn (Get $get): string => blank($get('address_city_code'))
                    ? 'Select a city or municipality first'
                    : 'Select a barangay')
                ->helperText(function () use ($application, $savedCodes): ?string {
                    if ($application instanceof AdmissionApplication && filled($application->current_barangay) && $savedCodes['barangay'] === null) {
                        return "Saved barangay: {$application->current_barangay}. Choose from the list to update it.";
                    }

                    return null;
                })
                ->options(fn (Get $get): array => PsgcLocation::barangayOptions($get('address_city_code')))
                ->searchable()
                ->live()
                ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                    if ($this->fieldIsEditable('current_barangay')) {
                        $set('current_barangay', PsgcLocation::barangayOptions($get('address_city_code'))[$state] ?? null);
                    }
                })
                ->disabled(fn (Get $get): bool => blank($get('address_city_code')) || ! $this->fieldIsEditable('current_barangay'))
                ->dehydrated(false);
            $fields[] = Hidden::make('current_barangay')
                ->disabled(fn (): bool => ! $this->fieldIsEditable('current_barangay'))
                ->dehydrated(fn (): bool => $this->fieldIsEditable('current_barangay'));
        }

        return $fields;
    }

    /**
     * Everything the Review step shows, grouped by the wizard step that collects it (#94).
     *
     * @return array{choice: array{program: string, studentType: string, studentTypeIcon: string, term: ?string, step: int, canEdit: bool}, sections: list<array{title: string, icon: string, step: int, canEdit: bool, facts: array<string, ?string>}>, copies: list<array{label: string, state: string, tone: string, icon: string}>, copiesNote: ?string, canEditCopies: bool}
     */
    protected function reviewSummary(Get $get): array
    {
        $path = (string) $get('application_path');
        $cycleId = (int) $get('admission_cycle_id');
        $birthDate = filled($get('birth_date')) ? rescue(fn (): string => CarbonImmutable::parse((string) $get('birth_date'))->format('F j, Y'), (string) $get('birth_date'), false) : null;
        $lrn = filled($get('lrn'))
            ? (string) $get('lrn')
            : match ($get('lrn_availability')) {
                'NotIssued' => 'Never issued an LRN',
                'NotAvailable' => 'Not available',
                default => filled($get('lrn_availability')) ? (string) str((string) $get('lrn_availability'))->headline() : null,
            };
        $citizenship = match ($get('citizenship_country_code')) {
            'PH' => 'Philippines',
            'ZZ' => 'Foreign or another citizenship',
            default => $get('citizenship_country_code'),
        };
        $priorSchoolCountry = match ($get('prior_school_country_code')) {
            'PH' => 'Philippines',
            'ZZ' => 'Outside the supported Philippine Applicant path',
            default => $get('prior_school_country_code'),
        };
        $guardian = array_filter([
            'Name' => $get('guardian_full_name'),
            'Relationship' => $get('guardian_relationship'),
            'Mobile' => $get('guardian_mobile'),
        ], fn (mixed $value): bool => filled($value));
        $optionalIdentity = $get('optional_identity_consent') === true
            ? (array_filter(['Sex' => $get('gender'), 'Civil status' => $get('civil_status')], fn (mixed $value): bool => filled($value)) ?: ['Optional details' => 'Consent given, nothing added'])
            : ['Optional details' => 'Not shared'];
        [$copies, $copiesNote] = $this->reviewCopyTiles($get);

        return [
            'choice' => [
                'program' => $this->programOptions($cycleId, $path)[(int) $get('program_id')] ?? 'No Program selected',
                'studentType' => AdmissionCycle::studentTypeLabel($path) ?: 'No Student type selected',
                'studentTypeIcon' => AdmissionCycle::studentTypeIcon($path),
                'term' => $cycleId > 0 ? AdmissionCycle::query()->with('term')->find($cycleId)?->term?->label : null,
                'step' => 0,
                'canEdit' => $this->stepIsEditable(1),
            ],
            'sections' => [
                ['title' => 'About you', 'icon' => 'heroicon-o-user', 'step' => 1, 'canEdit' => $this->stepIsEditable(2), 'facts' => [
                    'Full name' => collect([$get('first_name'), $get('middle_name'), $get('last_name'), $get('extension_name')])->filter()->implode(' ') ?: null,
                    'Date of birth' => $birthDate,
                    'Citizenship' => $citizenship,
                    ...$optionalIdentity,
                ]],
                ['title' => 'Contact and address', 'icon' => 'heroicon-o-map-pin', 'step' => 1, 'canEdit' => $this->stepIsEditable(2), 'facts' => [
                    'Email' => $get('email'),
                    'Mobile' => $get('phone'),
                    'Current address' => collect([$get('current_street_address'), $get('current_barangay'), $get('current_city_municipality'), $get('current_province'), $get('current_postal_code')])->filter()->implode(', ') ?: null,
                ]],
                ['title' => 'Parent, guardian or emergency contact', 'icon' => 'heroicon-o-users', 'step' => 1, 'canEdit' => $this->stepIsEditable(2), 'facts' => $guardian ?: ['Contact' => 'Not added']],
                // School and qualification always show (blank reads "Not entered"); the rest only when answered.
                ['title' => 'Previous school', 'icon' => 'heroicon-o-book-open', 'step' => 2, 'canEdit' => $this->stepIsEditable(3), 'facts' => [
                    'School' => $get('prior_school_name'),
                    'Previous school country' => $priorSchoolCountry,
                    'Admission qualification' => $this->credentialBasisOptions($path)[$get('credential_basis')] ?? null,
                    ...array_filter([
                        'School address' => $get('prior_school_address'),
                        'Graduation year' => $get('prior_school_completion_year'),
                        'LRN' => $lrn,
                        'Previous college ID' => $path === AdmissionApplication::PathTransferee ? $get('prior_college_identifier') : null,
                    ], fn (mixed $value): bool => filled($value)),
                ]],
            ],
            'copies' => $copies,
            'copiesNote' => $copiesNote,
            'canEditCopies' => $this->stepIsEditable(4),
        ];
    }

    /**
     * One tile per required review copy: what will be sent for it.
     *
     * @return array{0: list<array{label: string, state: string, tone: string, icon: string}>, 1: ?string}
     */
    protected function reviewCopyTiles(Get $get): array
    {
        try {
            $set = $this->requirementSetForFormScope((int) $get('admission_cycle_id'), (string) $get('application_path'));
        } catch (ValidationException) {
            return [[], 'The list of required copies is unavailable right now. Ask the Registrar for help.'];
        }

        $requirements = $set->requirements->where('requires_preliminary_evidence', true)->sortBy('display_order');

        if ($this->isCorrectionMode() && ! $this->isStudentTypeCorrection()) {
            $requirements = $requirements->whereIn('id', $this->editableEvidenceRequirementIds());
        }

        $application = $this->currentApplication();
        $tiles = $requirements->map(function (AdmissionRequirement $requirement) use ($get, $application): array {
            $selection = $get("evidence.{$requirement->id}");
            $file = collect(is_array($selection) ? $selection : [$selection])
                ->first(fn (mixed $candidate): bool => $candidate instanceof UploadedFile);
            $saved = $application?->evidenceVersions->sortByDesc('id')->firstWhere('admission_requirement_id', $requirement->id);
            $icon = str_contains(strtolower($requirement->label), 'photo') ? 'heroicon-o-photo' : 'heroicon-o-document-text';

            return match (true) {
                $file instanceof UploadedFile => ['label' => $requirement->label, 'state' => ($saved ? 'Replacing with ' : 'New file: ').$file->getClientOriginalName(), 'tone' => 'success', 'icon' => $icon],
                $saved !== null => ['label' => $requirement->label, 'state' => 'Uploaded', 'tone' => 'success', 'icon' => $icon],
                default => ['label' => $requirement->label, 'state' => 'Not uploaded yet', 'tone' => 'warning', 'icon' => $icon],
            };
        })->values()->all();

        $note = $tiles !== [] ? null : ($this->isCorrectionMode()
            ? 'The Registrar did not ask you to replace any copy. Your earlier copies stay as they are.'
            : 'No uploads are needed for this application. The papers to bring in person appear after you submit.');

        return [$tiles, $note];
    }

    public function isCorrectionMode(): bool
    {
        return $this->currentApplication()?->application_state === AdmissionApplication::StateActionNeeded;
    }

    public function isStudentTypeCorrection(): bool
    {
        return $this->activeCorrectionRequest()?->changesStudentType() ?? false;
    }

    public function requiresCompleteSubmission(): bool
    {
        return $this->isSubmittedEdit() || $this->isStudentTypeCorrection();
    }

    public function activeCorrectionRequest(): ?ApplicationCorrectionRequest
    {
        return $this->currentApplication()?->correctionRequests
            ->where('state', ApplicationCorrectionRequest::StateActive)
            ->sortByDesc('requested_at')
            ->first();
    }

    /** @return array<int, array{label: string, items: list<string>}> */
    public function correctionSteps(): array
    {
        $request = $this->activeCorrectionRequest();
        if (! $request instanceof ApplicationCorrectionRequest) {
            return [];
        }

        $request->loadMissing('items.admissionRequirement');
        $labels = [1 => 'Program and type', 2 => 'Identity and contact', 3 => 'Education', 4 => 'Review copies', 5 => 'Review and submit'];
        $fields = ApplicationCorrectionItem::fieldOptions();
        $steps = [];

        foreach ($request->items as $item) {
            $step = $this->correctionItemStep($item);
            $steps[$step] ??= ['label' => $labels[$step], 'items' => []];
            $steps[$step]['items'][] = $item->scope_type === ApplicationCorrectionItem::ScopeEvidence
                ? ($item->admissionRequirement->label ?? 'Requested file')
                : ($item->scope_key === 'accuracy_declared' ? 'Confirm updated answers' : ($fields[$item->scope_key] ?? str($item->scope_key)->headline()->toString()));
        }

        ksort($steps);

        return $steps;
    }

    private function correctionItemStep(ApplicationCorrectionItem $item): int
    {
        if ($item->scope_type === ApplicationCorrectionItem::ScopeEvidence) {
            return 4;
        }

        return match ($item->scope_key) {
            'application_path', 'program_id' => 1,
            'first_name', 'middle_name', 'last_name', 'extension_name', 'birth_date',
            'citizenship_country_code', 'phone', 'current_city_municipality', 'current_province',
            'guardian_full_name', 'guardian_relationship', 'guardian_mobile',
            'gender', 'civil_status', 'optional_identity_consent', 'current_barangay', 'current_street_address', 'current_postal_code' => 2,
            'prior_school_name', 'prior_school_country_code', 'prior_school_completion_year',
            'credential_basis', 'lrn', 'lrn_availability', 'prior_college_identifier', 'prior_school_address' => 3,
            'privacy_acknowledged' => 4,
            default => 5,
        };
    }

    private function stepDescription(int $step): string
    {
        $count = count($this->correctionSteps()[$step]['items'] ?? []);

        return "Step {$step} of 5".($count > 0 ? ' · '.$count.' '.($count === 1 ? 'correction' : 'corrections') : '');
    }

    private function contactSupportLink(string $context): HtmlString
    {
        return new HtmlString(e($context).' <a class="fi-link fi-size-sm fi-color-primary" href="'.e(route('home', ['modal' => 'support'])).'" data-tala-open-auth-modal="support" aria-haspopup="dialog" aria-controls="tala-auth-support-dialog">Contact support</a>');
    }

    private function isAlsOrPeptQualification(Get $get): bool
    {
        return in_array($get('credential_basis'), [
            AdmissionApplication::CredentialAlsAe,
            AdmissionApplication::CredentialPept,
        ], true);
    }

    private function stepIsEditable(int $step): bool
    {
        if ($this->isReadOnlyDraftInspection() || ! $this->draftWorkIsAvailable()) {
            return false;
        }

        if ($this->isCorrectionMode()) {
            return array_key_exists($step, $this->correctionSteps());
        }

        return true;
    }

    private function guardianContactIsRequired(Get $get): bool
    {
        return ! $this->savingDraft && ($this->isMinor($get('birth_date'))
            || collect(['guardian_full_name', 'guardian_relationship', 'guardian_mobile'])
                ->contains(fn (string $field): bool => filled($get($field))));
    }

    private function fieldIsEditable(string $field): bool
    {
        if (! $this->draftWorkIsAvailable()) {
            return false;
        }
        if (! $this->isCorrectionMode()) {
            return true;
        }

        $request = $this->activeCorrectionRequest();

        return $request?->items
            ->where('scope_type', ApplicationCorrectionItem::ScopeField)
            ->contains('scope_key', $field) ?? false;
    }

    /** @return list<int> */
    private function editableEvidenceRequirementIds(): array
    {
        $request = $this->activeCorrectionRequest();

        return $request?->items
            ->where('scope_type', ApplicationCorrectionItem::ScopeEvidence)
            ->pluck('admission_requirement_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all() ?? [];
    }

    /**
     * Fixed choices plus any earlier free-text value, so existing records stay selectable.
     *
     * @param  list<string>  $choices
     * @return array<string, string>
     */
    protected function optionsKeepingRecordedValue(array $choices, ?string $recorded): array
    {
        $options = array_combine($choices, $choices);

        return filled($recorded) && ! isset($options[$recorded]) ? $options + [$recorded => $recorded] : $options;
    }

    /**
     * Applicants and Registrar-assisted entry both present normalized full official program names.
     *
     * @return array<int, string>
     */
    protected function programOptions(int $cycleId, string $path): array
    {
        $options = $this->officialProgramOptions($cycleId, $path);

        return $this->showsApplicantProgramNames()
            ? array_map(fn (string $name): string => Program::applicantName($name), $options)
            : $options;
    }

    protected function showsApplicantProgramNames(): bool
    {
        return true;
    }

    /**
     * @return array<int, string>
     */
    protected function officialProgramOptions(int $cycleId, string $path): array
    {
        $schoolUsesBatches = CurriculumVersionBatch::query()->exists();

        if ($cycleId < 1) {
            $flag = $path === AdmissionApplication::PathTransferee ? 'accepts_transferee' : 'accepts_first_year';
            $openAcademicYearIds = AdmissionCycle::query()
                ->where('state', AdmissionCycle::StatePublished)
                ->where('opens_at', '<=', now())
                ->where('closes_at', '>', now())
                ->whereHas('term', fn (Builder $term): Builder => $term
                    ->whereIn('state', [Term::StateDraft, Term::StateActive])
                    ->whereHas('academicYear', fn (Builder $academicYear): Builder => $academicYear
                        ->where('is_operational', true)
                        ->whereNotIn('state', [AcademicYear::StateClosed, AcademicYear::StateArchived])))
                ->with('term:id,academic_year_id')
                ->get()
                ->pluck('term.academic_year_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            return Program::query()
                ->where('is_active', true)
                ->whereHas('admissionCycles', fn (Builder $query): Builder => $query
                    ->where('state', AdmissionCycle::StatePublished)
                    ->where('opens_at', '<=', now())
                    ->where('closes_at', '>', now())
                    ->whereHas('term', fn (Builder $term): Builder => $term
                        ->whereIn('state', [Term::StateDraft, Term::StateActive])
                        ->whereHas('academicYear', fn (Builder $academicYear): Builder => $academicYear
                            ->where('is_operational', true)
                            ->whereNotIn('state', [AcademicYear::StateClosed, AcademicYear::StateArchived])))
                    ->when(in_array($path, [AdmissionApplication::PathFirstYear, AdmissionApplication::PathTransferee], true), fn (Builder $cycle): Builder => $cycle->where('admission_cycle_program.'.$flag, true)))
                ->when(
                    $schoolUsesBatches && $openAcademicYearIds !== [],
                    fn (Builder $query): Builder => $query->whereHas('curriculumVersionBatches', fn (Builder $batches): Builder => $batches
                        ->whereIn('academic_year_id', $openAcademicYearIds)
                        ->whereHas('curriculumVersion', fn (Builder $versions): Builder => $versions
                            ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded]))),
                )
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all();
        }

        $pivotColumn = $path === AdmissionApplication::PathTransferee
            ? 'accepts_transferee'
            : 'accepts_first_year';
        $cycleAcademicYearId = AdmissionCycle::query()
            ->whereKey($cycleId)
            ->with('term:id,academic_year_id')
            ->first()?->term?->academic_year_id;

        return Program::query()
            ->where('is_active', true)
            ->whereHas('admissionCycles', fn ($query) => $query
                ->where('admission_cycles.id', $cycleId)
                ->where("admission_cycle_program.{$pivotColumn}", true))
            ->when(
                $schoolUsesBatches && $cycleAcademicYearId !== null,
                fn (Builder $query): Builder => $query->whereHas('curriculumVersionBatches', fn (Builder $batches): Builder => $batches
                    ->where('academic_year_id', $cycleAcademicYearId)
                    ->whereHas('curriculumVersion', fn (Builder $versions): Builder => $versions
                        ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded]))),
            )
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, string> */
    private function credentialBasisOptions(string $path): array
    {
        return AdmissionApplication::admissionQualificationOptions($path);
    }

    /** "Review copies: <reason>" for the first failing field, so an error on another step is still visible. */
    private function firstValidationProblem(ValidationException $exception): string
    {
        $key = (string) array_key_first($exception->errors());
        $message = (string) ($exception->errors()[$key][0] ?? 'Check the highlighted fields.');
        $step = match (true) {
            str_contains($key, 'evidence') => 'Review copies (Step 4)',
            str_contains($key, 'prior_school') || str_contains($key, 'lrn') || str_contains($key, 'credential') => 'Education (Step 3)',
            str_contains($key, 'program') || str_contains($key, 'application_path') => 'Program and type (Step 1)',
            default => null,
        };

        return ($step !== null ? $step.': ' : '').rtrim($message, '.').'.';
    }

    private function showValidationErrors(ValidationException $exception): void
    {
        $this->setErrorBag(collect($exception->errors())->mapWithKeys(
            fn (array $messages, string $key): array => [
                str_starts_with($key, 'data.') ? $key : 'data.'.$key => $messages,
            ],
        )->all());
    }

    public function updatingData(mixed $value, string $key): void
    {
        if (in_array($key, ['gender', 'civil_status'], true)
            && filled($value)
            && (($this->data['optional_identity_consent'] ?? false) !== true
                || Auth::id() !== $this->applicationOwner()?->id)) {
            throw ValidationException::withMessages([
                'data.'.$key => 'Agree to the optional identity purpose before entering this detail.',
            ]);
        }
    }

    private function isMinor(mixed $birthDate): bool
    {
        if (blank($birthDate)) {
            return false;
        }

        try {
            $date = $birthDate instanceof CarbonInterface ? $birthDate->toDateString() : (string) $birthDate;

            return CarbonImmutable::parse($date, config('app.display_timezone'))
                ->diffInYears(CarbonImmutable::today(config('app.display_timezone'))) < 18;
        } catch (\Exception) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    protected function initialState(): array
    {
        return [
            'email' => $this->applicationOwner()?->email,
            'program_id' => $this->entryProgramId ?? session('public_entry.program_id'),
            'optional_identity_consent' => false,
            'evidence' => [],
            'requirement_set_id' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function applicationState(AdmissionApplication $application): array
    {
        return collect($application->only([
            'admission_cycle_id',
            'application_path',
            'program_id',
            'first_name',
            'middle_name',
            'last_name',
            'extension_name',
            'birth_date',
            'citizenship_country_code',
            'email',
            'phone',
            'current_city_municipality',
            'current_province',
            'guardian_full_name',
            'guardian_relationship',
            'guardian_mobile',
            'prior_school_name',
            'prior_school_country_code',
            'credential_basis',
            'prior_school_completion_year',
            'lrn',
            'lrn_availability',
            'gender',
            'civil_status',
            'current_barangay',
            'current_street_address',
            'current_postal_code',
            'prior_school_address',
            'prior_college_identifier',
        ]))->merge([
            'evidence' => $this->emptyEvidenceState(
                (int) $application->admission_cycle_id,
                (string) $application->application_path,
            ),
            'credential_basis' => $application->credential_basis ?? ($application->application_state === AdmissionApplication::StateDraft
                && $application->application_path === AdmissionApplication::PathTransferee ? AdmissionApplication::CredentialTransfer : null),
            'privacy_acknowledged' => $application->privacy_acknowledged_at !== null
                && $application->privacy_notice_reference === $application->admissionCycle?->privacy_notice_reference,
            'optional_identity_consent' => $application->optional_identity_consented_at !== null,
            'gender' => $application->optional_identity_consented_at !== null ? $application->gender : null,
            'civil_status' => $application->optional_identity_consented_at !== null ? $application->civil_status : null,
            'accuracy_declared' => false,
            ...$this->addressCodesState($application),
            ...($this->isStudentTypeCorrection() ? [
                'application_path' => $this->activeCorrectionRequest()->target_application_path,
                'credential_basis' => $this->activeCorrectionRequest()->target_application_path === AdmissionApplication::PathTransferee
                    ? AdmissionApplication::CredentialTransfer : null,
            ] : []),
            'requirement_set_id' => $this->requirementSetId(
                (int) $application->admission_cycle_id,
                (string) $application->application_path,
            ),
        ])->all();
    }

    /**
     * Reopens a saved address in the dropdowns by matching its names to PSGC codes.
     *
     * @return array<string, ?string>
     */
    private function addressCodesState(AdmissionApplication $application): array
    {
        if (! PsgcLocation::isAvailable()) {
            return [];
        }

        $codes = PsgcLocation::codesForNames($application->current_province, $application->current_city_municipality, $application->current_barangay);

        return ['address_province_code' => $codes['province'], 'address_city_code' => $codes['city'], 'address_barangay_code' => $codes['barangay']];
    }

    protected function applicationOwner(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    protected function actingUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /** @return array<int, mixed> */
    protected function assistanceComponents(): array
    {
        return [];
    }

    protected function preparesDraftForApplicant(): bool
    {
        return false;
    }

    /** @return array{reason: string|null, authority_reference: string|null, evidence_reference: string|null} */
    protected function assistanceData(): array
    {
        return [
            'reason' => null,
            'authority_reference' => null,
            'evidence_reference' => null,
        ];
    }

    public function submissionIsAvailable(): bool
    {
        return $this->draftWorkIsAvailable();
    }

    public function draftWorkIsAvailable(): bool
    {
        $application = $this->currentApplication();
        if ($application instanceof AdmissionApplication
            && app(AdmissionDeadlineStatus::class)->for($application)['status'] === AdmissionDeadlineStatus::Closed) {
            return false;
        }
        if ($application?->application_state === AdmissionApplication::StateSubmitted) {
            return $this->isSubmittedEdit();
        }
        if ($this->isCorrectionMode()) {
            return $this->activeCorrectionRequest() !== null;
        }
        $cycleId = ($application instanceof AdmissionApplication ? $application->admission_cycle_id : ($this->data['admission_cycle_id'] ?? null));
        if ($cycleId === null) {
            return $this->admissionsAreOpen();
        }
        $cycle = AdmissionCycle::query()->find($cycleId);

        return $cycle?->state === AdmissionCycle::StatePublished
            && $cycle->opens_at <= now()
            && $cycle->closes_at > now();
    }

    public function isSubmittedEdit(): bool
    {
        return $this->submittedEditAllowed ??= $this->actingUser()?->id === $this->applicationOwner()?->id
            && ($this->currentApplication()?->allowsSubmittedEdit() ?? false)
            && app(AdmissionDeadlineStatus::class)->for($this->currentApplication())['status'] !== AdmissionDeadlineStatus::Closed;
    }

    private function resolveEntryContext(Set $set, Get $get): void
    {
        if ($this->currentApplication() instanceof AdmissionApplication) {
            return;
        }
        $set('admission_cycle_id', null);
        if (blank($get('program_id')) || blank($get('application_path'))) {
            return;
        }
        try {
            $cycle = app(ResolveAdmissionEntryCycle::class)->resolve((int) $get('program_id'), (string) $get('application_path'));
            $set('admission_cycle_id', $cycle->id);
            $this->resetErrorBag('data.program_id');
            $this->refreshRequirementState($set, $cycle->id, (string) $get('application_path'));
        } catch (ValidationException $exception) {
            $this->showValidationErrors($exception);
        }
    }

    /** @return array<string, mixed> */
    protected function continuationUrlParameters(): array
    {
        return $this->sourceApplicationId !== null ? ['application' => $this->sourceApplicationId] : [];
    }

    protected function afterSaveAndExitUrl(): string
    {
        return Dashboard::getUrl(['application' => $this->sourceApplicationId ?? $this->currentApplication()?->id]);
    }

    protected function afterDiscardUrl(): string
    {
        return Dashboard::getUrl();
    }

    protected function requirementSetId(int $cycleId, string $path): ?int
    {
        if ($cycleId < 1 || ! in_array($path, [
            AdmissionApplication::PathFirstYear,
            AdmissionApplication::PathTransferee,
        ], true)) {
            return null;
        }

        try {
            return $this->requirementSetForFormScope($cycleId, $path)->id;
        } catch (ValidationException) {
            return null;
        }
    }

    protected function refreshRequirementState(Set $set, int $cycleId, string $path): void
    {
        $set('requirement_set_id', $this->requirementSetId($cycleId, $path));
        $set('evidence', $this->emptyEvidenceState($cycleId, $path));
    }

    protected function requirementSetForFormScope(int $cycleId, string $path): AdmissionRequirementSet
    {
        $application = $this->currentApplication();

        if ($application instanceof AdmissionApplication && $this->isStudentTypeCorrection()) {
            return app(ResolveAdmissionRequirementSet::class)->forTypeCorrection($application, $this->activeCorrectionRequest());
        }

        if ($application instanceof AdmissionApplication
            && ($application->application_state === AdmissionApplication::StateActionNeeded || $application->application_path === $path)) {
            return app(ResolveAdmissionRequirementSet::class)->forApplication($application);
        }

        return app(ResolveAdmissionRequirementSet::class)->forScope($cycleId, $path);
    }

    /** @return array<int, null> */
    protected function emptyEvidenceState(int $cycleId, string $path): array
    {
        try {
            return $this->requirementSetForFormScope($cycleId, $path)
                ->requirements()
                ->where('requires_preliminary_evidence', true)
                ->pluck('id')
                ->mapWithKeys(fn (mixed $id): array => [(int) $id => null])
                ->all();
        } catch (ValidationException) {
            return [];
        }
    }

    protected function resumeStep(): int
    {
        $application = $this->currentApplication();

        if (! $application instanceof AdmissionApplication) {
            return 1;
        }

        if ($this->isCorrectionMode()) {
            $request = $this->activeCorrectionRequest();
            $scopes = $request instanceof ApplicationCorrectionRequest
                ? $request->items
                : collect();

            return $scopes->reject(fn (ApplicationCorrectionItem $item): bool => $request?->changesStudentType()
                && $item->scope_type === ApplicationCorrectionItem::ScopeField && $item->scope_key === 'application_path')
                ->map(fn (ApplicationCorrectionItem $item): int => $this->correctionItemStep($item))
                ->min() ?? 5;
        }

        if (blank($application->admission_cycle_id)
            || blank($application->application_path)
            || blank($application->program_id)) {
            return 1;
        }

        if (collect([
            $application->first_name,
            $application->last_name,
            $application->birth_date,
            $application->citizenship_country_code,
            $application->phone,
            $application->current_city_municipality,
            $application->current_province,
            ...($this->isMinor($application->birth_date) ? [
                $application->guardian_full_name,
                $application->guardian_relationship,
                $application->guardian_mobile,
            ] : []),
        ])->contains(fn (mixed $value): bool => blank($value))) {
            return 2;
        }

        if (collect([
            $application->prior_school_name,
            $application->prior_school_country_code,
            $application->credential_basis,
            ...($application->application_path === AdmissionApplication::PathTransferee ? [] : [$application->prior_school_completion_year]),
            $application->getAttribute('lrn_availability'),
            ...($application->getAttribute('lrn_availability') === 'NotIssued' ? [] : [$application->lrn]),
        ])->contains(fn (mixed $value): bool => blank($value))) {
            return 3;
        }

        try {
            $requirementSet = app(ResolveAdmissionRequirementSet::class)->forApplication($application);
            $requiredEvidenceIds = $requirementSet->requirements()
                ->where('requires_preliminary_evidence', true)
                ->pluck('id');
            $presentEvidenceIds = $application->evidenceVersions()
                ->whereIn('admission_requirement_id', $requiredEvidenceIds)
                ->pluck('admission_requirement_id')
                ->unique();

            if ($requiredEvidenceIds->diff($presentEvidenceIds)->isNotEmpty()) {
                return 4;
            }
        } catch (ValidationException) {
            return 4;
        }

        return 5;
    }
}
