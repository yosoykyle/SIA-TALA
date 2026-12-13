<?php

namespace App\Filament\Student\Pages;

use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Authentication\ManageUserProfilePhoto;
use App\Actions\Enrollment\CurrentOfficialEnrollmentResolver;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\StudentHub\StudentStudyContext;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\CourseEnrollment;
use App\Models\CurriculumVersion;
use App\Models\DegreeConferral;
use App\Models\Enrollment as EnrollmentRecord;
use App\Models\IrregularEnrollmentRequest;
use App\Models\PaymentEvidenceVersion;
use App\Models\PriorAcademicCredit;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * @property-read array<int, array{heading:string,secondary?:bool,description?:string,items:array<int, array{label:string,value:string}>}> $profileSections
 * @property-read list<array{event:string,effective_at:string,reason:string}> $correctionHistory
 * @property-read array<string, mixed> $studiesPanel
 * @property-read array<string, mixed> $recordPanel
 */
class Profile extends Page
{
    use WithPagination;

    protected static bool $isDiscovered = false;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    protected static ?string $navigationLabel = 'Student details';

    protected static ?string $title = 'Student details';

    protected string $view = 'filament.student.pages.profile';

    #[Url]
    public ?int $change = null;

    private ?StudentProfile $memoProfile = null;

    /**
     * @var array{
     *     profile_sections: array<int, array{heading:string,secondary?:bool,description?:string,items:array<int, array{label:string,value:string}>}>,
     *     correction_history: list<array{event:string,effective_at:string,reason:string}>,
     *     studies_panel: array<string, mixed>,
     *     record_panel: array<string, mixed>
     * }|null
     */
    private ?array $memoProfileProjection = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getLabel(): string
    {
        return static::$title ?? 'Student details';
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [Dashboard::getUrl(panel: 'student') => 'Overview', 'Student details'];
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'student-profile';
    }

    public static function isTenantSubscriptionRequired(Panel $panel): bool
    {
        return false;
    }

