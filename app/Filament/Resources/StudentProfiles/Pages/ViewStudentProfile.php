<?php

namespace App\Filament\Resources\StudentProfiles\Pages;

use App\Actions\Academics\AcademicEnrollmentGuidance;
use App\Actions\Academics\CertificateOfGradesProjection;
use App\Actions\Academics\CumulativeGwaProjection;
use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\TermWeightedAverageProjection;
use App\Actions\Admissions\AdmissionPaperChecklist;
use App\Actions\Enrollment\CorrectRegistrationCreditEvaluation;
use App\Actions\Enrollment\EnrollmentAcademicContextResolver;
use App\Actions\Enrollment\RecordStudentSection;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\StudentProfiles\CohortGradeMatrixService;
use App\Actions\StudentProfiles\RecordPriorAcademicCredits;
use App\Actions\StudentProfiles\RecordStudentProfileCorrection;
use App\Actions\StudentProfiles\StudentAccountActivation;
use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Filament\Resources\GradeRosters\Tables\ReleasedResultsTable;
use App\Filament\Resources\StudentLifecycleChanges\StudentLifecycleChangeResource;
use App\Filament\Resources\StudentProfiles\IrregularReviewActions;
use App\Filament\Resources\StudentProfiles\RelationManagers\ChecklistItemsRelationManager;
use App\Filament\Resources\StudentProfiles\RelationManagers\HoldsRelationManager;
use App\Filament\Resources\StudentProfiles\StudentAcademicActions;
use App\Filament\Resources\StudentProfiles\StudentOnboardingActions;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Filament\Support\AdmissionPaperFields;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\ExternalCompetencyRequirement;
use App\Models\Hold;
use App\Models\PriorAcademicCredit;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ViewStudentProfile extends ViewRecord
{
    use HasAcademicOversightReturn;

    protected static string $resource = StudentProfileResource::class;

    #[Url]
    public string $viewTab = 'academic-progress';

    #[Locked]
    public bool $openedFromGradesWorkspace = false;

    #[Locked]
    public ?int $reviewedCreditEvaluationId = null;

    /** @var array<string, mixed> */
    #[Url]
    public array $queue = [];

    #[Url(history: true)]
    public string $recordTab = 'overview';

    #[Url]
    public ?int $academicTerm = null;

    #[Url]
    public ?string $academicPeriod = null;

    #[Url]
    public string $academicSearch = '';

    #[Url]
    public int $academicPage = 1;

    #[Url]
    public int|string|null $academicResult = null;

    #[Url]
    public ?int $enrollment = null;

    #[Url]
    public ?int $historyTerm = null;

    #[Url]
    public string $historyType = '';

    #[Url]
    public int $historyPage = 1;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->queue = StudentProfileResource::academicQueueParameters($this->queue);
        $this->openedFromGradesWorkspace = \Filament\Support\original_request()->query('viewTab') === 'academic-progress'
            || $this->queue !== [];
        $this->viewTab = 'academic-progress';
    }

    public function getTitle(): string
    {
        return collect([$this->record->first_name, $this->record->middle_name, $this->record->last_name])->filter()->implode(' ');
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function getHeading(): string
    {
        return '';
    }

    public function activeRecordTab(): string
    {
        return in_array($this->recordTab, ['overview', 'academic', 'enrollment', 'history', 'requirements'], true)
            ? $this->recordTab : 'overview';
    }

    public function selectRecordTab(string $tab): void
    {
        $this->recordTab = in_array($tab, ['overview', 'academic', 'enrollment', 'requirements', 'history'], true)
            ? $tab : 'overview';
    }

    public function getBreadcrumbs(): array
    {
        if ($this->isAcademicHeadReader()) {
            return [
                ...$this->academicOversightBreadcrumb(),
                StudentProfileResource::getUrl('index', [
                    ...$this->oversightQueryParameters(),
                    ...($this->openedFromGradesWorkspace
                        ? ['viewTab' => 'academic-progress', ...StudentProfileResource::academicQueueParameters($this->queue)]
                        : []),
                ]) => 'Student Academic Records',
                $this->getTitle(),
            ];
        }

        if (GradesAndCompletion::canAccess()) {
            return [
                GradesAndCompletion::getUrl() => 'Grades & Records',
                GradesAndCompletion::getUrl(['viewTab' => 'academic-progress', ...StudentProfileResource::academicQueueParameters($this->queue)]) => 'Student records',
                $this->getTitle(),
            ];
        }

        if (! $this->openedFromGradesWorkspace) {
            return [
                StudentProfileResource::getUrl('index') => 'Student records',
                $this->getTitle(),
            ];
        }

        return [
            StudentProfileResource::getUrl('index', ['viewTab' => 'academic-progress', ...StudentProfileResource::academicQueueParameters($this->queue)]) => 'Student records',
            $this->getTitle(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.admin.student-profiles.profile')]);
    }

    public function requirements(Schema $schema): Schema
    {
        return $schema->components(collect($this->getCachedRelationManagers())
            ->filter(fn (string $manager): bool => ($manager === ChecklistItemsRelationManager::class && $this->requirementsProfile['hasChecklist'])
                || ($manager === HoldsRelationManager::class && $this->requirementsProfile['hasHolds']))
            ->map(fn (string $manager): Livewire => Livewire::make($manager, [
                'ownerRecord' => $this->getRecord(), 'pageClass' => static::class,
                ...$manager::getDefaultProperties(),
            ])->key($manager))->all());
    }

    protected function getHeaderActions(): array
    {
        return $this->isAcademicHeadReader()
            ? [$this->returnToOversightAction()]
            : [];
    }

    public function recordCorrectionAction(): Action
    {
        return Action::make('recordCorrection')
            ->label('Record factual correction')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->isRegistrarActor())
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading('Record factual correction')
            ->modalDescription('Record an institutional factual correction to this Student Profile. Prior issued outputs remain unchanged.')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Save correction')
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('first_name')->default(fn (): string => $this->studentProfile()->first_name)->required()->maxLength(255),
                    TextInput::make('middle_name')->default(fn (): ?string => $this->studentProfile()->middle_name)->maxLength(255),
                    TextInput::make('last_name')->default(fn (): string => $this->studentProfile()->last_name)->required()->maxLength(255),
                    DatePicker::make('birth_date')->default(fn () => $this->studentProfile()->birth_date)->native(false),
                    TextInput::make('prior_identifier')->label('LRN / Prior-Education Identifier')->default(fn (): ?string => $this->studentProfile()->prior_identifier)->maxLength(255),
                    Select::make('entry_term_id')
                        ->label('Entry Term')
                        ->options(fn (): array => Term::query()->orderByDesc('starts_on')->pluck('label', 'id')->all())
                        ->default(fn (): ?int => $this->studentProfile()->entry_term_id)
                        ->searchable(),
                    Select::make('entry_academic_year_id')
                        ->label('Entry Academic Year (Batch)')
                        ->options(fn (): array => AcademicYear::query()->orderByDesc('starts_on')->orderByDesc('id')->pluck('label', 'id')->all())
                        ->default(fn (): ?int => $this->studentProfile()->entry_academic_year_id)
                        ->searchable(),
                    TextInput::make('email')->default(fn (): ?string => $this->studentProfile()->email)->email()->maxLength(255),
                    TextInput::make('phone')->default(fn (): ?string => $this->studentProfile()->phone)->maxLength(255),
                ]),
                Textarea::make('address')->default(fn (): ?string => $this->studentProfile()->address)->maxLength(2000),
                Textarea::make('reason')->required()->maxLength(2000),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                $record = $this->studentProfile();
                abort_unless($actor instanceof User, 403);

                app(RecordStudentProfileCorrection::class)->execute(
                    $record,
                    collect($data)->except(['reason'])->all(),
                    $actor,
                    (string) $data['reason'],
                );
                $record->refresh();
                unset($this->academicProfile);

                Notification::make()
                    ->title('Student Profile correction recorded')
                    ->body('The factual correction is attributable and prior issued outputs remain unchanged.')
                    ->success()
                    ->send();
            });
    }

    public function correctCreditingAction(): Action
    {
        return Action::make('correctCrediting')
            ->label('Correct crediting')
            ->icon('heroicon-o-academic-cap')
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => auth()->user() instanceof User && auth()->user()->canAuthenticate() && auth()->user()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => auth()->user() instanceof User && auth()->user()->canAuthenticate() && auth()->user()->hasRole(User::StaffRoleRegistrar)
                && RegistrationCreditEvaluation::effectiveForStudent($this->studentProfile()) !== null)
            ->modalHeading('Correct transfer crediting')
            ->modalDescription('Record a corrected crediting. It counts immediately for the study plan, enrollment and TOR; the earlier crediting stays in history. Subjects already passed or being taken at SIA are marked.')
            ->modalWidth(Width::Screen)->extraModalWindowAttributes(['class' => 'tala-crediting-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Save crediting')
            ->fillForm(function (): array {
                $current = RegistrationCreditEvaluation::effectiveForStudent($this->studentProfile());
                $this->reviewedCreditEvaluationId = $current?->id;

                return [
                    'same_curriculum' => TransferCreditingForm::sameCurriculumState($current),
                    'rows' => TransferCreditingForm::rowsState($current?->curriculum_version_id, $current, $current?->same_curriculum === true),
                    'assessed_year_level' => $current?->assessed_year_level,
                    'authority_reference' => null,
                    'approved_on' => null,
                ];
            })
            ->schema(fn (): array => TransferCreditingForm::withTorPreview(
                TransferCreditingForm::components(fn (): ?int => $this->studentProfile()->curriculum_version_id, $this->studentProfile()),
                RegistrationCreditEvaluation::effectiveForStudent($this->studentProfile())?->enrollment?->admissionApplication,
            ))
            ->action(function (array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $lines = TransferCreditingForm::creditLines($data);
                try {
                    app(CorrectRegistrationCreditEvaluation::class)->execute($this->studentProfile(), $actor, $lines,
                        TransferCreditingForm::sameCurriculum($data), (string) $data['authority_reference'],
                        CarbonImmutable::parse($data['approved_on']), (int) $this->reviewedCreditEvaluationId,
                        TransferCreditingForm::assessedYearLevel($data));
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Crediting was not saved')->body(collect($exception->errors())->flatten()->first())->send();
                    $action->halt();
                }
                unset($this->academicProfile);
                Notification::make()->success()->title('Crediting corrected')
                    ->body(count($lines) === 0 ? 'No subjects are credited now.' : count($lines).' subject(s) credited.')->send();
            });
    }

    private function studentProfile(): StudentProfile
    {
        $record = $this->getRecord();
        abort_unless($record instanceof StudentProfile, 404);

        return $record;
    }

    public function recordAcademicDecisionAction(): Action
    {
        return StudentAcademicActions::recordAcademicDecision($this->record)
            ->visible(fn (): bool => $this->isRegistrarActor())
            ->authorize(fn (): bool => $this->isRegistrarActor());
    }

    public function confirmIrregularAction(): Action
    {
        return IrregularReviewActions::confirm(fn (): StudentProfile => $this->studentProfile())
            ->after(function (): void {
                $this->record->refresh();
                unset($this->irregularReview, $this->academicProfile);
            });
    }

    public function keepRegularAction(): Action
    {
        return IrregularReviewActions::keepRegular(fn (): StudentProfile => $this->studentProfile())
            ->after(function (): void {
                $this->record->refresh();
                unset($this->irregularReview, $this->academicProfile);
            });
    }

    public function restoreRegularAction(): Action
    {
        return IrregularReviewActions::restoreRegular(fn (): StudentProfile => $this->studentProfile())
            ->after(function (): void {
                $this->record->refresh();
                unset($this->irregularReview, $this->academicProfile);
            });
    }

    /**
     * Irregular status and its named reasons for the Registrar record view (#99 Scope 11).
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function irregularReview(): array
    {
        $reasons = app(IrregularStudentReasons::class);
        $student = $this->studentProfile();
        $review = $reasons->forStudent($student);

        return [
            ...$review,
            'needs_review' => $reasons->needsReview($student),
            'is_missing_failure_origin' => $reasons->isMissingFailureOrigin($student, $review),
        ];
    }

    public function showPriorRecordGuidance(): bool
    {
        return $this->isRegistrarActor() && $this->needsInitialPriorRecord();
    }

    public function showMissingIrregularOriginGuidance(): bool
    {
        if (! $this->isRegistrarActor() || $this->studentProfile()->curriculum_version_id === null) {
            return false;
        }

        return (bool) ($this->irregularReview['is_missing_failure_origin'] ?? false);
    }

    public function recordExternalCompetencyAction(): Action
    {
        return StudentAcademicActions::make($this->record)[0]
            ->visible(fn (): bool => $this->isRegistrarActor() && $this->hasExternalRequirement())
            ->authorize(fn (): bool => $this->isRegistrarActor());
    }

    private function hasExternalRequirement(): bool
    {
        return ExternalCompetencyRequirement::query()->applicableTo($this->record)->exists();
    }

    public function recordPriorSubjectsAction(): Action
    {
        return Action::make('recordPriorSubjects')
            ->label('Manage prior subjects')
            ->icon('heroicon-o-clipboard-document-list')
            ->color(fn (): string => ($this->needsInitialPriorRecord() || $this->showMissingIrregularOriginGuidance()) ? 'primary' : 'gray')
            ->size('sm')
            ->visible(fn (): bool => $this->isRegistrarActor() && $this->studentProfile()->curriculum_version_id !== null)
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading('Manage prior curriculum subjects')
            ->modalDescription('Record Passed / Credited (leave grade blank for CREDIT / TC, or enter 1.00–4.00 for GWA), Failed / INC / DRP (with Year / Term / AY origin), or Not Taken.')
            ->modalWidth(Width::FiveExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Save prior subjects')
            ->fillForm(function (): array {
                $student = $this->studentProfile();
                $groups = $this->groupedCurriculumEntries($student);
                $lockedEntryIds = $this->nativePassedCurriculumEntryIds($student);

                $activePriorByEntry = PriorAcademicCredit::query()
                    ->active()
                    ->where('student_profile_id', $student->id)
                    ->whereNotNull('curriculum_entry_id')
                    ->get()
                    ->groupBy('curriculum_entry_id');

                $latestPrior = PriorAcademicCredit::query()
                    ->active()
                    ->where('student_profile_id', $student->id)
                    ->latest('id')
                    ->first();

                $entryOutcomes = [];
                foreach ($groups as $group) {
                    /** @var CurriculumEntry $entry */
                    foreach ($group['entries'] as $entry) {
                        $entryId = (int) $entry->id;
                        $isLocked = in_array($entryId, $lockedEntryIds, true);
                        /** @var Collection<int, PriorAcademicCredit> $priorForEntry */
                        $priorForEntry = $activePriorByEntry->get($entryId, collect());
                        $passingPrior = $priorForEntry->first(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());
                        $nonPassingPrior = $priorForEntry->first(fn (PriorAcademicCredit $credit): bool => ! $credit->isPassing());

                        $defaultYear = $this->yearLevelRank($entry->year_level);
                        $defaultYear = $defaultYear < 99 ? $defaultYear : 1;
                        $defaultTerm = self::canonicalTermLabel($entry->term_type, $entry->term_label);
                        $derivedAy = $this->derivedAcademicYearForYearLevel($student, $defaultYear);
                        $fallbackAy = $derivedAy ?? ($latestPrior?->academic_year_label && $latestPrior->academic_year_label !== 'Prior Institutional Record'
                            ? $latestPrior->academic_year_label
                            : null);

                        if ($isLocked || $passingPrior instanceof PriorAcademicCredit) {
                            $prefillPassedGrade = ($passingPrior instanceof PriorAcademicCredit
                                && ! $isLocked
                                && ! $passingPrior->isExternalTransfer()
                                && $passingPrior->result_status === PriorAcademicCredit::ResultPassed
                                && is_numeric($passingPrior->final_grade)
                                && (float) $passingPrior->final_grade >= 1.00
                                && (float) $passingPrior->final_grade <= 4.00)
                                ? number_format((float) $passingPrior->final_grade, 2, '.', '')
                                : null;

                            $existingPassingAy = $passingPrior?->academic_year_label;
                            $resolvedAy = filled($existingPassingAy) && $existingPassingAy !== 'Prior Institutional Record'
                                ? $existingPassingAy
                                : $fallbackAy;

                            $entryOutcomes['e'.$entryId] = [
                                'status' => 'passed',
                                'passed_grade' => $prefillPassedGrade,
                                'result_status' => PriorAcademicCredit::ResultFailed,
                                'final_grade' => '5.00',
                                'academic_year_label' => $resolvedAy,
                                'term_label' => $defaultTerm,
                                'year_level' => $defaultYear,
                            ];
                        } elseif ($nonPassingPrior instanceof PriorAcademicCredit) {
                            $existingDeficientAy = $nonPassingPrior->academic_year_label;
                            $resolvedAy = filled($existingDeficientAy) && $existingDeficientAy !== 'Prior Institutional Record'
                                ? $existingDeficientAy
                                : $fallbackAy;

                            $entryOutcomes['e'.$entryId] = [
                                'status' => 'deficient',
                                'passed_grade' => null,
                                'result_status' => $nonPassingPrior->result_status,
                                'final_grade' => $nonPassingPrior->effectiveResultCode(),
                                'academic_year_label' => $resolvedAy,
                                'term_label' => self::canonicalTermLabel($entry->term_type, $nonPassingPrior->term_label ?: $entry->term_label),
                                'year_level' => $nonPassingPrior->year_level ?: $defaultYear,
                            ];
                        } else {
                            $entryOutcomes['e'.$entryId] = [
                                'status' => 'not_taken',
                                'passed_grade' => null,
                                'result_status' => PriorAcademicCredit::ResultFailed,
                                'final_grade' => '5.00',
                                'academic_year_label' => $fallbackAy,
                                'term_label' => $defaultTerm,
                                'year_level' => $defaultYear,
                            ];
                        }
                    }
                }

                return [
                    'filter_search' => '',
                    'filter_year' => 'all',
                    'filter_status' => 'all',
                    'quick_credit_through' => null,
                    'quick_credited_entry_ids' => [],
                    'academic_year_label' => null,
                    'is_external_transfer' => false,
                    'source_school' => $latestPrior?->source_school,
                    'entry_outcomes' => $entryOutcomes,
                ];
            })
            ->schema(function (): array {
                $student = $this->studentProfile();
                $groups = $this->groupedCurriculumEntries($student);
                $lockedEntryIds = $this->nativePassedCurriculumEntryIds($student);
                $entryAcademicYear = $student->resolvedEntryAcademicYear();

                $activePriorByEntry = PriorAcademicCredit::query()
                    ->active()
                    ->where('student_profile_id', $student->id)
                    ->whereNotNull('curriculum_entry_id')
                    ->get()
                    ->groupBy('curriculum_entry_id');

                $allItemsMeta = [];
                $yearFilterOptions = ['all' => 'All'];
                $groupMeta = [];

                foreach ($groups as $groupKey => $group) {
                    $hasDeficient = false;
                    $hasPassingOrLocked = false;
                    $hasNotTaken = false;
                    $groupEntryIds = [];
                    $groupItemsMeta = [];

                    /** @var CurriculumEntry $entry */
                    foreach ($group['entries'] as $entry) {
                        $entryId = (int) $entry->id;
                        $groupEntryIds[] = $entryId;
                        $isLocked = in_array($entryId, $lockedEntryIds, true);
                        $priorForEntry = $activePriorByEntry->get($entryId, collect());
                        $isPassing = $isLocked || $priorForEntry->contains(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());
                        $isDeficient = ! $isPassing && $priorForEntry->contains(fn (PriorAcademicCredit $credit): bool => ! $credit->isPassing());

                        if ($isDeficient) {
                            $hasDeficient = true;
                        } elseif ($isPassing) {
                            $hasPassingOrLocked = true;
                        } else {
                            $hasNotTaken = true;
                        }

                        $yearRank = (int) $group['year_rank'];
                        if ($yearRank < 99) {
                            $yearFilterOptions[(string) $yearRank] = "Year {$yearRank}";
                        }

                        $spec = $entry->courseSpecification;
                        $searchText = Str::lower(trim(collect([
                            $spec?->course?->code,
                            $spec?->title,
                        ])->filter()->implode(' ')));

                        $meta = [
                            'id' => $entryId,
                            'y' => $yearRank,
                            'q' => $searchText,
                        ];
                        $groupItemsMeta[] = $meta;
                        $allItemsMeta[] = $meta;
                    }

                    $groupMeta[$groupKey] = [
                        'section_id' => 'prior-term-'.$groupKey,
                        'entry_ids' => $groupEntryIds,
                        'items_meta' => $groupItemsMeta,
                        'has_deficient' => $hasDeficient,
                        'has_passing_or_locked' => $hasPassingOrLocked,
                        'has_not_taken' => $hasNotTaken,
                    ];
                }

                // Expand terms with deficiencies, partially encoded terms, and the earliest untouched term
                // (or the first term if every curriculum term is already completed).
                $expandedSectionKeys = [];
                $firstNotTakenKey = null;
                foreach ($groupMeta as $groupKey => $meta) {
                    if ($meta['has_not_taken'] && $firstNotTakenKey === null) {
                        $firstNotTakenKey = $groupKey;
                    }

                    if ($meta['has_deficient'] || ($meta['has_passing_or_locked'] && $meta['has_not_taken'])) {
                        $expandedSectionKeys[$groupKey] = true;
                    }
                }
                if ($firstNotTakenKey !== null) {
                    $expandedSectionKeys[$firstNotTakenKey] = true;
                }
                if ($expandedSectionKeys === [] && $groupMeta !== []) {
                    $firstKey = array_key_first($groupMeta);
                    if ($firstKey !== null) {
                        $expandedSectionKeys[$firstKey] = true;
                    }
                }

                $allItemsJson = Js::from($allItemsMeta);
                $allSectionIdsJson = Js::from(array_values(array_map(fn (array $m): string => $m['section_id'], $groupMeta)));
                $groupSectionMetaJson = Js::from(array_values(array_map(fn (array $m): array => [
                    'id' => $m['section_id'],
                    'entryIds' => $m['entry_ids'],
                ], $groupMeta)));

                $hasActiveFilterJs = "(String(\$get('filter_search') ?? '').trim() !== '' || (String(\$get('filter_year') ?? 'all') !== '' && String(\$get('filter_year') ?? 'all') !== 'all') || (String(\$get('filter_status') ?? 'all') !== '' && String(\$get('filter_status') ?? 'all') !== 'all'))";
                $countVisibleJs = <<<JS
                    (() => {
                        const q = String(\$get('filter_search') ?? '').trim().toLowerCase();
                        const y = String(\$get('filter_year') ?? 'all') || 'all';
                        const st = String(\$get('filter_status') ?? 'all') || 'all';
                        const outcomes = \$get('entry_outcomes') || {};
                        const items = {$allItemsJson};
                        let visible = 0;
                        for (const it of items) {
                            if (y !== 'all' && String(it.y) !== y) continue;
                            const rowSt = String(outcomes['e' + it.id]?.status ?? 'not_taken');
                            if (st !== 'all' && rowSt !== st) continue;
                            if (q !== '' && !String(it.q).includes(q)) continue;
                            visible++;
                        }
                        return visible;
                    })()
                    JS;

                $termSections = [];
                foreach ($groups as $groupKey => $group) {
                    $meta = $groupMeta[$groupKey];
                    $groupEntryIds = $meta['entry_ids'];
                    $sectionId = $meta['section_id'];
                    $groupItemsJson = Js::from($meta['items_meta']);

                    $entryRows = [];

                    /** @var CurriculumEntry $entry */
                    foreach ($group['entries'] as $entry) {
                        $spec = $entry->courseSpecification;
                        $entryId = (int) $entry->id;
                        $isLocked = in_array($entryId, $lockedEntryIds, true);
                        $units = $spec?->credit_units !== null
                            ? rtrim(rtrim(number_format((float) $spec->credit_units, 2, '.', ''), '0'), '.')
                            : '0';

                        $titleLine = collect([$spec?->course?->code, $spec?->title])->filter()->implode(' · ');
                        $unitSummary = "{$units} ".((float) $units === 1.0 ? 'unit' : 'units');
                        $notes = [$unitSummary];
                        if ($isLocked) {
                            $notes[] = 'Passed in official SIA grade roster (locked)';
                        }

                        /** @var Collection<int, PriorAcademicCredit> $priorForEntry */
                        $priorForEntry = $activePriorByEntry->get($entryId, collect());
                        $nonPassingPrior = $priorForEntry->first(fn (PriorAcademicCredit $credit): bool => ! $credit->isPassing());
                        $passingPrior = $priorForEntry->first(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());

                        if ($passingPrior instanceof PriorAcademicCredit && ! $isLocked) {
                            $code = $passingPrior->effectiveResultCode();
                            $sourceTag = $passingPrior->isExternalTransfer() ? 'External transfer' : 'Pre-TALA';
                            $notes[] = "{$sourceTag} · {$code}";
                        }
                        if ($nonPassingPrior instanceof PriorAcademicCredit) {
                            $code = $nonPassingPrior->effectiveResultCode();
                            $originTerm = collect([
                                $nonPassingPrior->year_level ? 'Year '.$nonPassingPrior->year_level : null,
                                $nonPassingPrior->term_label,
                                $nonPassingPrior->academic_year_label && $nonPassingPrior->academic_year_label !== 'Prior Institutional Record'
                                    ? $nonPassingPrior->academic_year_label
                                    : null,
                            ])->filter()->implode(', ');
                            $notes[] = "Prior {$code}".($originTerm !== '' ? " ({$originTerm})" : '');
                        }

                        $defaultYear = $this->yearLevelRank($entry->year_level);
                        $defaultYear = $defaultYear < 99 ? $defaultYear : 1;
                        $derivedAy = $this->derivedAcademicYearForYearLevel($student, $defaultYear);
                        $defaultTerm = self::canonicalTermLabel($entry->term_type, $entry->term_label);
                        $periodHint = collect([
                            "Year {$defaultYear}",
                            $defaultTerm,
                            $derivedAy,
                        ])->filter()->implode(' · ');

                        $rowSearchJson = Js::from(Str::lower(trim(collect([$spec?->course?->code, $spec?->title])->filter()->implode(' '))));
                        $rowYearStr = Js::from((string) ((int) $group['year_rank']));
                        $rowShowJs = <<<JS
                            (() => {
                                const q = String(\$get('filter_search') ?? '').trim().toLowerCase();
                                const y = String(\$get('filter_year') ?? 'all') || 'all';
                                const st = String(\$get('filter_status') ?? 'all') || 'all';
                                const rowSt = String(\$get('entry_outcomes.e{$entryId}.status') ?? 'not_taken');
                                if (y !== 'all' && y !== {$rowYearStr}) return false;
                                if (st !== 'all' && rowSt !== st) return false;
                                if (q !== '' && !{$rowSearchJson}.includes(q)) return false;
                                return true;
                            })()
                            JS;

                        $entryRows[] = Group::make()
                            ->statePath('entry_outcomes.e'.$entryId)
                            ->extraAttributes([
                                'x-show' => $rowShowJs,
                                'x-cloak' => true,
                                'class' => 'border-b border-[var(--tala-edge)] pb-3 last:border-b-0 last:pb-0',
                            ])
                            ->schema([
                                Grid::make(['default' => 1, 'lg' => 12])
                                    ->extraAttributes(['class' => '[&>.fi-grid]:items-center [&>.fi-grid]:gap-3'])
                                    ->schema([
                                        Group::make([
                                            Text::make($titleLine)->weight('medium'),
                                            Text::make(implode(' · ', $notes))->size('xs')->color('gray'),
                                        ])
                                            ->gap(false)
                                            ->columnSpan(['lg' => 5]),
                                        ToggleButtons::make('status')
                                            ->hiddenLabel()
                                            ->inline()
                                            ->grouped()
                                            ->options([
                                                'passed' => 'Passed / Credited',
                                                'deficient' => 'Failed / INC / DRP',
                                                'not_taken' => 'Not Taken',
                                            ])
                                            ->colors([
                                                'passed' => 'success',
                                                'deficient' => 'danger',
                                                'not_taken' => 'gray',
                                            ])
                                            ->disabled($isLocked)
                                            ->dehydrated()
                                            ->extraFieldWrapperAttributes(['class' => 'lg:justify-items-end'])
                                            ->columnSpan(['lg' => 7]),
                                    ]),
                                ...($isLocked ? [] : [
                                    Grid::make(['default' => 1, 'md' => 2])
                                        ->visibleJs("\$get('status') === 'passed'")
                                        ->extraAttributes(['class' => 'mt-2'])
                                        ->schema([
                                            TextInput::make('passed_grade')
                                                ->label('Numeric grade (optional)')
                                                ->placeholder('Leave blank for CREDIT / TC, or enter 1.00–4.00')
                                                ->maxLength(10)
                                                ->extraInputAttributes([
                                                    'autocorrect' => 'off',
                                                    'autocapitalize' => 'characters',
                                                    'spellcheck' => 'false',
                                                ])
                                                ->rule(fn (Get $get): \Closure => static function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                                    if ($get('status') !== 'passed') {
                                                        return;
                                                    }
                                                    $clean = trim((string) ($value ?? ''));
                                                    if ($clean === '' || in_array(strtoupper($clean), ['CREDIT', 'CREDITED', 'TC'], true)) {
                                                        return;
                                                    }
                                                    if (! is_numeric($clean) || (float) $clean < 1.00 || (float) $clean > 4.00) {
                                                        $fail('Enter a passing grade from 1.00 to 4.00, or leave blank for CREDIT / TC.');
                                                    }
                                                })
                                                ->helperText(fn (Get $get): string => (bool) $get('../../is_external_transfer')
                                                    ? 'External transfer credits record as TC and are excluded from SIA Cumulative GWA.'
                                                    : 'Leave blank for CREDIT (excluded from GWA). Enter 1.00–4.00 to include in SIA Cumulative GWA.'),
                                            Text::make('Recorded period: '.$periodHint)
                                                ->size('xs')
                                                ->color('gray'),
                                        ]),
                                ]),
                                Grid::make(['default' => 1, 'sm' => 2, 'md' => 5])
                                    ->visibleJs("\$get('status') === 'deficient'")
                                    ->extraAttributes(['class' => 'mt-2'])
                                    ->schema([
                                        Select::make('result_status')
                                            ->label('Outcome')
                                            ->options([
                                                PriorAcademicCredit::ResultFailed => 'Failed (5.00)',
                                                PriorAcademicCredit::ResultInc => 'Incomplete (INC)',
                                                PriorAcademicCredit::ResultDropped => 'Dropped (DRP)',
                                            ])
                                            ->default(PriorAcademicCredit::ResultFailed)
                                            ->live()
                                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                                $set('final_grade', match ($state) {
                                                    PriorAcademicCredit::ResultInc => 'INC',
                                                    PriorAcademicCredit::ResultDropped => 'DRP',
                                                    default => '5.00',
                                                });
                                            }),
                                        TextInput::make('final_grade')
                                            ->label('Grade / Code')
                                            ->placeholder('5.00, INC, DRP')
                                            ->maxLength(20),
                                        Select::make('year_level')
                                            ->label('Origin Year')
                                            ->options(fn (): array => $this->priorYearLevelOptions($student)),
                                        Select::make('term_label')
                                            ->label('Origin Term')
                                            ->options($this->priorOriginTermOptions()),
                                        TextInput::make('academic_year_label')
                                            ->label('Origin AY')
                                            ->placeholder('e.g. AY 2024-2025')
                                            ->maxLength(120),
                                    ]),
                            ]);
                    }

                    $entryCount = $group['entries']->count();
                    $groupUnits = rtrim(rtrim(number_format((float) $group['units'], 2, '.', ''), '0'), '.');

                    $sectionMatchesJs = <<<JS
                        (() => {
                            const q = String(\$get('filter_search') ?? '').trim().toLowerCase();
                            const y = String(\$get('filter_year') ?? 'all') || 'all';
                            const st = String(\$get('filter_status') ?? 'all') || 'all';
                            const outcomes = \$get('entry_outcomes') || {};
                            const items = {$groupItemsJson};
                            return items.some((it) => {
                                if (y !== 'all' && String(it.y) !== y) return false;
                                const rowSt = String(outcomes['e' + it.id]?.status ?? 'not_taken');
                                if (st !== 'all' && rowSt !== st) return false;
                                if (q !== '' && !String(it.q).includes(q)) return false;
                                return true;
                            });
                        })()
                        JS;

                    $termSections[] = Section::make($group['label'])
                        ->id($sectionId)
                        ->key($sectionId)
                        ->description(function (Get $get) use ($entryCount, $groupUnits, $groupEntryIds): string {
                            $outcomes = (array) ($get('entry_outcomes') ?? []);
                            $passed = 0;
                            $deficient = 0;
                            foreach ($groupEntryIds as $id) {
                                $st = (string) ($outcomes['e'.$id]['status'] ?? 'not_taken');
                                if ($st === 'passed') {
                                    $passed++;
                                } elseif ($st === 'deficient') {
                                    $deficient++;
                                }
                            }
                            $notTaken = max(0, $entryCount - $passed - $deficient);

                            return collect([
                                "{$entryCount} ".Str::plural('subject', $entryCount)." · {$groupUnits} units",
                                $passed > 0 ? "{$passed} passed" : null,
                                $deficient > 0 ? "{$deficient} Failed / INC / DRP" : null,
                                $notTaken > 0 ? "{$notTaken} not taken" : null,
                            ])->filter()->implode(' · ');
                        })
                        ->compact()
                        ->collapsible()
                        ->collapsed(! isset($expandedSectionKeys[$groupKey]))
                        ->extraAlpineAttributes([
                            'x-show' => $sectionMatchesJs,
                            'x-effect' => "(() => { if ({$hasActiveFilterJs} && {$sectionMatchesJs}) { \$el.querySelector(':scope > section')?.dispatchEvent(new CustomEvent('expand')); } })()",
                            'x-cloak' => true,
                        ])
                        ->headerActions([
                            Action::make("markTermPassed_{$groupKey}")
                                ->label('Mark term Passed')
                                ->icon('heroicon-o-check-circle')
                                ->color('success')
                                ->size('xs')
                                ->outlined()
                                ->action(function (Set $set, Get $get) use ($groupEntryIds, $lockedEntryIds): void {
                                    $marked = 0;
                                    $preservedDeficient = 0;

                                    foreach ($groupEntryIds as $entryId) {
                                        if (in_array($entryId, $lockedEntryIds, true)) {
                                            continue;
                                        }

                                        $currentStatus = (string) ($get("entry_outcomes.e{$entryId}.status") ?? 'not_taken');
                                        if ($currentStatus === 'deficient') {
                                            $preservedDeficient++;

                                            continue;
                                        }

                                        if ($currentStatus !== 'passed') {
                                            $set("entry_outcomes.e{$entryId}.status", 'passed');
                                            $marked++;
                                        }
                                    }

                                    if ($preservedDeficient > 0) {
                                        Notification::make()
                                            ->info()
                                            ->title('Term subjects updated')
                                            ->body("Marked {$marked} subject(s) Passed. Preserved {$preservedDeficient} existing Failed / INC / DRP ".Str::plural('record', $preservedDeficient).'.')
                                            ->send();
                                    }
                                }),
                            Action::make("clearTerm_{$groupKey}")
                                ->label('Clear term')
                                ->icon('heroicon-o-x-circle')
                                ->color('gray')
                                ->size('xs')
                                ->outlined()
                                ->action(function (Set $set, Get $get) use ($groupEntryIds, $lockedEntryIds): void {
                                    $prevQuickIds = array_values(array_map('intval', (array) ($get('quick_credited_entry_ids') ?? [])));
                                    $clearedIds = [];

                                    foreach ($groupEntryIds as $entryId) {
                                        if (in_array($entryId, $lockedEntryIds, true)) {
                                            continue;
                                        }

                                        $set("entry_outcomes.e{$entryId}.status", 'not_taken');
                                        $set("entry_outcomes.e{$entryId}.passed_grade", null);
                                        $clearedIds[] = $entryId;
                                    }

                                    if ($prevQuickIds !== [] && $clearedIds !== []) {
                                        $set('quick_credited_entry_ids', array_values(array_diff($prevQuickIds, $clearedIds)));
                                    }
                                }),
                        ])
                        ->schema($entryRows);
                }

                $totalSubjectCount = count($allItemsMeta);
                $derivedAySummary = $entryAcademicYear !== null
                    ? collect(array_keys($yearFilterOptions))
                        ->filter(fn (string $key): bool => ctype_digit($key))
                        ->take(4)
                        ->map(fn (string $yr): string => "Year {$yr}: ".$this->derivedAcademicYearForYearLevel($student, (int) $yr))
                        ->implode(' · ')
                    : null;

                $liveSummaryHtml = new HtmlString(
                    '<div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--tala-edge)] bg-[var(--tala-surface-sunken)] px-3 py-2 text-xs text-[var(--tala-muted)]">'
                    .'<div class="flex flex-wrap items-center gap-2 font-medium text-[var(--tala-text)]" x-text="'
                    .e('(() => { const outcomes = $get(\'entry_outcomes\') || {}; const items = '.$allItemsJson.'; let p = 0, d = 0, n = 0; for (const it of items) { const s = String(outcomes[\'e\' + it.id]?.status ?? \'not_taken\'); if (s === \'passed\') p++; else if (s === \'deficient\') d++; else n++; } return `${p} Passed · ${d} Failed / INC / DRP · ${n} Not Taken`; })()')
                    .'"></div>'
                    .'<div class="flex flex-wrap items-center gap-2">'
                    .'<span x-show="'.e($hasActiveFilterJs).'" x-cloak x-text="'.e('`Showing ${'.$countVisibleJs.'} of '.$totalSubjectCount.' subjects`').'"></span>'
                    .'<button type="button" class="underline underline-offset-2 hover:text-[var(--tala-text)]" x-show="'.e($hasActiveFilterJs).'" x-cloak x-on:click="$set(\'filter_search\', \'\'); $set(\'filter_year\', \'all\'); $set(\'filter_status\', \'all\');">Clear filters</button>'
                    .'<button type="button" class="underline underline-offset-2 hover:text-[var(--tala-text)]" x-on:click="(() => { ('.e($allSectionIdsJson).').forEach((id) => window.dispatchEvent(new CustomEvent(\'expand-section\', { detail: { id } }))); })()">Expand all</button>'
                    .'<button type="button" class="underline underline-offset-2 hover:text-[var(--tala-text)]" x-on:click="(() => { const outcomes = $get(\'entry_outcomes\') || {}; ('.e($groupSectionMetaJson).').forEach((sec) => { const hasEncoded = sec.entryIds.some((id) => { const s = String(outcomes[\'e\' + id]?.status ?? \'not_taken\'); return s === \'passed\' || s === \'deficient\'; }); if (!hasEncoded) { window.dispatchEvent(new CustomEvent(\'collapse-section\', { detail: { id: sec.id } })); } }); })()">Collapse untouched</button>'
                    .'</div>'
                    .'</div>'
                );

                $filteredEmptyHtml = new HtmlString(
                    '<div x-show="'.e($hasActiveFilterJs.' && ('.$countVisibleJs.') === 0').'" x-cloak class="rounded-lg border border-[var(--tala-edge)] bg-[var(--tala-surface-sunken)] p-4 text-center text-sm text-[var(--tala-muted)]">'
                    .'<p class="font-medium text-[var(--tala-text)]">No curriculum subjects match your filter.</p>'
                    .'<button type="button" class="mt-2 inline-flex items-center rounded-md border border-[var(--tala-edge)] bg-[var(--tala-surface)] px-3 py-1.5 text-xs font-medium text-[var(--tala-text)] hover:bg-[var(--tala-surface-sunken)]" x-on:click="$set(\'filter_search\', \'\'); $set(\'filter_year\', \'all\'); $set(\'filter_status\', \'all\');">Clear filters</button>'
                    .'</div>'
                );

                return [
                    Hidden::make('term_entries'),
                    Hidden::make('quick_credited_entry_ids')->dehydrated(false),
                    Section::make('Quick-credit & filter subjects')
                        ->compact()
                        ->schema([
                            Grid::make(['default' => 1, 'md' => 2])->schema([
                                Select::make('quick_credit_through')
                                    ->label('Quick-credit all terms through (optional)')
                                    ->placeholder('None — choose by term below')
                                    ->options(fn (): array => StudentOnboardingActions::completedThroughOptions($student->curriculum_version_id))
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, Get $get, mixed $state) use ($groups, $lockedEntryIds): void {
                                        $prevQuickIds = array_values(array_map('intval', (array) ($get('quick_credited_entry_ids') ?? [])));
                                        $targetYear = null;
                                        $targetRank = null;

                                        if (filled($state)) {
                                            [$parsedYear, $parsedTermType] = StudentOnboardingActions::parseCompletedThroughValue((string) $state);
                                            if ($parsedYear !== null && $parsedTermType !== null) {
                                                $targetYear = $parsedYear;
                                                $targetRank = $this->termTypeRank($parsedTermType);
                                            }
                                        }

                                        $newQuickIds = [];
                                        $markedCount = 0;
                                        $preservedDeficientCount = 0;
                                        $revertedCount = 0;

                                        foreach ($groups as $group) {
                                            $groupYear = (int) $group['year_rank'];
                                            $groupTermRank = (int) $group['term_rank'];
                                            $withinRange = $targetYear !== null && $targetRank !== null && (
                                                $groupYear < $targetYear
                                                || ($groupYear === $targetYear && $groupTermRank <= $targetRank)
                                            );

                                            foreach ($group['entries'] as $entry) {
                                                $entryId = (int) $entry->id;
                                                if (in_array($entryId, $lockedEntryIds, true)) {
                                                    continue;
                                                }

                                                $currentStatus = (string) ($get("entry_outcomes.e{$entryId}.status") ?? 'not_taken');
                                                $wasQuickCredited = in_array($entryId, $prevQuickIds, true);

                                                if ($withinRange) {
                                                    if ($currentStatus === 'not_taken' || $currentStatus === '') {
                                                        $set("entry_outcomes.e{$entryId}.status", 'passed');
                                                        $newQuickIds[] = $entryId;
                                                        $markedCount++;
                                                    } elseif ($currentStatus === 'deficient') {
                                                        $preservedDeficientCount++;
                                                    } elseif ($wasQuickCredited) {
                                                        $newQuickIds[] = $entryId;
                                                    }
                                                } elseif ($wasQuickCredited && $currentStatus === 'passed') {
                                                    $set("entry_outcomes.e{$entryId}.status", 'not_taken');
                                                    $set("entry_outcomes.e{$entryId}.passed_grade", null);
                                                    $revertedCount++;
                                                }
                                            }
                                        }

                                        $set('quick_credited_entry_ids', $newQuickIds);

                                        if ($preservedDeficientCount > 0 || $revertedCount > 0) {
                                            $parts = [];
                                            if ($markedCount > 0) {
                                                $parts[] = "Marked {$markedCount} subject(s) Passed.";
                                            }
                                            if ($revertedCount > 0) {
                                                $parts[] = "Reverted {$revertedCount} subject(s) outside the adjusted range back to Not Taken.";
                                            }
                                            if ($preservedDeficientCount > 0) {
                                                $parts[] = "Preserved {$preservedDeficientCount} existing Failed / INC / DRP ".Str::plural('record', $preservedDeficientCount).' inside range.';
                                            }

                                            Notification::make()
                                                ->info()
                                                ->title('Quick-credit range updated')
                                                ->body(implode(' ', $parts))
                                                ->send();
                                        }
                                    })
                                    ->helperText('Marks Not Taken subjects through the chosen term as Passed / Credited. Existing Failed / INC / DRP entries are never overwritten; lowering reverts quick-credited rows outside range.'),
                                Actions::make([
                                    Action::make('markRemainingNotTaken')
                                        ->label('Mark remaining Not Taken')
                                        ->icon('heroicon-o-minus-circle')
                                        ->color('gray')
                                        ->size('sm')
                                        ->action(function (Set $set, Get $get) use ($groups, $lockedEntryIds, $groupMeta): void {
                                            $rangeState = $get('quick_credit_through');
                                            $targetYear = null;
                                            $targetRank = null;
                                            if (filled($rangeState)) {
                                                [$parsedYear, $parsedTermType] = StudentOnboardingActions::parseCompletedThroughValue((string) $rangeState);
                                                if ($parsedYear !== null && $parsedTermType !== null) {
                                                    $targetYear = $parsedYear;
                                                    $targetRank = $this->termTypeRank($parsedTermType);
                                                }
                                            }

                                            $prevQuickIds = array_values(array_map('intval', (array) ($get('quick_credited_entry_ids') ?? [])));
                                            $keptQuickIds = [];
                                            $resetCount = 0;
                                            $passedCount = 0;
                                            $deficientCount = 0;
                                            $notTakenCount = 0;

                                            foreach ($groups as $groupKey => $group) {
                                                $groupYear = (int) $group['year_rank'];
                                                $groupTermRank = (int) $group['term_rank'];
                                                $withinRange = $targetYear !== null && $targetRank !== null && (
                                                    $groupYear < $targetYear
                                                    || ($groupYear === $targetYear && $groupTermRank <= $targetRank)
                                                );
                                                $sectionHasEncoded = false;

                                                foreach ($group['entries'] as $entry) {
                                                    $entryId = (int) $entry->id;
                                                    $currentStatus = (string) ($get("entry_outcomes.e{$entryId}.status") ?? 'not_taken');
                                                    $isLocked = in_array($entryId, $lockedEntryIds, true);

                                                    if (! $isLocked && $targetYear !== null && ! $withinRange && $currentStatus === 'passed') {
                                                        $set("entry_outcomes.e{$entryId}.status", 'not_taken');
                                                        $set("entry_outcomes.e{$entryId}.passed_grade", null);
                                                        $currentStatus = 'not_taken';
                                                        $resetCount++;
                                                    } elseif (! $isLocked && ! in_array($currentStatus, ['passed', 'deficient', 'not_taken'], true)) {
                                                        $set("entry_outcomes.e{$entryId}.status", 'not_taken');
                                                        $currentStatus = 'not_taken';
                                                        $resetCount++;
                                                    }

                                                    if ($currentStatus === 'passed') {
                                                        $passedCount++;
                                                        $sectionHasEncoded = true;
                                                        if (in_array($entryId, $prevQuickIds, true)) {
                                                            $keptQuickIds[] = $entryId;
                                                        }
                                                    } elseif ($currentStatus === 'deficient') {
                                                        $deficientCount++;
                                                        $sectionHasEncoded = true;
                                                    } else {
                                                        $notTakenCount++;
                                                    }
                                                }

                                                if (! $sectionHasEncoded) {
                                                    $this->dispatch('collapse-section', id: $groupMeta[$groupKey]['section_id']);
                                                }
                                            }

                                            $set('quick_credited_entry_ids', $keptQuickIds);

                                            Notification::make()
                                                ->info()
                                                ->title('Remaining subjects confirmed Not Taken')
                                                ->body($resetCount > 0
                                                    ? "Marked {$resetCount} remaining subject(s) Not Taken ({$passedCount} Passed, {$deficientCount} Failed / INC / DRP preserved)."
                                                    : "{$notTakenCount} remaining subject(s) are Not Taken ({$passedCount} Passed, {$deficientCount} Failed / INC / DRP preserved).")
                                                ->send();
                                        }),
                                ])->key('quick_credit_actions'),
                                Toggle::make('is_external_transfer')
                                    ->label('Record newly passed subjects as external transfer credits (TC)')
                                    ->default(false)
                                    ->live()
                                    ->helperText('External transfer credits display as TC on the TOR and are excluded from SIA Cumulative GWA.'),
                                TextInput::make('source_school')
                                    ->label('Source school')
                                    ->placeholder('e.g. Prior campus or transfer institution')
                                    ->required(fn (Get $get): bool => (bool) $get('is_external_transfer'))
                                    ->maxLength(255),
                                ...(
                                    $entryAcademicYear !== null
                                        ? [
                                            Hidden::make('academic_year_label')->default(null),
                                            Text::make('Origin AY auto-derives per year level from batch '.$entryAcademicYear->label.($derivedAySummary ? " ({$derivedAySummary})" : '').'.')
                                                ->size('xs')
                                                ->color('gray')
                                                ->columnSpanFull(),
                                        ]
                                        : [
                                            TextInput::make('academic_year_label')
                                                ->label('Default Academic Year (optional)')
                                                ->placeholder('e.g. AY 2024-2025')
                                                ->helperText('Used only when this student has no Entry Academic Year batch.')
                                                ->maxLength(120)
                                                ->columnSpanFull(),
                                        ]
                                ),
                            ]),
                            Grid::make(['default' => 1, 'lg' => 12])
                                ->extraAttributes(['class' => 'mt-3 pt-3 border-t border-[var(--tala-edge)] [&>.fi-grid]:items-end [&>.fi-grid]:gap-3'])
                                ->schema([
                                    TextInput::make('filter_search')
                                        ->label('Search subject')
                                        ->placeholder('Code or title...')
                                        ->prefixIcon('heroicon-m-magnifying-glass')
                                        ->dehydrated(false)
                                        ->columnSpan(['lg' => 4]),
                                    ToggleButtons::make('filter_year')
                                        ->label('Year level')
                                        ->inline()
                                        ->grouped()
                                        ->options($yearFilterOptions)
                                        ->default('all')
                                        ->dehydrated(false)
                                        ->columnSpan(['lg' => 4]),
                                    ToggleButtons::make('filter_status')
                                        ->label('Status')
                                        ->inline()
                                        ->grouped()
                                        ->options([
                                            'all' => 'All',
                                            'passed' => 'Passed',
                                            'deficient' => 'Failed / INC / DRP',
                                            'not_taken' => 'Not Taken',
                                        ])
                                        ->colors([
                                            'all' => 'gray',
                                            'passed' => 'success',
                                            'deficient' => 'danger',
                                            'not_taken' => 'gray',
                                        ])
                                        ->default('all')
                                        ->dehydrated(false)
                                        ->columnSpan(['lg' => 4]),
                                ]),
                            Html::make($liveSummaryHtml),
                        ]),
                    Html::make($filteredEmptyHtml),
                    ...$termSections,
                ];
            })
            ->action(function (array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                $lockedEntryIds = $this->nativePassedCurriculumEntryIds($student);
                $ayLabel = filled($data['academic_year_label'] ?? null) ? (string) $data['academic_year_label'] : null;
                $sourceSchool = filled($data['source_school'] ?? null) ? (string) $data['source_school'] : null;
                $isExternalTransfer = (bool) ($data['is_external_transfer'] ?? false);

                if (is_array($data['term_entries'] ?? null) || is_array($data['selected_entry_ids'] ?? null)) {
                    $selectedIds = collect((array) ($data['term_entries'] ?? []))
                        ->flatten()
                        ->concat((array) ($data['selected_entry_ids'] ?? []))
                        ->map(fn (mixed $id): int => (int) $id)
                        ->filter(fn (int $id): bool => $id > 0)
                        ->unique()
                        ->reject(fn (int $id): bool => in_array($id, $lockedEntryIds, true))
                        ->values()
                        ->all();

                    if ($selectedIds === [] && filled($data['quick_credit_through'] ?? null)) {
                        [$yearLevel, $termType] = StudentOnboardingActions::parseCompletedThroughValue((string) $data['quick_credit_through']);
                        if ($yearLevel !== null && $termType !== null) {
                            $summary = app(RecordPriorAcademicCredits::class)->applyCompletedThroughTerm(
                                profile: $student,
                                yearLevel: $yearLevel,
                                termType: $termType,
                                actor: $actor,
                                academicYearLabel: $ayLabel,
                                sourceSchool: $sourceSchool,
                            );

                            $student->refresh();
                            unset($this->academicProfile, $this->studentTerms, $this->irregularReview);

                            Notification::make()
                                ->title('Prior cohort credits applied')
                                ->body("Recorded {$summary['created']} prior subject credit(s) through Year {$yearLevel}.")
                                ->success()
                                ->send();

                            return;
                        }
                    }

                    $summary = app(RecordPriorAcademicCredits::class)->syncChecklistCredits(
                        profile: $student,
                        selectedEntryIds: $selectedIds,
                        actor: $actor,
                        academicYearLabel: $ayLabel,
                        sourceSchool: $sourceSchool,
                        isExternalTransfer: $isExternalTransfer,
                    );

                    $student->refresh();
                    unset($this->academicProfile, $this->studentTerms, $this->irregularReview);

                    Notification::make()
                        ->title('Prior academic record updated')
                        ->body("Added {$summary['added']} and removed {$summary['revoked']} prior subject credit(s).")
                        ->success()
                        ->send();

                    return;
                }

                $outcomesByEntryId = [];
                foreach ((array) ($data['entry_outcomes'] ?? []) as $rawKey => $outcome) {
                    if (! is_array($outcome)) {
                        continue;
                    }

                    $entryId = (int) ltrim((string) $rawKey, 'e');
                    if ($entryId <= 0 || in_array($entryId, $lockedEntryIds, true)) {
                        continue;
                    }

                    $outcomesByEntryId[$entryId] = $outcome;
                }

                try {
                    $summary = app(RecordPriorAcademicCredits::class)->syncChecklistWithOutcomes(
                        profile: $student,
                        outcomesByEntryId: $outcomesByEntryId,
                        actor: $actor,
                        academicYearLabel: $ayLabel,
                        sourceSchool: $sourceSchool,
                        isExternalTransfer: $isExternalTransfer,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Prior subjects were not saved')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->send();
                    $action->halt();
                }

                $student->refresh();
                unset($this->academicProfile, $this->studentTerms, $this->irregularReview);

                Notification::make()
                    ->title('Prior academic record updated')
                    ->body("Added {$summary['added']}, updated {$summary['updated']}, and removed {$summary['revoked']} prior subject record(s).")
                    ->success()
                    ->send();
            });
    }

    public function upsertPriorCreditAction(): Action
    {
        return Action::make('upsertPriorCredit')
            ->label('Record or edit prior grade')
            ->icon('heroicon-o-plus-circle')
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->isRegistrarActor())
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading(fn (array $arguments): string => filled($arguments['prior_credit_id'] ?? null)
                ? 'Edit prior academic record'
                : 'Record prior academic grade')
            ->modalDescription('Record or update an individual Servitech pre-TALA grade or external transfer credit. Servitech numeric grades count in SIA Cumulative GWA; external transfer credits display as TC and are excluded from SIA GWA.')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Save prior record')
            ->fillForm(function (array $arguments): array {
                $student = $this->studentProfile();
                $creditId = filled($arguments['prior_credit_id'] ?? null) ? (int) $arguments['prior_credit_id'] : null;

                if ($creditId !== null) {
                    $credit = PriorAcademicCredit::query()
                        ->where('student_profile_id', $student->id)
                        ->where('state', PriorAcademicCredit::StateActive)
                        ->find($creditId);

                    if ($credit instanceof PriorAcademicCredit) {
                        $creditYear = max(1, (int) ($credit->year_level ?? 1));
                        $creditAy = filled($credit->academic_year_label) && $credit->academic_year_label !== 'Prior Institutional Record'
                            ? $credit->academic_year_label
                            : $this->derivedAcademicYearForYearLevel($student, $creditYear);

                        return [
                            'id' => $credit->id,
                            'course_specification_id' => $credit->course_specification_id,
                            'result_status' => $credit->result_status,
                            'final_grade' => $credit->final_grade ?? $credit->effectiveResultCode(),
                            'is_external_transfer' => $credit->isExternalTransfer(),
                            'source_school' => $credit->source_school,
                            'academic_year_label' => $creditAy,
                            'term_label' => $credit->term_label,
                            'year_level' => $credit->year_level,
                        ];
                    }
                }

                return [
                    'id' => null,
                    'course_specification_id' => null,
                    'result_status' => PriorAcademicCredit::ResultPassed,
                    'final_grade' => null,
                    'is_external_transfer' => false,
                    'source_school' => null,
                    'academic_year_label' => $this->derivedAcademicYearForYearLevel($student, 1),
                    'term_label' => null,
                    'year_level' => null,
                ];
            })
            ->schema(function (): array {
                $student = $this->studentProfile();

                return [
                    Hidden::make('id'),
                    Select::make('course_specification_id')
                        ->label('Subject')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => $this->priorCreditSpecificationOptions($student))
                        ->getSearchResultsUsing(fn (string $search): array => $this->priorCreditSpecificationOptions($student, $search))
                        ->getOptionLabelUsing(function (mixed $value): ?string {
                            $spec = CourseSpecification::query()->with('course')->find($value);
                            if (! $spec instanceof CourseSpecification) {
                                return null;
                            }

                            return $this->formatCourseSpecificationOption($spec);
                        })
                        ->helperText('Choose a subject from the student’s curriculum or any Active / Retired catalog course specification (Draft specifications are excluded).'),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Select::make('result_status')
                            ->label('Result status')
                            ->required()
                            ->live()
                            ->options(PriorAcademicCredit::resultStatusOptions())
                            ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                                $currentGrade = strtoupper(trim((string) ($get('final_grade') ?? '')));
                                if ($state === PriorAcademicCredit::ResultInc) {
                                    $set('final_grade', 'INC');
                                } elseif ($state === PriorAcademicCredit::ResultDropped) {
                                    $set('final_grade', 'DRP');
                                } elseif ($state === PriorAcademicCredit::ResultFailed && ($currentGrade === '' || ! is_numeric($currentGrade) || (float) $currentGrade <= 4.00)) {
                                    $set('final_grade', '5.00');
                                } elseif ($state === PriorAcademicCredit::ResultCredited && in_array($currentGrade, ['', 'INC', 'DRP', '5.00'], true)) {
                                    $set('final_grade', (bool) $get('is_external_transfer') ? 'TC' : 'CREDIT');
                                } elseif ($state === PriorAcademicCredit::ResultPassed && in_array($currentGrade, ['INC', 'DRP', '5.00', 'CREDIT', 'TC'], true)) {
                                    $set('final_grade', '');
                                }
                            }),
                        TextInput::make('final_grade')
                            ->label('Final grade / result code')
                            ->placeholder('e.g. 1.75, 5.00, CREDIT, TC, INC, DRP')
                            ->maxLength(20)
                            ->extraInputAttributes([
                                'autocorrect' => 'off',
                                'autocapitalize' => 'characters',
                                'spellcheck' => 'false',
                            ])
                            ->helperText('Numeric 1.00–4.00 (passed), 5.00 (failed), CREDIT / TC, INC, or DRP.'),
                    ]),
                    Toggle::make('is_external_transfer')
                        ->label('External transfer credit (TC — excluded from SIA Cumulative GWA)')
                        ->default(false)
                        ->live()
                        ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                            if ((bool) $state && $get('result_status') === PriorAcademicCredit::ResultCredited) {
                                $grade = strtoupper(trim((string) ($get('final_grade') ?? '')));
                                if ($grade === '' || $grade === 'CREDIT') {
                                    $set('final_grade', 'TC');
                                }
                            }
                        })
                        ->helperText('Leave off for Servitech pre-TALA records (numeric grades count in SIA GWA). Turn on for credits transferred from another school.'),
                    TextInput::make('source_school')
                        ->label('Source school')
                        ->placeholder('e.g. Previous college or university (required for external transfer)')
                        ->required(fn (Get $get): bool => (bool) $get('is_external_transfer'))
                        ->maxLength(255),
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        TextInput::make('academic_year_label')
                            ->label('Academic Year')
                            ->placeholder('e.g. AY 2023-2024')
                            ->maxLength(120),
                        TextInput::make('term_label')
                            ->label('Term label')
                            ->placeholder('e.g. First Semester')
                            ->maxLength(120),
                        Select::make('year_level')
                            ->label('Year level')
                            ->placeholder('Auto from curriculum')
                            ->options(fn (): array => $this->priorYearLevelOptions($this->studentProfile())),
                    ]),
                ];
            })
            ->action(function (array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                try {
                    $credit = app(RecordPriorAcademicCredits::class)->upsertPriorCredit($student, $data, $actor);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Prior academic record was not saved')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->send();
                    $action->halt();
                }

                $student->refresh();
                $this->academicPeriod = $credit->periodKey();
                $this->academicTerm = $credit->term_id;
                $this->academicResult = 'pc:'.$credit->id;
                unset($this->academicProfile, $this->studentTerms);

                Notification::make()
                    ->title(filled($data['id'] ?? null) ? 'Prior academic record updated' : 'Prior academic grade recorded')
                    ->body('Recorded '.$credit->effectiveResultCode().' for '.($credit->courseSpecification?->course?->code ?? 'subject').'.')
                    ->success()
                    ->send();
            });
    }

    public function settlePriorIncAction(): Action
    {
        return Action::make('settlePriorInc')
            ->label('Settle prior INC')
            ->icon('heroicon-o-check-circle')
            ->color('primary')
            ->size('sm')
            ->visible(fn (): bool => $this->isRegistrarActor())
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading('Settle pre-TALA INC record')
            ->modalDescription('Record the final completed grade (1.00–4.00) or lapsed failing grade (5.00). Cumulative GWA, study plan, and graduation readiness update immediately.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Settle INC')
            ->fillForm(fn (array $arguments): array => [
                'prior_credit_id' => filled($arguments['prior_credit_id'] ?? null) ? (int) $arguments['prior_credit_id'] : null,
                'result_status' => PriorAcademicCredit::ResultPassed,
                'final_grade' => null,
                'reason' => null,
            ])
            ->schema(function (): array {
                $student = $this->studentProfile();
                $incOptions = PriorAcademicCredit::query()
                    ->active()
                    ->where('student_profile_id', $student->id)
                    ->with('courseSpecification.course')
                    ->get()
                    ->filter(fn (PriorAcademicCredit $credit): bool => $credit->result_status === PriorAcademicCredit::ResultInc
                        || $credit->effectiveResultCode() === 'INC')
                    ->mapWithKeys(fn (PriorAcademicCredit $credit): array => [
                        $credit->id => collect([
                            $credit->courseSpecification?->course?->code,
                            $credit->courseSpecification?->title,
                            $credit->displayAcademicYearLabel(),
                        ])->filter()->implode(' · '),
                    ])
                    ->all();

                return [
                    Select::make('prior_credit_id')
                        ->label('Prior INC subject')
                        ->required()
                        ->options($incOptions),
                    Select::make('result_status')
                        ->label('Resolved outcome')
                        ->required()
                        ->live()
                        ->options([
                            PriorAcademicCredit::ResultPassed => 'Passed (1.00–4.00)',
                            PriorAcademicCredit::ResultFailed => 'Failed / Lapsed (5.00)',
                            PriorAcademicCredit::ResultCredited => 'Credited (CREDIT / TC)',
                            PriorAcademicCredit::ResultDropped => 'Dropped (DRP)',
                        ])
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            if ($state === PriorAcademicCredit::ResultFailed) {
                                $set('final_grade', '5.00');
                            } elseif ($state === PriorAcademicCredit::ResultDropped) {
                                $set('final_grade', 'DRP');
                            } elseif ($state === PriorAcademicCredit::ResultCredited) {
                                $set('final_grade', 'CREDIT');
                            }
                        }),
                    TextInput::make('final_grade')
                        ->label('Final grade')
                        ->required()
                        ->placeholder('e.g. 1.75 or 5.00')
                        ->maxLength(20)
                        ->extraInputAttributes([
                            'autocorrect' => 'off',
                            'autocapitalize' => 'characters',
                            'spellcheck' => 'false',
                        ]),
                    Textarea::make('reason')
                        ->label('Completion note (optional)')
                        ->placeholder('e.g. Completion form submitted to Registrar Office')
                        ->rows(2)
                        ->maxLength(500),
                ];
            })
            ->action(function (array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                $credit = PriorAcademicCredit::query()
                    ->where('student_profile_id', $student->id)
                    ->where('state', PriorAcademicCredit::StateActive)
                    ->findOrFail((int) $data['prior_credit_id']);

                try {
                    $settled = app(RecordPriorAcademicCredits::class)->settlePriorInc(
                        credit: $credit,
                        finalGrade: (string) $data['final_grade'],
                        actor: $actor,
                        resultStatus: filled($data['result_status'] ?? null) ? (string) $data['result_status'] : null,
                        reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Prior INC was not settled')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->send();
                    $action->halt();
                }

                $student->refresh();
                $this->academicPeriod = $settled->periodKey();
                $this->academicResult = 'pc:'.$settled->id;
                unset($this->academicProfile, $this->studentTerms);

                Notification::make()
                    ->title('Prior INC settled')
                    ->body('Updated prior record to '.$settled->effectiveResultCode().'. GWA and graduation readiness have been refreshed.')
                    ->success()
                    ->send();
            });
    }

    public function revokePriorCreditAction(): Action
    {
        return Action::make('revokePriorCredit')
            ->label('Revoke prior record')
            ->icon('heroicon-o-archive-box-x-mark')
            ->color('danger')
            ->size('sm')
            ->visible(fn (): bool => $this->isRegistrarActor())
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading('Revoke prior academic credit')
            ->modalDescription('Revoking removes this credit from active study plan, GWA, and TOR projections while preserving its immutable audit record.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Revoke record')
            ->fillForm(fn (array $arguments): array => [
                'prior_credit_id' => filled($arguments['prior_credit_id'] ?? null) ? (int) $arguments['prior_credit_id'] : null,
                'reason' => null,
            ])
            ->schema([
                Hidden::make('prior_credit_id')->required(),
                Textarea::make('reason')
                    ->label('Reason for revoking')
                    ->placeholder('Explain why this prior academic credit is being revoked.')
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                $credit = PriorAcademicCredit::query()
                    ->where('student_profile_id', $student->id)
                    ->where('state', PriorAcademicCredit::StateActive)
                    ->findOrFail((int) $data['prior_credit_id']);

                app(RecordPriorAcademicCredits::class)->revokePriorCredit(
                    credit: $credit,
                    actor: $actor,
                    reason: (string) ($data['reason'] ?? ''),
                );

                $student->refresh();
                $this->academicResult = null;
                unset($this->academicProfile, $this->studentTerms);

                Notification::make()
                    ->title('Prior academic credit revoked')
                    ->body('The prior credit was revoked and academic projections have been updated.')
                    ->success()
                    ->send();
            });
    }

    public function resendActivationAction(): Action
    {
        return Action::make('resendActivation')
            ->label('Send / Resend activation email')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->size('sm')
            ->visible(function (): bool {
                $student = $this->studentProfile();
                $student->loadMissing('user');

                return $this->isRegistrarActor() && StudentAccountActivation::canResendActivation($student);
            })
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->requiresConfirmation()
            ->modalHeading('Send activation email')
            ->modalDescription(fn (): string => 'Send a 7-day Servitech Student Hub activation link to '.($this->studentProfile()->user?->email ?? $this->studentProfile()->email ?? 'this student').'.')
            ->modalSubmitActionLabel('Send activation email')
            ->action(function (): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                $sent = app(StudentAccountActivation::class)->sendActivationEmail($student, $actor);
                $student->refresh()->loadMissing('user');
                unset($this->academicProfile);

                if ($sent) {
                    Notification::make()
                        ->title('Activation email sent')
                        ->body('A 7-day activation link was sent to '.($student->user?->email ?? $student->email).'.')
                        ->success()
                        ->send();
                } else {
                    Notification::make()
                        ->title('Activation email could not be sent')
                        ->body('Please verify mail delivery configuration or try again shortly.')
                        ->warning()
                        ->send();
                }
            });
    }

    public function correctActivationEmailAction(): Action
    {
        return Action::make('correctActivationEmail')
            ->label('Correct email & resend')
            ->icon('heroicon-o-at-symbol')
            ->color('gray')
            ->size('sm')
            ->visible(function (): bool {
                $student = $this->studentProfile();
                $student->loadMissing('user');

                return $this->isRegistrarActor() && StudentAccountActivation::canCorrectUnactivatedEmail($student);
            })
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->modalHeading('Correct email & resend activation')
            ->modalDescription('Update the email address on this unactivated student account and immediately send a fresh activation link.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Save & resend activation')
            ->fillForm(fn (): array => [
                'email' => $this->studentProfile()->user?->email ?? $this->studentProfile()->email ?? '',
            ])
            ->schema([
                TextInput::make('email')
                    ->label('Student Email')
                    ->email()
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                $student = $this->studentProfile();

                $sent = app(StudentAccountActivation::class)->correctEmailAndResend(
                    $student,
                    (string) $data['email'],
                    $actor,
                );
                $student->refresh()->loadMissing('user');
                unset($this->academicProfile);

                Notification::make()
                    ->title($sent ? 'Email updated & activation sent' : 'Email updated')
                    ->body($sent
                        ? 'Updated student email and sent a fresh activation link to '.$student->email.'.'
                        : 'Updated student email, but activation delivery returned a warning.')
                    ->status($sent ? 'success' : 'warning')
                    ->send();
            });
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function academicProfile(): array
    {
        /** @var StudentProfile $student */
        $student = $this->getRecord();
        $student->loadMissing(['user', 'program', 'curriculumVersion', 'entryAcademicYear']);
        $resolver = app(EnrollmentAcademicContextResolver::class);
        $enrollment = $resolver->currentEnrollmentForProfile($student);
        $context = $enrollment ? $resolver->forEnrollment($enrollment) : null;
        $results = $this->activeRecordTab() === 'academic'
            ? app(OfficialCourseResultProjection::class)->forStudent($student) : collect();
        $terms = $this->studentTerms;

        $periodEntries = collect();
        foreach ($terms as $term) {
            $key = 'term:'.(int) $term->id;
            $periodEntries->put($key, [
                'key' => $key,
                'label' => $this->termLabel($term),
                'short_label' => (string) $term->label,
                'term' => $term,
                'sort_key' => sprintf(
                    '%s|%d|%s|%010d',
                    $term->ends_on?->toDateString() ?? '9999-12-31',
                    CurriculumEntry::termOrderRank($term->type, $term->label),
                    $term->starts_on?->toDateString() ?? '9999-12-31',
                    (int) $term->id,
                ),
            ]);
        }

        foreach ($results as $result) {
            $key = (string) ($result['period_key'] ?? ('term:'.(int) $result['term']?->id));
            if ($periodEntries->has($key)) {
                continue;
            }

            $term = $result['term'] ?? null;
            if ($term instanceof Term) {
                $periodEntries->put($key, [
                    'key' => $key,
                    'label' => $this->termLabel($term),
                    'short_label' => (string) $term->label,
                    'term' => $term,
                    'sort_key' => sprintf(
                        '%s|%d|%s|%010d',
                        $term->ends_on?->toDateString() ?? '9999-12-31',
                        CurriculumEntry::termOrderRank($term->type, $term->label),
                        $term->starts_on?->toDateString() ?? '9999-12-31',
                        (int) $term->id,
                    ),
                ]);

                continue;
            }

            $yearLabel = $this->yearLevelDisplay($result['year_level'] ?? null);
            $ayLabel = filled($result['academic_year_label'] ?? null) ? (string) $result['academic_year_label'] : null;
            $termLabel = filled($result['period_label'] ?? null) ? (string) $result['period_label'] : 'Prior Term';
            $fullLabel = collect([$yearLabel, $ayLabel, $termLabel])->filter()->implode(' · ');

            $periodEntries->put($key, [
                'key' => $key,
                'label' => $fullLabel !== '' ? $fullLabel : $termLabel,
                'short_label' => $termLabel,
                'term' => null,
                'sort_key' => (string) ($result['period_sort_key'] ?? '0|0000'),
            ]);
        }

        $periodEntries = $periodEntries->sortByDesc('sort_key');
        $selectedPeriodKey = null;
        if ($this->academicPeriod !== null && $periodEntries->has($this->academicPeriod)) {
            $selectedPeriodKey = $this->academicPeriod;
        } elseif ($this->academicTerm !== null && $periodEntries->has('term:'.$this->academicTerm)) {
            $selectedPeriodKey = 'term:'.$this->academicTerm;
        } else {
            $selectedPeriodKey = $periodEntries->keys()->first();
        }

        $selectedPeriod = $selectedPeriodKey !== null ? $periodEntries->get($selectedPeriodKey) : null;
        $selectedTerm = $selectedPeriod['term'] ?? null;

        $periodResults = $results->filter(fn (array $result): bool => $selectedPeriodKey !== null
            && (string) ($result['period_key'] ?? ('term:'.(int) $result['term']?->id)) === $selectedPeriodKey);

        (new EloquentCollection($periodResults->pluck('course_enrollment')->filter()->all()))
            ->loadMissing(['gradeRosterRow.roster', 'gradeRosterRow.outcomeEvents.completionSubmissions']);

        $released = $periodResults->filter(fn (array $result): bool => $result['outcome_source'] !== null)
            ->map(fn (array $result): array => $this->resultLinks($result));
        $search = Str::lower(trim($this->academicSearch));
        $filtered = $released->filter(fn (array $result): bool => $search === '' || Str::contains(
            Str::lower(collect([$result['course_specification']?->course?->code, $result['course_specification']?->title])->filter()->implode(' ')), $search,
        ))->values();
        $pagedResults = $this->paginateRows($filtered, $this->academicPage, 'academicPage');

        $selectedResult = null;
        if ($this->academicResult === null) {
            $selectedResult = $pagedResults->getCollection()->first();
        } else {
            $targetKey = is_int($this->academicResult) || ctype_digit((string) $this->academicResult)
                ? 'ce:'.(int) $this->academicResult
                : (string) $this->academicResult;
            $selectedResult = $filtered->first(fn (array $result): bool => $result['result_key'] === $targetKey);
        }

        $effect = app(AcademicEnrollmentGuidance::class)->forStudent($student);
        $accountingWait = ($context['responsible_office'] ?? null) === 'Accounting Office';
        $handoff = $enrollment?->canonical_outcome === Enrollment::OutcomeInProgress ? [
            'currentOwner' => $context['responsible_office'],
            'currentTask' => $context['next_action'],
            'nextOwner' => $accountingWait ? 'Registrar' : null,
            'nextTask' => $accountingWait ? 'Continue enrollment when cleared.' : null,
        ] : null;
        $requirements = $this->activeRecordTab() === 'academic'
            ? ExternalCompetencyRequirement::query()->applicableTo($student)
                ->withCurrentResultFor($student)->orderBy('requirement_code')->get()
            : collect();

        $activePriorIncCount = $this->activeRecordTab() === 'academic'
            ? $results->filter(fn (array $result): bool => ($result['prior_credit'] ?? null) instanceof PriorAcademicCredit
                && ($result['result'] ?? null) === 'INC')->count()
            : 0;

        return [
            'student' => $student, 'enrollment' => $enrollment, 'context' => $context, 'handoff' => $handoff,
            'termOptions' => $terms->mapWithKeys(fn (Term $term): array => [$term->id => $this->termLabel($term)])->all(),
            'periodOptions' => $periodEntries->mapWithKeys(fn (array $entry): array => [$entry['key'] => $entry['label']])->all(),
            'selectedPeriodKey' => $selectedPeriodKey,
            'selectedPeriodLabel' => $selectedPeriod['label'] ?? null,
            'selectedPeriodShortLabel' => $selectedPeriod['short_label'] ?? 'No enrolled term',
            'selectedTerm' => $selectedTerm,
            'selectedTermCog' => $selectedTerm instanceof Term && $this->activeRecordTab() === 'academic'
                ? app(CertificateOfGradesProjection::class)->forStudentAndTerm($student, $selectedTerm)
                : null,
            'results' => $pagedResults,
            'selectedResult' => $selectedResult,
            'activePriorIncCount' => $activePriorIncCount,
            'termAverage' => $selectedPeriodKey !== null && $this->activeRecordTab() === 'academic'
                ? ($selectedTerm instanceof Term
                    ? app(TermWeightedAverageProjection::class)->forResults($results, $selectedTerm)
                    : app(TermWeightedAverageProjection::class)->forPeriodResults($periodResults, (string) ($selectedPeriod['short_label'] ?? 'Prior Term')))
                : null,
            'termLabel' => collect([$enrollment?->term?->label, $enrollment?->term?->academicYear?->label])->filter()->implode(' · '),
            'enrollmentUrl' => $enrollment && EnrollmentResource::canView($enrollment)
                ? EnrollmentResource::getUrl('view', ['record' => $enrollment, ...$this->oversightQueryParameters()]) : null,
            'cumulative' => $this->activeRecordTab() === 'academic' ? app(CumulativeGwaProjection::class)->forStudent($student) : null,
            'effect' => $effect,
            'guidance' => $effect['label'],
            'releasedCount' => $results->filter(fn (array $result): bool => $result['outcome_source'] !== null)->count(),
            'holds' => Hold::query()->where('student_profile_id', $student->id)->where('status', Hold::StatusActive)->get(),
            'hasEnrollments' => $this->activeRecordTab() === 'enrollment' && $student->enrollments()
                ->when($enrollment, fn ($query) => $query->whereKeyNot($enrollment->id))->exists(),
            'hasAssessments' => $this->activeRecordTab() === 'history' && Assessment::query()
                ->whereHas('enrollment', fn ($query) => $query->where('student_profile_id', $student->id))->exists(),
            'hasLifecycleChanges' => $this->activeRecordTab() === 'history' && StudentLifecycleChange::query()
                ->where('student_profile_id', $student->id)->exists(),
            'curriculum' => $this->activeRecordTab() === 'academic' && $student->curriculumVersion !== null
                ? app(CurriculumEvaluation::class)->forStudent($student) : null,
            'averages' => $this->activeRecordTab() === 'academic' ? $results->pluck('term')->filter()->unique('id')
                ->sortByDesc('ends_on')->map(fn (Term $term): array => ['term' => $term,
                    'average' => app(TermWeightedAverageProjection::class)->forResults($results, $term)]) : collect(),
            'externalRequirements' => $requirements,
        ];
    }

    /** @return Collection<int, Term> */
    #[Computed]
    public function studentTerms(): Collection
    {
        return Term::query()->whereIn('id', $this->record->enrollments()->select('term_id'))
            ->with('academicYear')->orderByDesc('starts_on')->orderByDesc('id')->get();
    }

    private function termLabel(?Term $term): string
    {
        return collect([$term?->academicYear?->label, $term?->label])->filter()->implode(' · ');
    }

    private function yearLevelDisplay(mixed $yearLevel): ?string
    {
        $raw = trim((string) ($yearLevel ?? ''));
        if ($raw === '' || $raw === '0') {
            return null;
        }

        return match ($raw) {
            '1', '1st Year', 'First Year' => 'First Year',
            '2', '2nd Year', 'Second Year' => 'Second Year',
            '3', '3rd Year', 'Third Year' => 'Third Year',
            '4', '4th Year', 'Fourth Year' => 'Fourth Year',
            default => ctype_digit($raw) ? 'Year '.$raw : $raw,
        };
    }

    private function needsInitialPriorRecord(): bool
    {
        $student = $this->studentProfile();

        return $student->applicant_intake_id === null
            && ! $student->enrollments()->exists()
            && ! $student->priorAcademicCredits()->active()->exists();
    }

    /**
     * Group the student's curriculum entries chronologically by Year Level and Term.
     *
     * @return array<string, array{label: string, year_rank: int, term_rank: int, units: float, entries: Collection<int, CurriculumEntry>}>
     */
    private function groupedCurriculumEntries(StudentProfile $student): array
    {
        if ($student->curriculum_version_id === null) {
            return [];
        }

        $entries = CurriculumEntry::query()
            ->where('curriculum_version_id', $student->curriculum_version_id)
            ->with('courseSpecification.course')
            ->get()
            ->sortBy(fn (CurriculumEntry $entry): array => [
                $this->yearLevelRank($entry->year_level),
                $this->termTypeRank($entry->term_type, $entry->term_label),
                (int) $entry->sequence,
                (int) $entry->id,
            ])
            ->values();

        $groups = [];
        foreach ($entries as $entry) {
            $yearRank = $this->yearLevelRank($entry->year_level);
            $termRank = $this->termTypeRank($entry->term_type, $entry->term_label);
            $key = 'y'.$yearRank.'_t'.$termRank;

            if (! isset($groups[$key])) {
                $yearLabel = $yearRank < 99 ? 'Year '.$yearRank : ($this->yearLevelDisplay($entry->year_level) ?? 'Year not recorded');
                $termLabel = filled($entry->term_label) ? (string) $entry->term_label : 'Prior Term';
                $groups[$key] = [
                    'label' => $yearLabel.' · '.$termLabel,
                    'year_rank' => $yearRank,
                    'term_rank' => $termRank,
                    'units' => 0.0,
                    'entries' => collect(),
                ];
            }

            $groups[$key]['entries']->push($entry);
            $groups[$key]['units'] += (float) ($entry->courseSpecification?->credit_units ?? 0);
        }

        return $groups;
    }

    /**
     * Curriculum entry IDs already passed in official SIA grade rosters (locked in prior checklist).
     *
     * @return list<int>
     */
    private function nativePassedCurriculumEntryIds(StudentProfile $student): array
    {
        if ($student->curriculum_version_id === null) {
            return [];
        }

        $nativePassedCourseIds = app(OfficialCourseResultProjection::class)
            ->forStudent($student)
            ->filter(fn (array $result): bool => $result['course_enrollment'] instanceof CourseEnrollment
                && RegistrationAcademicEligibilityQuery::isPassingResult($result['result'] ?? null))
            ->pluck('course_specification.course_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->all();

        if ($nativePassedCourseIds === []) {
            return [];
        }

        return CurriculumEntry::query()
            ->where('curriculum_version_id', $student->curriculum_version_id)
            ->whereHas('courseSpecification', fn ($query) => $query->whereIn('course_id', $nativePassedCourseIds))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Build selectable non-DRAFT course specifications prioritizing the student's curriculum.
     *
     * @return array<int, string>
     */
    private function priorCreditSpecificationOptions(StudentProfile $student, string $search = ''): array
    {
        $options = [];

        if ($student->curriculum_version_id !== null) {
            $entries = CurriculumEntry::sortCollection(
                CurriculumEntry::query()
                    ->where('curriculum_version_id', $student->curriculum_version_id)
                    ->with('courseSpecification.course')
                    ->whereHas('courseSpecification', fn ($query) => $query->where('state', '!=', CourseSpecification::StateDraft))
                    ->get()
            );

            foreach ($entries as $entry) {
                $spec = $entry->courseSpecification;
                if (! $spec instanceof CourseSpecification) {
                    continue;
                }

                $label = $this->formatCourseSpecificationOption($spec, $entry);
                if ($search !== '' && ! Str::contains(Str::lower($label), Str::lower($search))) {
                    continue;
                }

                $options[(int) $spec->id] = $label;
            }
        }

        $catalogQuery = CourseSpecification::query()
            ->with('course')
            ->where('state', '!=', CourseSpecification::StateDraft)
            ->when($options !== [], fn ($query) => $query->whereNotIn('id', array_keys($options)))
            ->when($search !== '', fn ($query) => $query->where(function ($nested) use ($search): void {
                $nested->where('title', 'like', '%'.$search.'%')
                    ->orWhereHas('course', fn ($courses) => $courses->where('code', 'like', '%'.$search.'%'));
            }))
            ->orderByRaw("CASE WHEN state = 'ACTIVE' THEN 0 ELSE 1 END")
            ->orderBy('title')
            ->limit($search !== '' ? 50 : 30)
            ->get();

        foreach ($catalogQuery as $spec) {
            $options[(int) $spec->id] = $this->formatCourseSpecificationOption($spec);
        }

        return $options;
    }

    private function formatCourseSpecificationOption(CourseSpecification $spec, ?CurriculumEntry $entry = null): string
    {
        $units = rtrim(rtrim(number_format((float) $spec->credit_units, 2, '.', ''), '0'), '.');
        $period = $entry instanceof CurriculumEntry
            ? collect([
                filled($entry->year_level) ? 'Year '.$entry->year_level : null,
                $entry->term_label,
            ])->filter()->implode(' · ')
            : null;
        $stateTag = $spec->state === CourseSpecification::StateRetired ? 'Retired' : null;

        $meta = collect([
            $period !== '' ? $period : null,
            "{$units} ".((float) $units === 1.0 ? 'unit' : 'units'),
            $stateTag,
        ])->filter()->implode(' · ');

        return collect([$spec->course?->code, $spec->title])->filter()->implode(' · ')
            .($meta !== '' ? " ({$meta})" : '');
    }

    /**
     * @return array<int, string>
     */
    private function priorYearLevelOptions(StudentProfile $student): array
    {
        $maxEntryYear = $student->curriculum_version_id !== null
            ? CurriculumEntry::query()
                ->where('curriculum_version_id', $student->curriculum_version_id)
                ->pluck('year_level')
                ->map(fn (mixed $raw): int => CurriculumEntry::parseYearLevelNumber($raw))
                ->filter(fn (int $year): bool => $year > 0)
                ->max()
            : null;
        $maxCreditYear = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $student->id)
            ->max('year_level');
        $programYears = (int) ($student->program?->duration_years ?? 0);

        $maxYear = max(1, (int) ($maxEntryYear ?? 0), (int) ($maxCreditYear ?? 0), $programYears);
        $options = [];
        for ($year = 1; $year <= $maxYear; $year++) {
            $options[$year] = "Year {$year}";
        }

        return $options;
    }

    private function yearLevelRank(mixed $yearLevel): int
    {
        $parsed = CurriculumEntry::parseYearLevelNumber($yearLevel);

        return $parsed > 0 ? $parsed : 99;
    }

    private function termTypeRank(?string $termType, ?string $termLabel = null): int
    {
        if ($termType !== null) {
            $mapped = match ($termType) {
                Term::TypeFirstSemester => 1,
                Term::TypeSecondSemester => 2,
                Term::TypeSpecialTerm => 3,
                default => null,
            };

            if ($mapped !== null) {
                return $mapped;
            }
        }

        $label = strtolower(trim((string) ($termLabel ?? '')));

        return match (true) {
            str_contains($label, 'first') || str_contains($label, '1st') => 1,
            str_contains($label, 'second') || str_contains($label, '2nd') => 2,
            str_contains($label, 'summer') || str_contains($label, 'special') || str_contains($label, 'mid') => 3,
            default => 9,
        };
    }

    public static function canonicalTermLabel(?string $termType, ?string $termLabel = null): string
    {
        return match ($termType) {
            Term::TypeFirstSemester => 'First Semester',
            Term::TypeSecondSemester => 'Second Semester',
            Term::TypeSpecialTerm => 'Summer',
            default => match (true) {
                str_contains(strtolower(trim((string) ($termLabel ?? ''))), 'second')
                    || str_contains(strtolower(trim((string) ($termLabel ?? ''))), '2nd') => 'Second Semester',
                str_contains(strtolower(trim((string) ($termLabel ?? ''))), 'summer')
                    || str_contains(strtolower(trim((string) ($termLabel ?? ''))), 'special')
                    || str_contains(strtolower(trim((string) ($termLabel ?? ''))), 'mid') => 'Summer',
                default => 'First Semester',
            },
        };
    }

    private function derivedAcademicYearForYearLevel(StudentProfile $student, int $yearLevel): ?string
    {
        $student->loadMissing(['entryAcademicYear', 'entryTerm.academicYear']);

        return app(CohortGradeMatrixService::class)->deriveAcademicYearLabel(
            $student->resolvedEntryAcademicYear(),
            max(1, $yearLevel),
        );
    }

    /**
     * @return array<string, string>
     */
    private function priorOriginTermOptions(): array
    {
        return [
            'First Semester' => 'First Semester',
            'Second Semester' => 'Second Semester',
            'Summer' => 'Summer',
        ];
    }

    public function updatedAcademicTerm(): void
    {
        $this->academicPeriod = $this->academicTerm !== null ? 'term:'.$this->academicTerm : null;
        $this->academicPage = 1;
        $this->academicResult = null;
    }

    public function updatedAcademicPeriod(): void
    {
        if (is_string($this->academicPeriod) && str_starts_with($this->academicPeriod, 'term:')) {
            $termId = (int) substr($this->academicPeriod, 5);
            $this->academicTerm = $termId > 0 ? $termId : null;
        } else {
            $this->academicTerm = null;
        }

        $this->academicPage = 1;
        $this->academicResult = null;
    }

    public function updatedAcademicSearch(): void
    {
        $this->academicPage = 1;
        $this->academicResult = null;
    }

    public function setAcademicPage(int $page): void
    {
        $this->academicPage = max(1, $page);
        $this->academicResult = null;
    }

    public function setHistoryPage(int $page): void
    {
        $this->historyPage = max(1, $page);
    }

    public function selectAcademicResult(int|string|null $result): void
    {
        $this->academicResult = $result;
        unset($this->academicProfile);
    }

    /** @param array<string, mixed> $result @return array<string, mixed> */
    private function resultLinks(array $result): array
    {
        $courseEnrollment = $result['course_enrollment'] ?? null;

        if (! $courseEnrollment instanceof CourseEnrollment) {
            $priorCredit = $result['prior_credit'] ?? null;

            return [
                ...$result,
                'result_key' => 'pc:'.($priorCredit?->id ?? 0),
                'sourceUrl' => null,
                'followUpUrl' => null,
                'followUp' => null,
            ];
        }

        $roster = $courseEnrollment->gradeRosterRow?->roster;
        $canView = $roster && GradeRosterResource::canView($roster);
        $parameters = ['record' => $roster, 'result' => $courseEnrollment->gradeRosterRow?->id, ...$this->oversightQueryParameters()];
        $enrollment = $courseEnrollment->enrollment;
        $sourceUrl = $canView
            ? GradeRosterResource::getUrl('view', [...$parameters, 'viewTab' => 'grade-review', 'history' => true]).'#course-result-'.$courseEnrollment->id
            : ($enrollment && EnrollmentResource::canView($enrollment)
                ? EnrollmentResource::getUrl('view', ['record' => $enrollment, ...$this->oversightQueryParameters()]) : null);

        return [...$result,
            'result_key' => 'ce:'.$courseEnrollment->id,
            'sourceUrl' => $sourceUrl,
            'followUpUrl' => $canView ? GradeRosterResource::getUrl('view', [...$parameters, 'viewTab' => 'inc-corrections']) : null,
            'followUp' => $result['result'] === 'INC' && $result['inc_deadline'] !== null
                && $courseEnrollment->gradeRosterRow !== null
                    ? ReleasedResultsTable::followUp($courseEnrollment->gradeRosterRow) : null,
        ];
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function enrollmentProfile(): array
    {
        $enrollments = $this->record->enrollments()->with(['term.academicYear', 'studentSection'])
            ->join('terms', 'terms.id', '=', 'enrollments.term_id')->select('enrollments.*')
            ->orderByDesc('terms.starts_on')->orderByDesc('terms.id')->orderByDesc('enrollments.id')->get();
        $resolver = app(EnrollmentAcademicContextResolver::class);
        $selected = $enrollments->firstWhere('id', $this->enrollment)
            ?? $enrollments->firstWhere('term.state', Term::StateActive)
            ?? $enrollments->first(fn (Enrollment $enrollment): bool => $enrollment->term?->starts_on?->isPast() ?? false);

        return [
            'selected' => $selected,
            'termOptions' => $enrollments->mapWithKeys(fn (Enrollment $enrollment): array => [$enrollment->id => $this->termLabel($enrollment->term)])->all(),
            'context' => $selected ? $resolver->forEnrollment($selected) : null,
            'sourceUrl' => $selected && EnrollmentResource::canView($selected)
                ? EnrollmentResource::getUrl('view', ['record' => $selected, ...$this->oversightQueryParameters()]) : null,
        ];
    }

    /**
     * Admission papers from the application this Student enrolled from (#103 Scope 7 follow-up):
     * each is Passed or To be followed, so owed papers stay visible after official enrollment.
     *
     * @return array{application: AdmissionApplication|null, items: list<array{label: string, status: string, passed: bool, due: string}>, followed: list<string>}
     */
    #[Computed]
    public function admissionPapers(): array
    {
        $checklist = app(AdmissionPaperChecklist::class);
        $application = $checklist->applicationForStudent($this->studentProfile());

        if (! $application instanceof AdmissionApplication) {
            return ['application' => null, 'items' => [], 'followed' => []];
        }

        $items = collect($checklist->categories($application))
            ->flatMap(fn (array $category): array => $category['items'])
            ->map(fn (array $item): array => [
                'label' => $item['label'],
                'status' => $item['status'],
                'passed' => $item['tone'] === 'verified',
                'due' => $item['due'],
            ])->values()->all();

        return [
            'application' => $application,
            'items' => $items,
            'followed' => collect($items)->reject(fn (array $item): bool => $item['passed'])->pluck('label')->values()->all(),
        ];
    }

    public function updateAdmissionPapersAction(): Action
    {
        return Action::make('updateAdmissionPapers')
            ->label('Update papers')
            ->icon('heroicon-o-clipboard-document-check')
            ->color('gray')
            ->size('sm')
            ->modalHeading('Update papers')
            ->modalDescription('Tick the papers the student has now passed. They are tagged Passed; the rest stay To be followed.')
            ->modalSubmitActionLabel('Save papers')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema(fn (): array => $this->admissionPapers['application'] instanceof AdmissionApplication
                ? AdmissionPaperFields::make(app(AdmissionPaperChecklist::class)->categories($this->admissionPapers['application']), onlyFollowed: true)
                : [])
            ->visible(fn (): bool => $this->canUpdateAdmissionPapers())
            ->authorize(fn (): bool => $this->canUpdateAdmissionPapers())
            ->action(function (array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    DB::transaction(fn () => app(AdmissionPaperChecklist::class)->recordPassed(
                        $this->admissionPapers['application'],
                        $actor,
                        AdmissionPaperFields::checkedIds($data),
                    ));
                } catch (ValidationException $exception) {
                    Notification::make()->title('Papers were not updated')->body($exception->validator->errors()->first())->danger()->send();
                    $action->halt();
                }

                unset($this->admissionPapers);
                Notification::make()->title('Papers updated')->success()->send();
            });
    }

    private function canUpdateAdmissionPapers(): bool
    {
        $application = $this->admissionPapers['application'];
        $actor = auth()->user();

        return $application instanceof AdmissionApplication
            && $this->admissionPapers['followed'] !== []
            && $actor instanceof User
            && $actor->can('review', $application);
    }

    /** @return array{checklistCount: int, holdCount: int, hasChecklist: bool, hasHolds: bool} */
    #[Computed]
    public function requirementsProfile(): array
    {
        $checklistCount = $this->record->checklistItems()->count();
        $holdCount = $this->record->holds()->count();

        return ['checklistCount' => $checklistCount, 'holdCount' => $holdCount,
            'hasChecklist' => $checklistCount > 0, 'hasHolds' => $holdCount > 0];
    }

    public function updatedHistoryTerm(): void
    {
        $this->historyPage = 1;
    }

    public function updatedHistoryType(): void
    {
        $this->historyPage = 1;
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function historyProfile(): array
    {
        $assessments = Assessment::query()->join('enrollments', 'enrollments.id', '=', 'assessments.enrollment_id')
            ->where('enrollments.student_profile_id', $this->record->id)
            ->selectRaw("assessments.id, 'assessment' AS source, assessments.created_at AS occurred_at, enrollments.term_id");
        $lifecycle = StudentLifecycleChange::query()->where('student_profile_id', $this->record->id)
            ->selectRaw("id, 'lifecycle' AS source, effective_on AS occurred_at, term_id");
        $query = DB::query()->fromSub($assessments->toBase()->unionAll($lifecycle->toBase()), 'student_history');
        $terms = Term::query()->whereIn('id', (clone $query)->select('term_id'))->with('academicYear')
            ->orderByDesc('starts_on')->orderByDesc('id')->get()->keyBy('id');
        $query->when($this->historyTerm !== null, fn ($query) => $query->where('term_id', $this->historyTerm))
            ->when($this->historyType !== '', fn ($query) => $query->where('source', in_array($this->historyType, ['assessment', 'lifecycle'], true) ? $this->historyType : 'invalid'));
        $total = (clone $query)->count();
        $page = min(max(1, $this->historyPage), max(1, (int) ceil($total / 10)));
        $rows = $query->orderByDesc('occurred_at')->orderBy('source')->orderByDesc('id')->forPage($page, 10)->get();
        $assessmentModels = Assessment::query()->whereIn('id', $rows->where('source', 'assessment')->pluck('id'))
            ->whereHas('enrollment', fn ($query) => $query->where('student_profile_id', $this->record->id))
            ->with('enrollment')->get()->keyBy('id');
        $lifecycleModels = StudentLifecycleChange::query()->where('student_profile_id', $this->record->id)
            ->whereIn('id', $rows->where('source', 'lifecycle')->pluck('id'))->get()->keyBy('id');
        $entries = $rows->map(function (object $row) use ($assessmentModels, $lifecycleModels, $terms): array {
            $assessment = $row->source === 'assessment';
            $record = $assessment ? $assessmentModels->get($row->id) : $lifecycleModels->get($row->id);
            $resource = $assessment ? EnrollmentResource::class : StudentLifecycleChangeResource::class;
            $source = $assessment ? $record->enrollment : $record;

            return ['id' => (int) $row->id, 'source' => $row->source, 'record' => $record,
                'date' => $assessment ? $record->created_at : $record->effective_on,
                'dateLabel' => $assessment ? 'Assessment created' : 'Effective date',
                'termLabel' => $this->termLabel($terms->get($row->term_id)),
                'title' => $assessment ? ($record->state === Assessment::StateActive ? 'Current assessment' : 'Earlier assessment') : (StudentLifecycleChange::typeOptions()[$record->type] ?? Str::headline($record->type)),
                'status' => Str::headline($record->state),
                'sourceUrl' => $source && $resource::canView($source) ? $resource::getUrl('view', ['record' => $source, ...$this->oversightQueryParameters()]) : null];
        });

        return ['entries' => new LengthAwarePaginator($entries, $total, 10, $page, ['pageName' => 'historyPage']),
            'termOptions' => $terms->mapWithKeys(fn (Term $term): array => [$term->id => $this->termLabel($term)])->all()];
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function paginateRows(Collection $rows, int $page, string $pageName): LengthAwarePaginator
    {
        $page = min(max(1, $page), max(1, (int) ceil($rows->count() / 10)));

        return new LengthAwarePaginator($rows->forPage($page, 10)->values(), $rows->count(), 10, $page, ['pageName' => $pageName]);
    }

    public function recordStudentSectionAction(): Action
    {
        return Action::make('recordStudentSection')
            ->label('Student section')->icon('heroicon-o-user-group')->color('gray')
            ->modalHeading('Record student section')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Record the student’s group for one term. Their enrolled subjects, grades and timetable stay separate.')
            ->modalSubmitActionLabel('Save section')
            ->visible(fn (): bool => $this->isRegistrarActor()
                && ($this->viewTab === 'academic-progress'
                    ? $this->enrollmentProfile['selected']?->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled
                    : $this->record->enrollments()->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled)->exists()))
            ->authorize(fn (): bool => $this->isRegistrarActor())
            ->fillForm(function (): array {
                $enrollment = $this->viewTab === 'academic-progress' ? $this->enrollmentProfile['selected'] : null;

                return ['enrollment_id' => $enrollment?->id, 'student_section_id' => $enrollment?->student_section_id,
                    'expected_lock_version' => $enrollment?->lock_version];
            })
            ->schema([
                Select::make('enrollment_id')->label('Enrollment term')->required()->searchable()
                    ->visible(fn (): bool => $this->viewTab !== 'academic-progress')
                    ->dehydratedWhenHidden()
                    ->options(fn (): array => $this->record->enrollments()
                        ->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled)
                        ->with('term.academicYear')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (Enrollment $enrollment): array => [$enrollment->id => collect([$enrollment->term?->academicYear?->label, $enrollment->term?->label])->filter()->implode(' · ')])->all())
                    ->live()->afterStateUpdated(function (Set $set, mixed $state): void {
                        $enrollment = $this->record->enrollments()->find($state);
                        $set('student_section_id', $enrollment?->student_section_id);
                        $set('expected_lock_version', $enrollment?->lock_version);
                    }),
                Select::make('student_section_id')->label('Student section')->placeholder('Not assigned')->searchable()
                    ->disabled(fn (Get $get): bool => blank($get('enrollment_id')))
                    ->options(function (Get $get): array {
                        $enrollmentId = $this->viewTab === 'academic-progress'
                            ? $this->enrollmentProfile['selected']?->id : $get('enrollment_id');
                        $enrollment = $this->record->enrollments()
                            ->with([
                                'currentProposalVersion.curriculumVersion',
                                'currentProposalVersion.items.termOffering.curriculumEntry',
                                'courseEnrollments.termOffering.curriculumEntry',
                                'studentProfile',
                            ])
                            ->find($enrollmentId);
                        if (! $enrollment instanceof Enrollment) {
                            return [];
                        }

                        $programId = $enrollment->currentProposalVersion?->curriculumVersion?->program_id
                            ?? $this->record->program_id;
                        $curriculumVersionId = $enrollment->currentProposalVersion?->curriculum_version_id
                            ?? $this->record->curriculum_version_id;
                        $yearLevels = $enrollment->courseEnrollments
                            ->where('is_current', true)
                            ->map(fn (CourseEnrollment $courseEnrollment): ?string => $courseEnrollment->termOffering?->curriculumEntry?->year_level !== null
                                ? (string) $courseEnrollment->termOffering->curriculumEntry->year_level
                                : null)
                            ->filter()
                            ->unique()
                            ->values();
                        if ($yearLevels->isEmpty() && $enrollment->currentProposalVersion !== null) {
                            $yearLevels = $enrollment->currentProposalVersion->items
                                ->map(fn ($item): ?string => $item->termOffering?->curriculumEntry?->year_level !== null
                                    ? (string) $item->termOffering->curriculumEntry->year_level
                                    : null)
                                ->filter()
                                ->unique()
                                ->values();
                        }
                        $singleYearLevel = $yearLevels->count() === 1 && ctype_digit((string) $yearLevels->first())
                            ? (int) $yearLevels->first()
                            : null;

                        return TermCohort::query()
                            ->where('term_id', $enrollment->term_id)
                            ->where('program_id', $programId)
                            ->where('state', 'Confirmed')
                            ->when($curriculumVersionId !== null, fn ($query) => $query->where(fn ($nested) => $nested
                                ->where('curriculum_version_id', $curriculumVersionId)
                                ->orWhereNull('curriculum_version_id')))
                            ->when($singleYearLevel !== null && $singleYearLevel > 0, fn ($query) => $query->where(fn ($nested) => $nested
                                ->where('year_level', $singleYearLevel)
                                ->orWhereNull('year_level')))
                            ->orderBy('reference')
                            ->pluck('reference', 'id')
                            ->all();
                    })
                    ->helperText('Leave unassigned when no student section has been recorded. Class attendance does not determine this group.'),
                Hidden::make('expected_lock_version'),
            ])
            ->action(function (array $data): void {
                if ($this->viewTab === 'academic-progress'
                    && (int) ($data['enrollment_id'] ?? 0) !== (int) $this->enrollmentProfile['selected']?->id) {
                    throw ValidationException::withMessages(['enrollment_id' => 'The enrollment term changed. Reopen Student section for the displayed term.']);
                }
                $enrollment = $this->record->enrollments()->findOrFail($data['enrollment_id']);
                app(RecordStudentSection::class)->execute($enrollment, auth()->user(),
                    filled($data['student_section_id'] ?? null) ? (int) $data['student_section_id'] : null,
                    (int) ($data['expected_lock_version'] ?? -1));
                $this->record->unsetRelation('enrollments');
                unset($this->enrollmentProfile, $this->academicProfile);
                Notification::make()->title('Student section saved')->success()->send();
            });
    }
}
