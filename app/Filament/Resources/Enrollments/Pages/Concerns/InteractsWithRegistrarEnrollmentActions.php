<?php

namespace App\Filament\Resources\Enrollments\Pages\Concerns;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Actions\Enrollment\AdvisedSubjectSuggestion;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\FinalizeOfficialEnrollment;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordGraduatingOverloadAuthority;
use App\Actions\Enrollment\RecordRegistrationCreditEvaluation;
use App\Actions\Enrollment\RecordRegistrationSourceImpactReview;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\Enrollment\RegistrationClassChoices;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Actions\Enrollment\ReturnIrregularEnrollmentRequest;
use App\Actions\Enrollment\StudentUnitLoadService;
use App\Actions\Enrollment\SwitchBlockedStandardEnrollmentToAdvised;
use App\Actions\Scheduling\ResolveTimetableRevisionRegistrationImpact;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Models\AdmissionApplication;
use App\Models\CourseEnrollment;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\IrregularEnrollmentRequest;
use App\Models\RegistrationCreditEvaluation;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\TimetableRevision;
use App\Models\User;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

trait InteractsWithRegistrarEnrollmentActions
{
    public function finalizeOfficialEnrollmentAction(): Action
    {
        return Action::make('finalizeOfficialEnrollment')
            ->label('Finalize enrollment')
            ->icon('heroicon-o-check-badge')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Finalize enrollment')
            ->modalIcon('heroicon-o-check-badge')
            ->modalAlignment(Alignment::Start)
            ->modalDescription('This makes the subjects official and issues the Certificate of Registration. Student access is enabled for a first enrollment. Current requirements are checked again when you finalize.')
            ->modalSubmitActionLabel('Finalize enrollment')
            ->modalWidth(Width::ThreeExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalContent(fn () => view('filament.admin.enrollments.finalization-context', ['case' => $this->getRecord()]))
            ->fillForm(fn (): array => ['reviewed_proposal_id' => $this->getRecord()->current_proposal_version_id])
            ->schema([
                Hidden::make('reviewed_proposal_id')->required(),
            ])
            ->authorize(fn (): bool => auth()->user()?->can('officiallyEnroll', $this->getRecord()) ?? false)
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeInProgress && app(RegistrationReadinessQuery::class)->for($this->getRecord())['ready'])
            ->action(function (array $data): void {
                $actor = $this->actor();

                try {
                    $this->record = app(FinalizeOfficialEnrollment::class)->execute(
                        $this->getRecord(),
                        $actor,
                        expectedProposalVersionId: (int) $data['reviewed_proposal_id'],
                    );
                    Notification::make()
                        ->title('Official enrollment finalized')
                        ->body('The subjects are official and the Certificate of Registration is ready.')
                        ->success()
                        ->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Official enrollment was not finalized', $exception);
                }
            });
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, RegistrationCreditEvaluation> */
    public function academicEvaluations(): \Illuminate\Database\Eloquent\Collection
    {
        abort_unless($this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar), 403);

        return RegistrationCreditEvaluation::query()->where('enrollment_id', $this->getRecord()->id)->latest('id')->get();
    }

    /** @return list<array{title:string,description:string,action:?string,url:?string}> */
    public function registrarRequirements(): array
    {
        abort_unless($this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar), 403);

        $case = $this->getRecord();
        $readiness = app(RegistrationReadinessQuery::class)->for($case);
        $requirements = [];
        if (! $readiness['identity']) {
            $activeAccount = $case->credentialUser?->canAuthenticate() ?? false;
            $requirements[] = [
                'title' => $activeAccount ? 'Check admissions clearance' : 'Student account is inactive',
                'description' => $activeAccount
                    ? 'Enrollment clearance is missing or no longer matches the applicant’s details. Check the current admissions record.'
                    : 'Ask the System Administrator to restore account access before continuing enrollment.',
                'action' => null,
                'url' => $activeAccount && $case->admissionApplication !== null
                    && AdmissionApplicationResource::canView($case->admissionApplication)
                        ? AdmissionApplicationResource::getUrl('view', ['record' => $case->admissionApplication]) : null,
            ];
        }
        if (in_array('Academic evaluation required', $readiness['blockers'], true)) {
            $requirements[] = [
                'title' => 'Record transfer credit evaluation',
                'description' => 'Record the school’s approved credit result, including a no-credit result when applicable. Then revise the subject selection to use that evaluation.',
                'action' => 'recordAcademicEvaluation',
                'url' => null,
            ];
        } elseif (! $readiness['eligibility'] && $readiness['identity']) {
            $requirements[] = [
                'title' => 'Review subject eligibility',
                'description' => 'Check the current curriculum, prerequisites and academic restrictions. Once the school records are up to date, revise the selected subjects.',
                'action' => 'prepareProposal',
                'url' => null,
            ];
        }