    public static function registerRoutes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        static::routes($panel, $configuration);
    }

    public static function getRouteName(?Panel $panel = null): string
    {
        $panel ??= filament()->getCurrentOrDefaultPanel();

        return $panel->generateRouteName(static::getRelativeRouteName($panel));
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return static::$slug ?? 'student-profile';
    }

    public function mount(): void
    {
        $profile = $this->resolveProfile();

        if ($this->change !== null) {
            $change = $this->schoolChangesQuery($profile)->whereKey($this->change)->first();
            if ($change instanceof StudentLifecycleChange) {
                $newer = $this->schoolChangesQuery($profile)->where(function (Builder $query) use ($change): void {
                    $query->where('effective_on', '>', $change->effective_on)
                        ->orWhere(fn (Builder $sameDate): Builder => $sameDate->where('effective_on', $change->effective_on)->where('id', '>', $change->id));
                })->count();
                $this->setPage(intdiv($newer, 10) + 1, pageName: 'changesPage');
            }
        }
    }

    /** @return array<int, array{heading:string,secondary?:bool,description?:string,items:array<int, array{label:string,value:string}>}> */
    #[Computed]
    public function profileSections(): array
    {
        return $this->profileProjection()['profile_sections'];
    }

    /** @return list<array{event:string,effective_at:string,reason:string}> */
    #[Computed]
    public function correctionHistory(): array
    {
        return $this->profileProjection()['correction_history'];
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function studiesPanel(): array
    {
        return $this->profileProjection()['studies_panel'];
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function recordPanel(): array
    {
        return $this->profileProjection()['record_panel'];
    }

    private function resolveProfile(): StudentProfile
    {
        if ($this->memoProfile instanceof StudentProfile) {
            return $this->memoProfile;
        }

        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $this->memoProfile = $user->studentProfile()
            ->with([
                'program',
                'curriculumVersion.academicYears',
                'entryAcademicYear',
                'entryTerm.academicYear',
                'applicantIntake.admissionApplication',
                'profileEvents',
            ])
            ->active()
            ->where('lifecycle_status', '!=', StudentProfile::LifecycleArchived)
            ->firstOrFail();
    }

    /**
     * @return array{
     *     profile_sections: array<int, array{heading:string,secondary?:bool,description?:string,items:array<int, array{label:string,value:string}>}>,
     *     correction_history: list<array{event:string,effective_at:string,reason:string}>,
     *     studies_panel: array<string, mixed>,
     *     record_panel: array<string, mixed>
     * }
     */
    private function profileProjection(): array
    {
        if ($this->memoProfileProjection !== null) {
            return $this->memoProfileProjection;
        }

        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $profile = $this->resolveProfile();

        $studyContext = app(StudentStudyContext::class)->forStudent($user);
        $entryContext = app(RegistrationEntryContext::class)->forUser($user);
        $activeOfficial = app(CurrentOfficialEnrollmentResolver::class)->allActiveForStudent($user)->first();
        $case = $entryContext['enrollment'] ?? $activeOfficial;
        $case?->loadMissing([
            'term.academicYear',
            'studentSection',
            'admissionApplication',
            'termAccount.latestPaymentEvidenceVersion',
            'currentProposalVersion.confirmation',
            'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification',
        ]);

        $resolvedEntryYear = $profile->resolvedEntryAcademicYear();
        $isCompleted = $profile->lifecycle_status === StudentProfile::LifecycleCompleted;
        $isLifecycleBlocked = $profile->blocksEnrollmentByLifecycle() && ! $isCompleted;
        $official = $case instanceof EnrollmentRecord
            && $case->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled
            && ! $isCompleted
            && ! $isLifecycleBlocked
            && $case->status !== 'withdrawn';

        $requirement = $case !== null ? app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case) : null;
        $latestEvidence = $case?->termAccount?->latestPaymentEvidenceVersion;
        $irregularRequest = (! $official && $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised)
            ? IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->first()
            : null;

        $curriculum = app(CurriculumEvaluation::class)->forStudent($profile);
        $curriculumRows = collect($curriculum['required']);
        $curriculumTotalUnits = (float) $curriculumRows->sum(
            fn (array $row): float => (float) ($row['curriculum_entry']->courseSpecification?->credit_units ?? 0),
        );
        $curriculumCompletedUnits = (float) $curriculum['completed_units'];
        $curriculumPercent = $curriculumTotalUnits > 0
            ? (int) round(min(100, ($curriculumCompletedUnits / $curriculumTotalUnits) * 100))
            : 0;

        $priorCredits = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $profile->id)
            ->get();
        $passingPriorCredits = $priorCredits->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());
        $priorCreditsCount = $passingPriorCredits->count();
        $priorCreditsUnits = (float) $passingPriorCredits->sum(fn (PriorAcademicCredit $credit): float => (float) $credit->units);
        $hasExternalTransfer = $priorCredits->contains(
            fn (PriorAcademicCredit $credit): bool => CurriculumEvaluation::isExternalTransferPriorCredit($credit),
        );

        $conferredDegree = $isCompleted
            ? DegreeConferral::query()
                ->where('student_profile_id', $profile->id)
                ->latest('conferred_on')
                ->latest('id')
                ->first()
            : null;

        $studiesPanel = $this->buildStudiesPanel(
            profile: $profile,
            studyContext: $studyContext,
            case: $case,
            requirement: $requirement,
            latestEvidence: $latestEvidence,
            irregularRequest: $irregularRequest,
            official: $official,
            isCompleted: $isCompleted,
            isLifecycleBlocked: $isLifecycleBlocked,
            curriculumCompletedUnits: $curriculumCompletedUnits,
            curriculumTotalUnits: $curriculumTotalUnits,
            curriculumPercent: $curriculumPercent,
            conferredDegree: $conferredDegree,
        );

        $isTransferee = $hasExternalTransfer
            || $case?->admissionApplication?->admission_path === AdmissionApplication::PathTransferee
            || $profile->applicantIntake?->admissionApplication?->admission_path === AdmissionApplication::PathTransferee;
        $isIrregular = $profile->academic_standing === StudentProfile::StandingIrregular
            || $case?->student_type === 'irregular'
            || $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised;

        $studentTypeLabel = match (true) {
            $isCompleted => 'Alumni',
            $isTransferee => 'Transferee',
            $isIrregular => 'Irregular',
            default => 'Regular',
        };
        $studentTypeColor = match ($studentTypeLabel) {
            'Alumni' => 'success',
            'Transferee', 'Irregular' => 'warning',
            default => 'gray',
        };

        $recordPanel = [
            'student_type_label' => $studentTypeLabel,
            'student_type_color' => $studentTypeColor,
            'prior_credits_count' => $priorCreditsCount,
            'prior_credits_units' => $priorCreditsUnits,
        ];

        $profileSections = [
            [
                'heading' => 'Student details',
                'items' => [
                    ['label' => 'Name', 'value' => $this->value(collect([$profile->first_name, $profile->middle_name, $profile->last_name])->filter()->implode(' '))],
                    ['label' => 'Student number', 'value' => $this->value($profile->student_number)],
                ],
            ],
            [
                'heading' => 'Current studies',
                'description' => $studiesPanel['description'],
                'items' => [
                    ['label' => 'Program', 'value' => $this->value($studyContext['program_name'])],
                    ['label' => 'Year level', 'value' => $studyContext['study_level_label']],
                    ['label' => 'Term', 'value' => $this->value($studiesPanel['term_label'])],
                    ['label' => 'School year', 'value' => $this->value($studiesPanel['academic_year_label'])],
                ],
            ],
            [
                'heading' => 'Contact details',
                'items' => [
                    ['label' => 'Email', 'value' => $this->value($profile->email)],
                    ['label' => 'Phone', 'value' => $this->value($profile->phone)],
                    ['label' => 'Address', 'value' => $this->value($profile->address)],
                ],
            ],
            [
                'heading' => 'School record',
                'secondary' => true,
                'items' => [
                    ['label' => 'Student status', 'value' => StudentProfile::lifecycleStatusLabel($profile->lifecycle_status)],
                    ['label' => 'Curriculum', 'value' => $this->value(StudentProfileResource::curriculumAndBatchLabel($profile))],
                    ['label' => 'Entry batch', 'value' => $this->value($resolvedEntryYear instanceof AcademicYear ? 'Batch '.CurriculumVersion::formatBatchShort($resolvedEntryYear) : null)],
                    ['label' => 'Entry term', 'value' => $this->value($profile->entryTerm?->label)],
                    ['label' => 'Academic standing', 'value' => $this->status($profile->academic_standing)],
                ],
            ],
        ];

        $correctionHistory = $profile->profileEvents
            ->sortByDesc('effective_at')
            ->map(fn ($event): array => [
                'event' => str((string) $event->event_type)->headline()->toString(),
                'effective_at' => $this->value($event->effective_at),
                'reason' => (string) $event->reason,
            ])
            ->values()
            ->all();

        return $this->memoProfileProjection = [
            'profile_sections' => $profileSections,
            'correction_history' => $correctionHistory,
            'studies_panel' => $studiesPanel,
            'record_panel' => $recordPanel,
        ];
    }

    /**
     * @param  array<string, mixed>  $studyContext
     * @param  array<string, mixed>|null  $requirement
     * @return array<string, mixed>
     */
    private function buildStudiesPanel(
        StudentProfile $profile,
        array $studyContext,
        ?EnrollmentRecord $case,
        ?array $requirement,
        ?PaymentEvidenceVersion $latestEvidence,
        ?IrregularEnrollmentRequest $irregularRequest,
        bool $official,
        bool $isCompleted,
        bool $isLifecycleBlocked,
        float $curriculumCompletedUnits,
        float $curriculumTotalUnits,
        int $curriculumPercent,
        ?DegreeConferral $conferredDegree,
    ): array {
        $confirmed = $case?->currentProposalVersion?->confirmation !== null;
        $proposalState = $case?->currentProposalVersion?->state;
        $reqState = $requirement['state'] ?? 'Unavailable';
        $evState = $latestEvidence?->state;

        $officialCourses = $official
            ? $case->courseEnrollments()
                ->where('is_current', true)
                ->where('status', CourseEnrollment::StatusActive)
                ->get()
            : collect();

        $proposalItems = (! $official && $case?->canonical_outcome === EnrollmentRecord::OutcomeInProgress && $case->status !== 'withdrawn')
            ? ($case->currentProposalVersion?->items ?? collect())
            : collect();

        $proposedLevels = $proposalItems->map(fn ($item): ?string => $item->termOffering?->curriculumEntry?->year_level)->filter();
        $proposedLevelLabel = $proposedLevels->isNotEmpty()
            ? app(StudentYearLevelResolver::class)->forStudent($profile, $proposedLevels)['display_label']
            : null;

        $subjectCount = $official ? $officialCourses->count() : $proposalItems->count();
        $unitCount = $official
            ? (float) $officialCourses->sum('units_snapshot')
            : (float) $proposalItems->sum(
                fn ($item): float => (float) ($item->termOffering?->curriculumEntry?->courseSpecification?->credit_units ?? 0),
            );

        $yearLevel = match (true) {
            ($studyContext['study_level_label'] ?? 'Unavailable') !== 'Unavailable' => (string) $studyContext['study_level_label'],
            filled($proposedLevelLabel) => (string) $proposedLevelLabel,
            default => null,
        };

        $termLabel = match (true) {
            filled($studyContext['semester'] ?? null) => (string) $studyContext['semester'],
            ! $isCompleted && $case?->term !== null => Term::typeOptions()[$case->term->type] ?? $case->term->label,
            default => null,
        };

        $academicYearLabel = match (true) {
            filled($studyContext['academic_year'] ?? null) => (string) $studyContext['academic_year'],
            ! $isCompleted && $case?->term?->academicYear !== null => $case->term->academicYear->label,
            default => null,
        };

        if ($isCompleted) {
            $statusLabel = 'Graduated';
            $statusColor = 'success';
            $description = $conferredDegree?->degree_name
                ? 'Completed '.$conferredDegree->degree_name.'. Your historical grades and records remain available.'
                : 'Your program requirements are complete. Your academic records remain available.';
        } elseif ($isLifecycleBlocked) {
            $statusLabel = StudentProfile::lifecycleStatusLabel($profile->lifecycle_status);
            $statusColor = StudentProfile::lifecycleStatusColor($profile->lifecycle_status);
            $description = 'Your student status is '.$statusLabel.'. Contact the Registrar Office before resuming enrollment.';
        } elseif ($official) {
            $statusLabel = 'Officially enrolled';
            $statusColor = 'success';
            $description = 'Year level follows the subjects in your current official enrollment.';
        } elseif ($case !== null && $case->canonical_outcome === EnrollmentRecord::OutcomeInProgress) {
            if ($confirmed && $reqState === 'Cleared') {
                $statusLabel = 'Awaiting finalization';
                $statusColor = 'warning';
                $description = 'Your subjects and payment are cleared. The Registrar is finalizing your official enrollment.';
            } elseif ($confirmed && $evState === PaymentEvidenceVersion::StateSubmitted) {
                $statusLabel = 'Receipt under review';
                $statusColor = 'warning';
                $description = 'Your subjects and fees are confirmed. Accounting is verifying your submitted payment receipt.';
            } elseif ($confirmed && $evState === PaymentEvidenceVersion::StateRejected && $reqState !== 'Unavailable') {
                $statusLabel = 'Receipt needs correction';
                $statusColor = 'danger';
                $description = 'Your subjects and fee assessment are confirmed. Upload a corrected receipt in Enrollment to finalize registration.';
            } elseif ($confirmed && $reqState === 'ActionNeeded') {
                $statusLabel = 'Payment needed';
                $statusColor = 'warning';
                $description = 'Your subjects and fee assessment are confirmed. Complete payment to make your enrollment official.';
            } elseif ($confirmed) {
                $statusLabel = 'Awaiting fee assessment';
                $statusColor = 'warning';
                $description = 'Your subjects are confirmed. Accounting is preparing your fee assessment.';
            } elseif ($proposalState === RegistrationProposalVersion::StateIssued) {
                $statusLabel = 'Subjects ready to review';
                $statusColor = 'success';
                $description = 'Your proposed subjects are ready for confirmation in Enrollment.';
            } elseif ($case->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised && $case->currentProposalVersion === null) {
                $statusLabel = $irregularRequest?->state === IrregularEnrollmentRequest::StateSubmitted
                    ? 'Under Registrar review'
                    : 'Advising required';
                $statusColor = $irregularRequest?->state === IrregularEnrollmentRequest::StateSubmitted
                    ? 'gray'
                    : 'warning';
                $description = match ($irregularRequest?->state) {
                    IrregularEnrollmentRequest::StateSubmitted => 'Your irregular subject request has been submitted for Registrar review.',
                    IrregularEnrollmentRequest::StateReturned => 'Your irregular application was returned for correction in Enrollment.',
                    default => 'Submit your irregular subject request in Enrollment so the Registrar can prepare your load.',
                };
            } else {
                $statusLabel = 'Classes being prepared';
                $statusColor = 'gray';
                $description = 'Your subjects and fee assessment are being prepared by the Registrar.';
            }
        } elseif (($studyContext['study_level_label'] ?? 'Unavailable') !== 'Unavailable') {
            $statusLabel = 'Not yet enrolled';
            $statusColor = 'gray';
            $description = 'Provisional year standing based on your recorded prior credits. Official term details appear after enrollment.';
        } else {
            $statusLabel = 'Not yet enrolled';
            $statusColor = 'gray';
            $description = 'Current enrollment details become available after official enrollment.';
        }

        $ctaType = match (true) {
            $official && $case?->current_cor_version_id !== null => 'cor',
            $case !== null && ! $isCompleted && ! $isLifecycleBlocked && $case->canonical_outcome === EnrollmentRecord::OutcomeInProgress => 'enrollment',
            $curriculumTotalUnits > 0 => 'plan',
            default => null,
        };

        return [
            'status_label' => $statusLabel,
            'status_color' => $statusColor,
            'year_level' => $yearLevel,
            'is_provisional_level' => ! $official && $yearLevel !== null && $case === null,
            'section_label' => filled($case?->studentSection?->reference) ? 'Sec. '.$case->studentSection->reference : null,
            'conferred_degree' => $conferredDegree?->degree_name,
            'term_label' => $termLabel,
            'academic_year_label' => $academicYearLabel,
            'subject_count' => $subjectCount,
            'unit_count' => $unitCount,
            'load_is_official' => $official,
            'curriculum_completed_units' => $curriculumCompletedUnits,
            'curriculum_total_units' => $curriculumTotalUnits,
            'curriculum_percent' => $curriculumPercent,
            'description' => $description,
            'cta_type' => $ctaType,
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $student = auth()->user()?->studentProfile;

        if (! $student instanceof StudentProfile) {
            return [
                'lifecycleChanges' => collect(),
                'changeUnavailable' => false,
                'correctionHistory' => [],
            ];
        }

        return [
            'lifecycleChanges' => $this->schoolChanges($student),
            'changeUnavailable' => $this->change !== null && ! $this->schoolChangesQuery($student)->whereKey($this->change)->exists(),
            'correctionHistory' => $this->correctionHistory,
        ];
    }

    /** @return Builder<StudentLifecycleChange> */
    private function schoolChangesQuery(StudentProfile $student): Builder
    {
        return StudentLifecycleChange::query()->appliedForStudent($student);
    }

    private function schoolChanges(StudentProfile $student): LengthAwarePaginator
    {
        $query = $this->schoolChangesQuery($student)->with('term.academicYear')->latest('effective_on')->latest('id');
        $changes = $query->paginate(10, pageName: 'changesPage');
        if ($changes->currentPage() > $changes->lastPage()) {
            $this->setPage($changes->lastPage(), pageName: 'changesPage');
            $changes = $query->paginate(10, pageName: 'changesPage');
        }

        return $changes;
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [];
    }

    public function changePhotoAction(): Action
    {
        return Action::make('changePhoto')
            ->label(fn (): string => filled(auth()->user()?->avatar_path) ? 'Change photo' : 'Upload photo')
            ->icon('heroicon-o-camera')
            ->color('gray')
            ->modalHeading('Change profile photo')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Choose a photo for your profile. Your official school record stays the same.')
            ->modalSubmitActionLabel('Save photo')
            ->authorize(fn (): bool => auth()->user() instanceof User
                && auth()->user()->hasRole('student') && auth()->user()->canAuthenticate()
                && auth()->user()->hasAccessibleStudentProfile())
            ->schema([
                ManageUserProfilePhoto::fileUploadField(),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->hasRole('student')
                    && $actor->canAuthenticate() && $actor->hasAccessibleStudentProfile(), 403);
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
            ->visible(fn (): bool => auth()->user() instanceof User && filled(auth()->user()->avatar_path))
            ->authorize(fn (): bool => auth()->user() instanceof User
                && auth()->user()->hasRole('student') && auth()->user()->canAuthenticate()
                && auth()->user()->hasAccessibleStudentProfile())
            ->action(function (): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->hasRole('student')
                    && $actor->canAuthenticate() && $actor->hasAccessibleStudentProfile(), 403);
                app(ManageUserProfilePhoto::class)->remove($actor);
                Notification::make()->title('Profile photo removed')->success()->send();
            });
    }

    private function value(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('M d, Y');
        }

        return filled($value) ? (string) $value : 'Not recorded';
    }

    private function status(mixed $value): string
    {
        return filled($value) ? str((string) $value)->lower()->replace('_', ' ')->ucfirst()->toString() : 'Not recorded';
    }
}