        return $requirements !== [] ? $requirements : [[
            'title' => 'Prepare updated subjects',
            'description' => 'The earlier selection cannot be used for confirmation. Prepare subjects using the current curriculum and available classes.',
            'action' => 'prepareProposal',
            'url' => null,
        ]];
    }

    public function recordAcademicEvaluationAction(): Action
    {
        return Action::make('recordAcademicEvaluation')->label('Credit subjects')->icon('heroicon-o-academic-cap')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar)
                && $this->getRecord()->canonical_outcome === Enrollment::OutcomeInProgress
                && $this->getRecord()->admissionApplication?->application_path === AdmissionApplication::PathTransferee)
            ->modalHeading('Credit transferee subjects')->modalWidth(Width::Screen)->extraModalWindowAttributes(['class' => 'tala-crediting-modal'])
            ->stickyModalHeader()->stickyModalFooter()
            ->modalDescription('Compare the transferee’s TOR with the SIA curriculum. Choose Credited or Need to take for each subject; record the TOR grade and previous course for credited subjects. Leave every subject on Need to take for a no-credit result.')
            ->modalSubmitActionLabel('Save crediting')->modalCancelActionLabel('Cancel')
            ->fillForm(function (): array {
                $case = $this->getRecord()->fresh();
                $latest = RegistrationCreditEvaluation::query()->where('enrollment_id', $case->id)->latest('id')->first();
                $this->reviewedAcademicEvaluation = ['submission' => (int) $case->admissionApplication->current_submission_version_id,
                    'lock' => $case->lock_version, 'evaluation' => $latest?->id];
                $curriculumId = $latest?->curriculum_version_id
                    ?? app(RegistrationAcademicEligibilityQuery::class)->resolveStudentCurriculum($case)?->id
                    ?? $this->activeTransfereeCurriculumIds()->first();

                return ['curriculum_version_id' => $curriculumId,
                    'same_curriculum' => TransferCreditingForm::sameCurriculumState($latest),
                    'rows' => TransferCreditingForm::rowsState($curriculumId, $latest, $latest?->same_curriculum === true),
                    'authority_reference' => null, 'approved_on' => null];
            })
            ->schema(fn (): array => TransferCreditingForm::withTorPreview([
                Text::make(fn (): string => $this->getRecord()->credentialUser->getFilamentName().' · '.$this->getRecord()->admissionApplication->program->name.' · '.$this->getRecord()->term->label),
                Select::make('curriculum_version_id')->label('SIA curriculum')->required()->live()
                    ->options(function (): array {
                        $case = $this->getRecord();
                        $programId = $case->admissionApplication?->program_id;
                        $preferredCurriculumId = app(RegistrationAcademicEligibilityQuery::class)->resolveStudentCurriculum($case)?->id;

                        return CurriculumVersion::query()
                            ->with('academicYears')
                            ->where('program_id', $programId)
                            ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded])
                            ->orderByDesc('id')
                            ->get()
                            ->sortBy(fn (CurriculumVersion $curriculum): array => [
                                $curriculum->id === $preferredCurriculumId ? 0 : 1,
                                $curriculum->state === CurriculumVersion::StateActive ? 0 : 1,
                                -$curriculum->id,
                            ])
                            ->mapWithKeys(fn (CurriculumVersion $curriculum): array => [
                                $curriculum->id => $curriculum->batchLabel(),
                            ])
                            ->all();
                    })
                    ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => $set('rows', TransferCreditingForm::rowsState(filled($state) ? (int) $state : null, null, $get('same_curriculum') === 'same'))),
                ...TransferCreditingForm::components(fn (Get $get): ?int => filled($get('curriculum_version_id')) ? (int) $get('curriculum_version_id') : null),
            ], $this->getRecord()->admissionApplication))->action(function (array $data, Action $action): void {
                $review = $this->reviewedAcademicEvaluation;
                if ($review === null) {
                    throw ValidationException::withMessages(['evaluation' => 'Reopen the academic evaluation.']);
                }
                $lines = TransferCreditingForm::creditLines($data);
                try {
                    app(RecordRegistrationCreditEvaluation::class)->execute($this->getRecord(), $this->actor(),
                        array_keys($lines), $data['authority_reference'], CarbonImmutable::parse($data['approved_on']), $review['submission'],
                        (int) $data['curriculum_version_id'], $review['lock'], $review['evaluation'],
                        creditLines: $lines, sameCurriculum: TransferCreditingForm::sameCurriculum($data),
                        assessedYearLevel: TransferCreditingForm::assessedYearLevel($data));
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Crediting was not saved')->body(collect($exception->errors())->flatten()->first())->send();
                    $action->halt();
                }
                Notification::make()->success()->title('Academic evaluation recorded')
                    ->body(count($lines) === 0 ? 'No subjects credited.' : count($lines).' subject(s) credited.')->send();
                $this->getRecord()->refresh();
            });
    }

    /** @return Collection<int, int> */
    private function activeTransfereeCurriculumIds(): Collection
    {
        return CurriculumVersion::query()->where('program_id', $this->getRecord()->admissionApplication?->program_id)
            ->where('state', CurriculumVersion::StateActive)->orderBy('id')->pluck('id');
    }

    public function prepareProposalAction(): Action
    {
        $hasSuggestion = $this->getRecord()->currentProposalVersion === null && ($this->advisedSuggestion()['section_ids'] ?? []) !== [];

        return Action::make('prepareProposal')
            ->label($this->getRecord()->currentProposalVersion === null ? ($hasSuggestion ? 'Adjust' : 'Choose subjects') : 'Revise subjects')
            ->color($this->getRecord()->currentProposalVersion === null && ! $hasSuggestion ? 'primary' : 'gray')
            ->icon('heroicon-o-document-plus')
            ->modalHeading('Choose subjects')
            ->modalDescription(fn (): string => ($this->getRecord()->credentialUser?->getFilamentName() ?? 'Student').' · '.$this->getRecord()->term?->label.'. '.($this->getRecord()->currentProposalVersion === null
                ? 'Saving prepares a draft. Seats and assessment are checked next.'
                : 'Saving a changed selection replaces these subjects and releases their temporary class places. Charges must be checked and the student must confirm again.'))
            ->modalSubmitActionLabel('Save subjects')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal registrar-subject-selection-modal'])
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeInProgress
                && ! ($this->getRecord()->selection_basis === Enrollment::SelectionStandardCurriculum && $this->getRecord()->currentProposalVersion === null)
                && ($this->actor()->can('confirmPlacement', $this->getRecord())))
            ->fillForm(function (): array {
                $availableSectionIds = $this->classChoices()['sections']
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();
                $prefilledSectionIds = $this->getRecord()->currentProposalVersion?->items->pluck('section_id')->all()
                    ?? $this->submittedIrregularRequest()?->sectionIds()
                    ?? $this->advisedSuggestion()['section_ids']
                    ?? [];
                $usesSuggestion = $this->getRecord()->currentProposalVersion === null && $prefilledSectionIds !== [];

                return [
                    'case_version' => $this->getRecord()->lock_version,
                    'section_ids' => array_values(array_intersect(array_map('intval', $prefilledSectionIds), $availableSectionIds)),
                    'subject_year_filter' => null,
                    'subject_term_filter' => $usesSuggestion ? null : $this->defaultSubjectTermFilter(),
                    'curriculum_position' => $usesSuggestion ? ($this->advisedSuggestion()['curriculum_position'] ?? null) : null,
                ];
            })
            ->schema([
                Hidden::make('case_version')->required(),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    Select::make('subject_year_filter')
                        ->label('Year level')
                        ->placeholder('All year levels')
                        ->options(fn (): array => $this->subjectPositionFilterOptions('year'))
                        ->live()
                        ->dehydrated(false),
                    Select::make('subject_term_filter')
                        ->label('Curriculum term')
                        ->placeholder('All terms')
                        ->options(fn (): array => $this->subjectPositionFilterOptions('term'))
                        ->live()
                        ->dehydrated(false),
                ]),
                CheckboxList::make('section_ids')
                    ->label('Subjects and classes')
                    ->options(fn (Get $get): array => $this->filteredSectionOptions($get('subject_year_filter'), $get('subject_term_filter'), $get('section_ids') ?? []))
                    ->descriptions(fn (): array => $this->sectionDescriptions())
                    ->searchable()
                    ->searchPrompt('Search by subject code, title, or section...')
                    // Select all ticks only the classes the year, term and search filters leave visible.
                    ->bulkToggleable()
                    ->selectAllAction(fn (Action $action): Action => $action
                        ->button()
                        ->size('xs')
                        ->color('gray')
                        ->outlined()
                        ->label('Select all'))
                    ->deselectAllAction(fn (Action $action): Action => $action
                        ->button()
                        ->size('xs')
                        ->color('gray')
                        ->outlined()
                        ->label('Deselect all'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->gridDirection(GridDirection::Row)
                    ->extraAttributes(fn (Get $get): array => [
                        'class' => 'tala-card-picker',
                        'wire:key' => 'registrar-subject-picker-'.md5(($get('subject_year_filter') ?? 'all').'|'.($get('subject_term_filter') ?? 'all')),
                    ])
                    ->required()
                    ->live()
                    ->helperText(fn (): string => $this->getRecord()->currentProposalVersion !== null ? 'A changed selection needs a new student confirmation.' : 'Choose the subjects to include in this enrollment.'),
                Text::make(fn (Get $get): string => $this->selectedSubjectSummary($get('section_ids') ?? [])),
                Select::make('curriculum_position')
                    ->label('Curriculum term for the normal unit load')
                    ->options(fn (Get $get): array => $this->curriculumPositionOptions($get('section_ids') ?? []))
                    ->required(fn (Get $get): bool => $this->needsCurriculumPosition($get('section_ids') ?? []))
                    ->visible(fn (Get $get): bool => $this->needsCurriculumPosition($get('section_ids') ?? []))
                    ->helperText('The selected subjects span curriculum terms. Choose the term that defines the normal unit load.'),
            ])
            ->action(function (array $data): void {
                try {
                    $proposal = app(PrepareRegistrationProposal::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        array_map('intval', $data['section_ids']),
                        (int) $data['case_version'],
                        curriculumPosition: $data['curriculum_position'] ?? null,
                    );
                    try {
                        app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $this->actor());
                        $this->record = $this->getRecord()->refresh();
                        Notification::make()->title('Subjects saved and seats reserved')->success()->send();
                    } catch (ValidationException|CalendarGateViolation $reservationException) {
                        $this->record = $this->getRecord()->refresh();
                        $reason = $reservationException instanceof ValidationException
                            ? collect($reservationException->errors())->flatten()->first()
                            : $reservationException->getMessage();
                        Notification::make()
                            ->title('Subjects saved for review')
                            ->body($reason ?: 'Seats could not be reserved yet. Review the subjects and reserve seats when ready.')
                            ->warning()
                            ->send();
                    }
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Subjects were not saved', $exception);
                }
            });
    }

    /**
     * #103: subjects TALA suggests for this Individually Advised case (nothing reserved yet).
     *
     * @return array<string, mixed>|null
     */
    public function advisedSuggestion(): ?array
    {
        $case = $this->getRecord();
        $key = $case->id.':'.$case->lock_version.':'.$case->current_proposal_version_id;

        if (! array_key_exists($key, $this->advisedSuggestions)) {
            $this->advisedSuggestions[$key] = app(AdvisedSubjectSuggestion::class)->forCase($case);
        }

        return $this->advisedSuggestions[$key];
    }

    public function approveSuggestedSubjectsAction(): Action
    {
        return Action::make('approveSuggestedSubjects')
            ->label('Approve subjects')
            ->icon('heroicon-o-check')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-check-circle')
            ->modalIconColor('primary')
            ->modalHeading('Approve these subjects?')
            ->modalDescription('TALA reserves a seat in each class and sends the case to Accounting for the assessment. The subjects go to the student once the assessment is recorded.')
            ->modalSubmitActionLabel('Approve and reserve seats')
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->visible(fn (): bool => ($this->advisedSuggestion()['section_ids'] ?? []) !== []
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->action(function (): void {
                $suggestion = $this->advisedSuggestion();
                if (($suggestion['section_ids'] ?? []) === []) {
                    return;
                }

                try {
                    $proposal = app(PrepareRegistrationProposal::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        $suggestion['section_ids'],
                        (int) $this->getRecord()->lock_version,
                        curriculumPosition: $suggestion['curriculum_position'],
                    );
                } catch (Throwable $exception) {
                    $this->failure('Subjects were not approved', $exception);

                    return;
                }

                try {
                    app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $this->actor());
                    Notification::make()
                        ->title('Subjects approved and seats reserved')
                        ->body('The case is now with Accounting for the assessment.')
                        ->success()
                        ->send();
                } catch (ValidationException|CalendarGateViolation $reservationException) {
                    $reason = $reservationException instanceof ValidationException
                        ? collect($reservationException->errors())->flatten()->first()
                        : $reservationException->getMessage();
                    Notification::make()
                        ->title('Subjects approved; seats not reserved yet')
                        ->body($reason ?: 'Review the subjects and reserve seats when ready.')
                        ->warning()
                        ->send();
                }

                $this->advisedSuggestions = [];
                $this->record = $this->getRecord()->refresh();
                $this->redirectToEnrollment();
            });
    }

    /**
     * Why automatic preparation has not prepared this regular case yet.
     *
     * @return array{reason: string, resolved: bool}|null
     */
    public function regularPreparationBlocker(): ?array
    {
        $case = $this->getRecord();
        $key = $case->id.':'.$case->lock_version.':'.$case->current_proposal_version_id;

        if (! array_key_exists($key, $this->regularPreparationBlockers)) {
            $this->regularPreparationBlockers[$key] = app(RetryStandardRegistrationPreparation::class)->blocker($case);
        }

        return $this->regularPreparationBlockers[$key];
    }

    public function canSwitchBlockedRegularToAdvised(): bool
    {
        return $this->actor()->can('confirmPlacement', $this->getRecord())
            && app(RetryStandardRegistrationPreparation::class)->canSwitchToAdvised($this->getRecord());
    }

    public function switchToAdvisedSubjectsAction(): Action
    {
        return Action::make('switchToAdvisedSubjects')
            ->label('Advise subjects instead')
            ->icon('heroicon-o-clipboard-document-list')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Switch to individually advised subjects?')
            ->modalDescription('TALA will switch this enrollment from standard block preparation to Registrar advising, suggest the eligible subjects this student can take now, and list blocked subjects separately so you can approve or adjust them.')
            ->modalSubmitActionLabel('Switch to advised subjects')
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->visible(fn (): bool => $this->canSwitchBlockedRegularToAdvised())
            ->action(function (): void {
                try {
                    $switched = app(SwitchBlockedStandardEnrollmentToAdvised::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        (int) $this->getRecord()->lock_version,
                    );
                    $this->regularPreparationBlockers = [];
                    $this->advisedSuggestions = [];
                    $this->record = $switched;

                    Notification::make()
                        ->title('Switched to individually advised subjects')
                        ->body('Review the suggested eligible subjects below or choose subjects manually.')
                        ->success()
                        ->send();

                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Could not switch to advised subjects', $exception);
                }
            });
    }

    public function retryAutomaticPreparationAction(): Action
    {
        return Action::make('retryAutomaticPreparation')
            ->label('Retry automatic preparation')
            ->icon('heroicon-o-arrow-path')
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->visible(fn (): bool => $this->regularPreparationBlocker() !== null
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->action(function (): void {
                try {
                    $service = app(RetryStandardRegistrationPreparation::class);
                    $prepared = $service->retry($this->getRecord(), $this->actor());
                    $this->record = $prepared;
                    $this->regularPreparationBlockers = [];

                    if ($service->wasSentToStudent($prepared)) {
                        Notification::make()
                            ->title('Subjects prepared and sent to the student')
                            ->body('Seats are reserved, the subjects are confirmed and the assessment is ready. Payment completes enrollment.')
                            ->success()
                            ->send();
                        $this->redirectToEnrollment();

                        return;
                    }

                    Notification::make()
                        ->title('Still not prepared')
                        ->body($service->blocker($prepared)['reason'] ?? 'Automatic preparation did not finish. Choose the subjects manually.')
                        ->warning()
                        ->send();
                } catch (Throwable $exception) {
                    $this->failure('Automatic preparation did not run', $exception);
                }
            });
    }

    /** @return array<string, mixed>|null */
    public function preparingIrregularReview(): ?array
    {
        $case = $this->getRecord();
        if ($case->studentProfile === null) {
            return null;
        }

        return app(IrregularStudentReasons::class)->forStudent($case->studentProfile, $case->term);
    }

    /** #99 Scope 11: the student's irregular application waiting for this Registrar. */
    private function submittedIrregularRequest(): ?IrregularEnrollmentRequest
    {
        return IrregularEnrollmentRequest::query()
            ->where('enrollment_id', $this->getRecord()->id)
            ->where('state', IrregularEnrollmentRequest::StateSubmitted)
            ->first();
    }

    public function returnIrregularRequestAction(): Action
    {
        return Action::make('returnIrregularRequest')
            ->label('Return for correction')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar) && $this->submittedIrregularRequest() !== null)
            ->modalHeading('Return the irregular application')
            ->modalDescription('The student can edit their subjects and submit again.')
            ->schema([
                Textarea::make('return_reason')->label('What should the student correct?')->required()->rows(3)->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Return to student')
            ->action(function (array $data): void {
                $request = $this->submittedIrregularRequest();
                abort_unless($request instanceof IrregularEnrollmentRequest, 404);
                try {
                    app(ReturnIrregularEnrollmentRequest::class)->execute($request, $this->actor(), (string) $data['return_reason']);
                    Notification::make()->title('Application returned to the student')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('The application was not returned', $exception);
                }
            });
    }

    public function downloadIrregularDocumentsAction(): Action
    {
        return Action::make('downloadIrregularDocuments')
            ->label('Download supporting documents')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->link()
            ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->action(function () {
                $request = IrregularEnrollmentRequest::query()->where('enrollment_id', $this->getRecord()->id)->first();
                $paths = collect($request?->supporting_documents ?? [])
                    ->filter(fn (mixed $path): bool => $this->isSafeIrregularDocumentPath($path))
                    ->values();
                abort_if($paths->isEmpty(), 404);
                if ($paths->count() === 1) {
                    return Storage::disk('local')->download((string) $paths->first());
                }

                $baseTempPath = tempnam(sys_get_temp_dir(), 'irreg');
                abort_if($baseTempPath === false, 500);
                $zipPath = $baseTempPath.'.zip';

                if (! @rename($baseTempPath, $zipPath)) {
                    @unlink($baseTempPath);
                }

                $zip = new \ZipArchive;

                if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                    @unlink($zipPath);
                    abort(500);
                }

                $paths->each(fn (string $path) => $zip->addFile(Storage::disk('local')->path($path), basename($path)));
                $zip->close();

                return response()->download($zipPath, 'irregular-application-'.$this->getRecord()->id.'.zip')->deleteFileAfterSend(true);
            });
    }

    private function isSafeIrregularDocumentPath(mixed $path): bool
    {
        if (! is_string($path) || $path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
            return false;
        }

        if (! str_starts_with($path, 'irregular-requests/') || str_contains($path, '..')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        if (! Storage::disk('local')->exists($path)) {
            return false;
        }

        $root = realpath(Storage::disk('local')->path('irregular-requests'));
        $resolved = realpath(Storage::disk('local')->path($path));

        if ($root === false || $resolved === false) {
            return false;
        }

        return str_starts_with($resolved, $root.DIRECTORY_SEPARATOR);
    }

    public function recordGraduatingOverloadAuthorityAction(): Action
    {
        return Action::make('recordGraduatingOverloadAuthority')
            ->label('Record overload approval')
            ->icon('heroicon-o-document-check')
            ->modalHeading('Record overload approval')
            ->modalDescription('Record the school’s existing approval for these subjects. This does not grant approval.')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalSubmitActionLabel('Record approval')->modalCancelActionLabel('Keep under review')
            ->fillForm(fn (): array => ['proposal_id' => $this->getRecord()->current_proposal_version_id, 'reviewed_source' => $this->overloadFingerprint()])
            ->modalContent(fn () => view('filament.admin.enrollments.review-source-context', ['review' => $this->registrarReviewData()]))
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar)
                && $this->getRecord()->studentProfile?->academic_standing === StudentProfile::StandingGraduationCandidate
                && $this->getRecord()->currentProposalVersion?->state === RegistrationProposalVersion::StateDraft
                && data_get($this->getRecord()->currentProposalVersion->source_snapshot, 'unit_load.requires_graduating_overload') === true)
            ->schema([
                Hidden::make('proposal_id')->required(),
                Hidden::make('reviewed_source')->required(),
                TextInput::make('authority_reference')
                    ->label('External approval memo or reference')
                    ->placeholder('e.g., Memo 2026-014 or approving office')
                    ->required()
                    ->maxLength(255),
                DatePicker::make('authority_date')
                    ->label('External approval date')
                    ->required()
                    ->maxDate(fn (): string => DisplayDate::todayString())
                    ->validationMessages([
                        'before_or_equal' => 'External approval date cannot be in the future.',
                    ])
                    ->helperText('Date signed on the external approval. Your account, time, and reviewed subjects are recorded automatically.'),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Recorded automatically by']),
            ])
            ->action(function (array $data): void {
                try {
                    if (! hash_equals($this->overloadFingerprint(), (string) $data['reviewed_source']) || (int) $data['proposal_id'] !== (int) $this->getRecord()->fresh()->current_proposal_version_id) {
                        throw ValidationException::withMessages(['proposal_id' => 'The reviewed proposal or current curriculum load changed. Review it again before recording approval.']);
                    }
                    app(RecordGraduatingOverloadAuthority::class)->execute(
                        RegistrationProposalVersion::query()->where('enrollment_id', $this->getRecord()->id)->findOrFail($data['proposal_id']),
                        $this->actor(),
                        [
                            'authority_reference' => $data['authority_reference'],
                            'authority_date' => $data['authority_date'],
                        ],
                    );
                    $this->record = $this->getRecord()->refresh();
                    Notification::make()
                        ->title('Graduating overload authority recorded')
                        ->body('The authority applies only to this exact Draft proposal and unit-load check.')
                        ->success()
                        ->send();
                } catch (Throwable $exception) {
                    $this->failure('Graduating overload authority was not recorded', $exception);
                }
            });
    }

    public function issueProposalAction(): Action
    {
        return Action::make('issueProposal')
            ->label('Send subjects')
            ->icon('heroicon-o-paper-airplane')
            ->modal(false)
            ->visible(fn (): bool => $this->getRecord()->currentProposalVersion?->state === RegistrationProposalVersion::StateDraft
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->action(function (): void {
                try {
                    $proposal = $this->reviewedProposalVersionId === null ? null : $this->getRecord()->proposalVersions()->find($this->reviewedProposalVersionId);
                    if ($proposal === null || (int) $this->getRecord()->fresh()->current_proposal_version_id !== $this->reviewedProposalVersionId) {
                        throw ValidationException::withMessages(['proposal' => 'The reviewed subjects changed. Open the current proposal before sending it.']);
                    }
                    $sent = app(IssueRegistrationProposal::class)->execute($proposal, $this->actor());
                    $this->record = $this->getRecord()->refresh();
                    Notification::make()
                        ->title($sent->state === RegistrationProposalVersion::StateConfirmed ? 'Subjects sent and confirmed' : 'Subjects sent for confirmation')
                        ->success()
                        ->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Subjects were not sent', $exception);
                }
            });
    }

    public function recordAssistedConfirmationAction(): Action
    {
        return Action::make('recordAssistedConfirmation')
            ->label('Record confirmation')
            ->icon('heroicon-o-check')
            ->modalHeading('Record student confirmation')
            ->modalDescription('Record only confirmation the student has already given for these reviewed subjects. Once payment is cleared, TALA enrolls the student automatically.')
            ->modalSubmitActionLabel('Record confirmation')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->visible(fn (): bool => $this->getRecord()->currentProposalVersion?->state === RegistrationProposalVersion::StateIssued
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->modalCancelActionLabel('Keep for review')
            ->modalContent(fn () => $this->pendingAdjustment() ? view('filament.admin.enrollments.change-confirmation-context', $this->adjustmentViewData()) : view('filament.admin.enrollments.confirmation-context', [
                'case' => $this->getRecord(), 'proposal' => $this->getRecord()->currentProposalVersion,
            ]))
            ->schema([
                Hidden::make('proposal_id')->default(fn (): ?int => $this->getRecord()->current_proposal_version_id)->required(),
            ])
            ->action(function (array $data): void {
                try {
                    app(ConfirmRegistrationProposal::class)->execute(
                        RegistrationProposalVersion::query()->where('enrollment_id', $this->getRecord()->id)->findOrFail($data['proposal_id']),
                        $this->getRecord()->credentialUser,
                        $this->actor(),
                        null,
                    );
                    $this->record = $this->getRecord()->refresh();
                    Notification::make()->title('Assisted confirmation recorded')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Confirmation was not recorded', $exception);
                }
            });
    }

    public function placeProposalAction(): Action
    {
        return Action::make('placeProposal')
            ->label('Reserve seats')
            ->icon('heroicon-o-map-pin')
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeInProgress && in_array($this->getRecord()->currentProposalVersion?->state, [RegistrationProposalVersion::StateDraft, RegistrationProposalVersion::StateIssued, RegistrationProposalVersion::StateConfirmed], true)
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->modal(false)
            ->authorize(fn (): bool => $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->action(function (): void {
                try {
                    $proposal = $this->reviewedProposalVersionId === null ? null : $this->getRecord()->proposalVersions()->find($this->reviewedProposalVersionId);
                    if ($proposal === null || (int) $this->getRecord()->fresh()->current_proposal_version_id !== $this->reviewedProposalVersionId) {
                        throw ValidationException::withMessages(['proposal' => 'The reviewed subjects changed. Open the current proposal before reserving seats.']);
                    }
                    app(PlaceRegistrationProposal::class)->execute(
                        $proposal,
                        $this->actor(),
                    );
                    $this->record = $this->getRecord()->refresh();
                    Notification::make()->title('Seats reserved')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Seats were not reserved', $exception);
                }
            });
    }

    public function resolveImpactReviewAction(): Action
    {
        return Action::make('resolveImpactReview')
            ->label('Record review outcome')
            ->icon('heroicon-o-clipboard-document-check')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->modalHeading('Record review outcome')->modalSubmitActionLabel('Record outcome')->modalCancelActionLabel('Keep under review')
            ->modalDescription('Record this source review only. It changes no academic result, registration or published timetable; any required correction is performed in its owning task.')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->fillForm(function (): array {
                $ids = array_keys($this->openImpactReviewOptions());
                $id = $ids[0] ?? null;

                return ['event_id' => $id, 'reviewed_source' => $this->impactFingerprint($id)];
            })
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar)
                && $this->openImpactReviewOptions() !== [])
            ->schema([
                Select::make('event_id')->label('Source change to review')->options(fn (): array => $this->openImpactReviewOptions())->live()->required()->in(fn (): array => array_keys($this->openImpactReviewOptions()))
                    ->hidden(fn (): bool => count($this->openImpactReviewOptions()) === 1)->dehydratedWhenHidden()
                    ->afterStateUpdated(fn (Set $set, mixed $state) => $set('reviewed_source', $this->impactFingerprint($state ? (int) $state : null))),
                Hidden::make('reviewed_source')->required(),
                SchemaView::make('filament.admin.enrollments.review-source-context')->viewData(fn (Get $get): array => ['review' => $this->registrarReviewData($get('event_id') ? (int) $get('event_id') : null)]),
                Select::make('timetable_outcome')
                    ->label('What happened to the registration?')
                    ->options([
                        ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement => 'Keep the current class — acknowledgement required',
                        ResolveTimetableRevisionRegistrationImpact::OutcomeRegistrationChanged => 'Subjects changed',
                        ResolveTimetableRevisionRegistrationImpact::OutcomeCaseCancelled => 'Enrollment cancelled',
                    ])
                    ->live()
                    ->visible(fn (Get $get): bool => $this->isTimetableImpactEvent($get('event_id')))
                    ->required(fn (Get $get): bool => $this->isTimetableImpactEvent($get('event_id'))),
                TextInput::make('evidence_reference')
                    ->label('Acknowledgement evidence for these meeting changes')
                    ->helperText('Record the actual acknowledgement that covers the changed meeting facts.')
                    ->visible(fn (Get $get): bool => $this->isTimetableImpactEvent($get('event_id'))
                        && $get('timetable_outcome') === ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement)
                    ->required(fn (Get $get): bool => $this->isTimetableImpactEvent($get('event_id'))
                        && $get('timetable_outcome') === ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement)
                    ->dehydratedWhenHidden()
                    ->maxLength(255),
                Textarea::make('outcome')->label('Review outcome')->helperText('Describe the review and any correction already made.')
                    ->visible(fn (Get $get): bool => ! $this->isTimetableImpactEvent($get('event_id')))
                    ->required(fn (Get $get): bool => ! $this->isTimetableImpactEvent($get('event_id')))
                    ->maxLength(2000),
            ])
            ->action(function (array $data): void {
                try {
                    $eventId = (int) $data['event_id'];
                    if (! array_key_exists($eventId, $this->openImpactReviewOptions()) || ! hash_equals($this->impactFingerprint($eventId), (string) $data['reviewed_source'])) {
                        throw ValidationException::withMessages(['event_id' => 'The reviewed source or registration changed. Open the current review again.']);
                    }
                    $event = $this->getRecord()->registrationEvents()->findOrFail($eventId);
                    if ($event->event_type === 'TimetableRevisionImpactReviewOpened') {
                        $revisionId = (int) (string) str((string) $event->authority_reference)->after('timetable-revision:');
                        app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
                            TimetableRevision::query()->findOrFail($revisionId),
                            $this->getRecord(),
                            $event,
                            $this->actor(),
                            (string) $data['timetable_outcome'],
                            $data['timetable_outcome'] === ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement
                                ? (string) ($data['evidence_reference'] ?? '') : '',
                        );
                    } else {
                        app(RecordRegistrationSourceImpactReview::class)->resolve(
                            $this->getRecord(),
                            $event,
                            $this->actor(),
                            (string) $data['outcome'],
                        );
                    }
                    Notification::make()->title('Impact review resolved')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Impact review was not resolved', $exception);
                }
            });
    }

    /**
     * Year level or curriculum term of each offered class, for the Choose subjects filters.
     *
     * @return array<string, string>
     */
    private function subjectPositionFilterOptions(string $part): array
    {
        return $this->classChoices()['sections']
            ->map(fn (Section $section): ?string => $this->subjectPosition($section)[$part])
            ->filter()
            ->unique()
            ->sort(SORT_NATURAL)
            ->mapWithKeys(fn (string $value): array => [$value => $part === 'year' && is_numeric($value) ? 'Year '.$value : $value])
            ->all();
    }

    /** @return array{year: ?string, term: ?string} */
    private function subjectPosition(Section $section): array
    {
        $entry = $section->termOffering?->curriculumEntry;

        return ['year' => filled($entry?->year_level) ? (string) $entry->year_level : null, 'term' => filled($entry?->term_label) ? (string) $entry->term_label : null];
    }

    /** Opens on the curriculum term matching the enrollment term (e.g. First Semester), when one is offered. */
    private function defaultSubjectTermFilter(): ?string
    {
        $termLabel = (string) $this->getRecord()->term?->label;

        return collect(array_keys($this->subjectPositionFilterOptions('term')))
            ->first(fn (string $curriculumTerm): bool => $termLabel !== '' && str_contains(strtolower($termLabel), strtolower($curriculumTerm)));
    }

    /**
     * Offered classes narrowed by the year and term filters. Classes already ticked stay listed so a filter never hides a choice.
     *
     * @param  list<int|string>  $selectedIds
     * @return array<int, string>
     */
    private function filteredSectionOptions(?string $year, ?string $term, array $selectedIds): array
    {
        $options = $this->sectionOptions($selectedIds);
        if (blank($year) && blank($term)) {
            return $options;
        }

        $selected = array_map('intval', $selectedIds);
        $visibleIds = $this->classChoices()['sections']
            ->filter(function (Section $section) use ($year, $term, $selected): bool {
                $position = $this->subjectPosition($section);

                return in_array((int) $section->id, $selected, true)
                    || ((blank($year) || $position['year'] === $year) && (blank($term) || $position['term'] === $term));
            })
            ->pluck('id')
            ->all();

        return array_intersect_key($options, array_flip($visibleIds));
    }

    /**
     * @param  array<int, int|string>|null  $selectedSectionIds
     * @return array<int, string>
     */
    private function sectionOptions(?array $selectedSectionIds = null): array
    {
        return app(RegistrationClassChoices::class)->sectionOptions($this->getRecord(), $selectedSectionIds, $this->classChoices());
    }

    /**
     * @return array{
     *     sections: Collection<int, Section>,
     *     meetings: Collection,
     *     reserved: Collection<int, int>,
     *     enrolled: Collection<int, int>,
     *     satisfiedCourseIds: Collection<int, int>
     * }
     */
    private function classChoices(): array
    {
        return $this->classChoiceContext ??= app(RegistrationClassChoices::class)->forCase($this->getRecord());
    }

    /** @return array<int, string> */
    private function sectionDescriptions(): array
    {
        return app(RegistrationClassChoices::class)->sectionDescriptions($this->getRecord(), $this->classChoices());
    }

    /** @param list<int|string> $sectionIds */
    private function selectedSubjectSummary(array $sectionIds): string
    {
        $sections = $this->classChoices()['sections']->whereIn('id', $sectionIds);
        $units = $sections->sum(fn (Section $section): float => (float) $section->termOffering?->courseSpecification()?->credit_units);

        return $sections->count().' '.str('subject')->plural($sections->count()).' · '.$units.' units';
    }

    /** @param list<int|string> $sectionIds */
    private function needsCurriculumPosition(array $sectionIds): bool
    {
        if ($this->getRecord()->selection_basis !== Enrollment::SelectionIndividuallyAdvised) {
            return false;
        }

        $selectedSections = $this->classChoices()['sections']->whereIn('id', $sectionIds)->values();
        if ($selectedSections->count() <= 1) {
            return false;
        }

        $curriculum = $this->resolveTargetCurriculumForSections($selectedSections);
        $curriculumEntries = $curriculum instanceof CurriculumVersion
            ? CurriculumEntry::query()
                ->with('courseSpecification.requirements')
                ->where('curriculum_version_id', $curriculum->id)
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
            : collect();
        $eligibility = app(RegistrationAcademicEligibilityQuery::class);

        return $selectedSections
            ->map(function (Section $section) use ($curriculumEntries, $eligibility): string {
                $matched = $curriculumEntries->isNotEmpty()
                    ? $eligibility->resolveCurriculumEntryFromEntries($curriculumEntries, $section->termOffering, $section)
                    : null;
                $entry = $matched ?? $section->termOffering?->curriculumEntry;

                return collect([
                    $entry?->year_level,
                    $entry?->term_label,
                    $entry?->term_type,
                ])->implode('|');
            })
            ->unique()
            ->count() > 1;
    }

    /** @param list<int|string> $sectionIds
     * @return array<string, string>
     */
    private function curriculumPositionOptions(array $sectionIds): array
    {
        $selectedSections = $this->classChoices()['sections']->whereIn('id', $sectionIds)->values();
        $curriculum = $this->resolveTargetCurriculumForSections($selectedSections);

        if ($curriculum instanceof CurriculumVersion) {
            return app(StudentUnitLoadService::class)->positionOptions($this->getRecord(), (int) $curriculum->id);
        }

        $curriculumIds = $selectedSections
            ->pluck('termOffering.curriculumEntry.curriculum_version_id')
            ->filter()
            ->unique();

        return $curriculumIds->count() === 1
            ? app(StudentUnitLoadService::class)->positionOptions($this->getRecord(), (int) $curriculumIds->first())
            : [];
    }

    /**
     * @param  Collection<int, Section>  $selectedSections
     */
    private function resolveTargetCurriculumForSections(Collection $selectedSections): ?CurriculumVersion
    {
        $case = $this->getRecord();
        $case->loadMissing(['studentProfile', 'admissionApplication', 'term']);
        $programId = $case->studentProfile?->program_id ?? $case->admissionApplication?->program_id;
        $homeCurriculumIds = $selectedSections
            ->map(fn (Section $section): ?CurriculumEntry => $section->termOffering?->curriculumEntry)
            ->filter(fn (?CurriculumEntry $entry): bool => $entry instanceof CurriculumEntry
                && ($programId === null || (int) $entry->curriculumVersion?->program_id === (int) $programId))
            ->pluck('curriculum_version_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $fallbackCurriculumId = $homeCurriculumIds->count() === 1 ? $homeCurriculumIds->first() : null;

        return app(RegistrationAcademicEligibilityQuery::class)->resolveStudentCurriculum($case, $fallbackCurriculumId);
    }

    /** @return array<int, string> */
    private function currentCourseOptions(): array
    {
        return $this->getRecord()->courseEnrollments()
            ->with('termOffering.curriculumEntry.courseSpecification.course')
            ->where('is_current', true)
            ->where('status', CourseEnrollment::StatusActive)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (CourseEnrollment $course): array => [
                $course->id => collect([
                    $course->termOffering?->course()?->code,
                    $course->section?->code,
                ])->filter()->implode(' — '),
            ])->all();
    }

    private function needsOverloadAuthority(): bool
    {
        $case = $this->getRecord();
        $proposal = $case->currentProposalVersion;
        if ($case->studentProfile?->academic_standing !== StudentProfile::StandingGraduationCandidate
            || $proposal?->state !== RegistrationProposalVersion::StateDraft
            || data_get($proposal->source_snapshot, 'unit_load.requires_graduating_overload') !== true) {
            return false;
        }
        try {
            app(StudentUnitLoadService::class)->assertProposalPermitted($case, $proposal);

            return false;
        } catch (ValidationException $exception) {
            return str_contains($exception->getMessage(), 'graduating-overload authority');
        }
    }

    private function overloadFingerprint(): string
    {
        $case = $this->getRecord()->fresh();
        $proposal = $case->currentProposalVersion;
        if ($proposal === null) {
            return '';
        }

        return hash('sha256', json_encode([$proposal->id, $proposal->content_hash, $proposal->state, app(StudentUnitLoadService::class)->currentProposalLoad($case, $proposal)], JSON_THROW_ON_ERROR));
    }

    private function proposalUnitLoadSummary(): string
    {
        $snapshot = data_get($this->getRecord()->currentProposalVersion?->source_snapshot, 'unit_load', []);
        $normal = data_get($snapshot, 'normal_total', 'Unavailable');
        $requested = data_get($snapshot, 'requested_total', 'Unavailable');
        $position = collect([
            data_get($snapshot, 'year_level'),
            data_get($snapshot, 'term_label'),
        ])->filter()->implode(' — ');

        return "Applicable curriculum term: {$position}. Normal total: {$normal} units. Requested total: {$requested} units. Verify the exact Draft proposal before recording its external authority.";
    }
}
