<?php

namespace App\Filament\Student\Pages;

use App\Actions\Academics\AcademicEnrollmentGuidance;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\CancelRegistrationCase;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\RegistrationClassChoices;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Enrollment\RegistrationNotificationLedger;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\PriorTermBalanceService;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Actions\Finance\TermAccountProjection;
use App\Filament\Student\IrregularEnrollmentRequestAction;
use App\Models\Assessment;
use App\Models\CourseEnrollment;
use App\Models\Enrollment as EnrollmentRecord;
use App\Models\IrregularEnrollmentRequest;
use App\Models\OperationalEvent;
use App\Models\PaymentEvidenceVersion;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use App\Support\RegistrationSchedulePresentation;
use App\Support\SafeUserNotification;
use App\Support\StudentPaymentActions;
use App\Support\StudentPromissoryNoteAction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

class Enrollment extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Enrollment';

    protected static ?string $title = 'Enrollment';

    protected string $view = 'filament.student.pages.enrollment';

    #[Url(as: 'term')]
    public ?int $term = null;

    /** Proposal fixed when the confirmation form opened. */
    #[Locked]
    public ?int $reviewedProposalId = null;

    /** Case and version fixed when the cancellation form opened. */
    #[Locked]
    public ?int $reviewedCaseId = null;

    #[Locked]
    public ?int $reviewedCaseVersion = null;

    /** @var array<string, mixed>|null */
    private ?array $cachedEntryContext = null;

    private ?EnrollmentRecord $cachedCurrentEnrollment = null;

    private bool $currentEnrollmentResolved = false;

    private ?bool $cachedIsIrregular = null;

    /** @var array<string, mixed>|null */
    private ?array $cachedIrregularPreStartReview = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('student') ?? false;
    }

    public function getHeading(): string
    {
        $case = $this->currentEnrollment();

        return match (true) {
            $case?->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled => 'Official enrollment',
            $case?->canonical_outcome === EnrollmentRecord::OutcomeInProgress
                && $case->currentProposalVersion?->state === RegistrationProposalVersion::StateDraft => 'Enrollment is being prepared',
            default => 'Enrollment',
        };
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return $this->actor()->hasRole('student')
            ? [Dashboard::getUrl(panel: 'student') => 'Overview', 'Enrollment']
            : [\App\Filament\Applicant\Pages\Dashboard::getUrl(panel: 'applicant') => 'Application status', 'Enrollment'];
    }

    public function updatedTerm(): void
    {
        $this->resetEnrollmentCache();
    }

    public function startRegistrationAction(): Action
    {
        return Action::make('startRegistration')
            ->label(fn (): string => $this->isIrregularStudent() ? 'Enroll as irregular' : 'Enroll now')
            ->icon('heroicon-o-play')
            ->visible(fn (): bool => $this->canStartRegistrationSelfService())
            ->action(function (): void {
                $this->resetEnrollmentCache();
                $context = $this->entryContext();
                abort_unless($this->canStartRegistrationSelfService() && $context['term'] !== null, 403);
                try {
                    $starter = app(StartRegistrationCase::class);
                    if ($context['application'] !== null) {
                        $createdCase = $starter->forReadyApplicant($context['application'], $context['term'], $this->actor());
                    } else {
                        $createdCase = $starter->forContinuingStudent($context['student_profile'], $context['term'], $this->actor());
                    }
                    $this->resetEnrollmentCache();

                    if ($createdCase->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised
                        && IrregularEnrollmentRequestAction::canApply($this->currentEnrollment())) {
                        $this->replaceMountedAction('applyAsIrregular');

                        return;
                    }

                    Notification::make()->title('Enrollment opened')->body('Review your subjects and schedule below, or follow the next step shown.')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Enrollment could not be prepared', $exception);
                } finally {
                    $this->resetEnrollmentCache();
                }
            });
    }

    /** #99 Scope 11: the student's irregular enrollment request, before the Registrar prepares subjects. */
    public function applyAsIrregularAction(): Action
    {
        return IrregularEnrollmentRequestAction::make(fn (): ?EnrollmentRecord => $this->currentEnrollment())
            ->after(fn () => $this->resetEnrollmentCache());
    }

    public function requestPromissoryNoteAction(): Action
    {
        return StudentPromissoryNoteAction::make(
            defaultAccountIdResolver: fn (): ?int => null,
            onSubmitted: fn () => $this->resetEnrollmentCache(),
            label: 'Apply for promissory note',
        );
    }

    private function canStartRegistrationSelfService(): bool
    {
        return (bool) ($this->entryContext()['can_start'] ?? false)
            && ! $this->blockedByMissingPriorHistory();
    }

    private function blockedByMissingPriorHistory(): bool
    {
        if (! $this->actor()->hasRole('student')) {
            return false;
        }

        $review = $this->irregularPreStartReview();

        return (bool) ($review['has_missing_prior_history'] ?? false)
            && (bool) ($review['is_irregular'] ?? false);
    }

    /** @return array<string, mixed>|null */
    private function irregularPreStartReview(): ?array
    {
        if ($this->cachedIrregularPreStartReview !== null) {
            return $this->cachedIrregularPreStartReview;
        }

        $context = $this->entryContext();
        $student = $context['student_profile'] ?? null;
        if (! $student instanceof StudentProfile) {
            return null;
        }

        return $this->cachedIrregularPreStartReview = app(IrregularStudentReasons::class)->forStudent($student, $context['term'] ?? null);
    }

    private function isIrregularStudent(): bool
    {
        if ($this->cachedIsIrregular !== null) {
            return $this->cachedIsIrregular;
        }

        $review = $this->irregularPreStartReview();

        return $this->cachedIsIrregular = (bool) ($review['is_irregular'] ?? false);
    }

    public function confirmProposalAction(): Action
    {
        return Action::make('confirmProposal')->label('Confirm subjects')->icon('heroicon-o-check-circle')
            ->color('primary')->modal()->modalHeading('Confirm these subjects?')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalIcon('heroicon-o-check-circle')
            ->modalContent(fn (): View => view('filament.student.pages.enrollment-confirmation', $this->getViewData()))
            ->modalCancelActionLabel('Keep reviewing')->modalSubmitActionLabel('Confirm subjects')
            ->visible(fn (): bool => $this->preparedForConfirmation())
            ->mountUsing(function (): void {
                $this->reviewedProposalId = $this->currentEnrollment()?->currentProposalVersion?->id;
            })
            ->action(function (): void {
                $this->resetEnrollmentCache();
                try {
                    $proposal = $this->currentEnrollment()?->currentProposalVersion;
                    if (! $proposal instanceof RegistrationProposalVersion || $this->reviewedProposalId !== $proposal->id) {
                        throw ValidationException::withMessages(['proposal' => 'Your subjects changed after you opened this form. Close it and review the current subjects.']);
                    }
                    app(ConfirmRegistrationProposal::class)->execute($proposal, $this->actor());
                    $this->resetEnrollmentCache();
                    $updatedCase = $this->currentEnrollment()?->fresh();
                    if ($updatedCase?->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled) {
                        $this->syncGraduatedWorkspaceContext();
                        Notification::make()->title('Officially enrolled')->body('Your subjects are confirmed and your Certificate of Registration is ready.')->success()->send();
                    } else {
                        Notification::make()->title('Subjects confirmed')->body('Check the next enrollment step below.')->success()->send();
                    }
                } catch (Throwable $exception) {
                    $this->failure('Proposal was not confirmed', $exception);
                } finally {
                    $this->resetEnrollmentCache();
                }
            });
    }

    /**
     * #117: a regular case TALA has not finished preparing, and whether it waits on the Fee Plan.
     *
     * @return array{fee_plan: bool}|null
     */
    private function regularWaiting(EnrollmentRecord $case): ?array
    {
        $retry = app(RetryStandardRegistrationPreparation::class);

        return $retry->isWaiting($case) ? ['fee_plan' => $retry->waitingForFeePlan($case)] : null;
    }

    private function preparedForConfirmation(): bool
    {
        $case = $this->currentEnrollment();
        if ($case?->currentProposalVersion?->state !== RegistrationProposalVersion::StateIssued) {
            return false;
        }
        try {
            app(RegistrationReadinessQuery::class)->assertPrepared($case, $case->currentProposalVersion);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function cancelRegistrationAction(): Action
    {
        return Action::make('cancelRegistration')->label('Cancel enrollment')->button()->outlined()->color('danger')
            ->modalHeading('Cancel this enrollment?')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Cancel enrollment')->modalCancelActionLabel('Keep enrollment')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->visible(fn (): bool => $this->currentEnrollment()?->canonical_outcome === EnrollmentRecord::OutcomeInProgress
                && $this->currentEnrollment()?->currentProposalVersion?->confirmation === null)
            ->fillForm(function (): array {
                $case = $this->currentEnrollment();
                $this->reviewedCaseId = $case?->id;
                $this->reviewedCaseVersion = $case?->lock_version;

                return [];
            })
            ->schema([
                SchemaView::make('filament.student.pages.enrollment-cancel-context')->viewData(fn (): array => $this->getViewData()),
            ])
            ->action(function (): void {
                $this->resetEnrollmentCache();
                try {
                    $case = $this->currentEnrollment();
                    if (! $case instanceof EnrollmentRecord || $case->id !== $this->reviewedCaseId
                        || $case->canonical_outcome !== EnrollmentRecord::OutcomeInProgress
                        || $case->currentProposalVersion?->confirmation !== null) {
                        throw ValidationException::withMessages(['case' => 'This enrollment changed after you opened this form. Close it and review the current enrollment.']);
                    }
                    app(CancelRegistrationCase::class)->execute($case, $this->actor(), 'Cancelled by the learner.', $this->reviewedCaseVersion);
                    Notification::make()->title('Registration case cancelled')->body('Temporary seat reservations were released. Your case and financial history remain.')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Registration was not cancelled', $exception);
                } finally {
                    $this->resetEnrollmentCache();
                }
            });
    }

    public function submitPaymentEvidenceAction(): Action
    {
        return StudentPaymentActions::submitReceiptAction(
            Action::make('submitPaymentEvidence')
                ->label(fn (): string => $this->currentEnrollment()?->termAccount?->latestPaymentEvidenceVersion?->state === PaymentEvidenceVersion::StateRejected
                    ? 'Upload corrected receipt'
                    : 'Pay Online')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
        )
            ->visible(function (): bool {
                $case = $this->currentEnrollment();

                return app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels()
                    && $case?->canonical_outcome === EnrollmentRecord::OutcomeInProgress
                    && $case->currentProposalVersion?->confirmation !== null
                    && app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case)['state'] === 'ActionNeeded';
            })
            ->authorize(fn (): bool => app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels())
            ->action(function (array $data): void {
                $this->resetEnrollmentCache();
                $case = $this->currentEnrollment();
                $file = $data['evidence'] ?? null;
                abort_unless($case?->termAccount !== null && $file instanceof UploadedFile, 404);
                try {
                    $position = app(TermAccountProjection::class)->forAccount($case->termAccount);
                    $targets = collect($position['obligations'])->where('required_for_enrollment', true)->pluck('id')->all();
                    $resolvedChannel = StudentPaymentActions::resolveSubmissionChannel($data);
                    app(SubmitPaymentEvidence::class)->execute(
                        $case->termAccount,
                        $this->actor(),
                        $file,
                        (string) $data['claimed_amount'],
                        $resolvedChannel['channel'],
                        $data['paid_at'],
                        $data['payment_reference'] ?? null,
                        $targets,
                        $resolvedChannel['snapshot'],
                    );
                    Notification::make()->title('Receipt submitted for Accounting review')->body('No payment is posted by submission. You can review your submitted receipt below.')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Receipt was not submitted', $exception);
                } finally {
                    $this->resetEnrollmentCache();
                }
            });
    }

    public function resendRegistrationEmailAction(): Action
    {
        return Action::make('resendRegistrationEmail')->label('Resend enrollment email')->icon('heroicon-o-arrow-path')
            ->visible(fn (): bool => $this->failedRegistrationNotification() !== null)
            ->action(function (): void {
                $this->resetEnrollmentCache();
                $event = $this->failedRegistrationNotification();
                abort_unless($event instanceof OperationalEvent, 404);
                try {
                    app(RegistrationNotificationLedger::class)->resend($event, $this->actor());
                    Notification::make()->title('Enrollment email queued again')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Enrollment email was not resent', $exception);
                } finally {
                    $this->resetEnrollmentCache();
                }
            });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $context = $this->entryContext();
        $case = $this->currentEnrollment();
        $proposal = $case?->currentProposalVersion;
        $official = $case?->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled;
        $position = ! $official && $case?->termAccount !== null ? app(TermAccountProjection::class)->forAccount($case->termAccount) : null;
        $requirement = ! $official && $case !== null ? app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case) : null;
        $assessment = isset($position['assessment_id']) ? Assessment::query()->with(['lines', 'obligations'])->find($position['assessment_id']) : null;

        $paymentChannelsClient = app(SchoolPaymentChannels::class);
        $howToPayDisplay = ! $official ? $paymentChannelsClient->forDisplay() : null;
        $hasEnabledDigitalPaymentChannels = ! $official && (bool) ($howToPayDisplay['hasEnabledDigitalChannels'] ?? false);

        $irregularRequest = (! $official && $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised)
            ? IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->first()
            : null;
        $irregularReview = $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised && $case->studentProfile !== null
            ? app(IrregularStudentReasons::class)->forStudent($case->studentProfile, $case->term)
            : null;
        $submittedIrregularSections = [];
        if ($irregularRequest instanceof IrregularEnrollmentRequest && $proposal === null && $case instanceof EnrollmentRecord) {
            $sectionIds = $irregularRequest->sectionIds();
            if ($sectionIds !== []) {
                $sectionsById = Section::query()
                    ->with(['termOffering.curriculumEntry.courseSpecification.course'])
                    ->whereIn('id', $sectionIds)
                    ->get()
                    ->keyBy('id');
                $descriptions = app(RegistrationClassChoices::class)->sectionDescriptions($case);
                foreach ($sectionIds as $sectionId) {
                    $section = $sectionsById->get($sectionId);
                    if (! $section instanceof Section) {
                        continue;
                    }
                    $spec = $section->termOffering?->courseSpecification();
                    $submittedIrregularSections[] = [
                        'id' => $section->id,
                        'code' => (string) ($section->termOffering?->course()?->code ?? $section->code),
                        'title' => (string) ($spec?->title ?? 'Untitled subject'),
                        'section_code' => (string) $section->code,
                        'units' => (float) ($spec?->credit_units ?? 0),
                        'description' => (string) ($descriptions[$section->id] ?? ''),
                    ];
                }
            }
        }

        return [
            'entryContext' => $context, 'enrollment' => $case, 'proposal' => $proposal,
            'canStartSelfService' => $this->canStartRegistrationSelfService(),
            'irregularPreStartReview' => $case === null ? $this->irregularPreStartReview() : null,
            'academicGuidance' => $context['student_profile'] !== null
                ? app(AcademicEnrollmentGuidance::class)->forStudent($context['student_profile'], $context['guidance_term']) : null,
            'readiness' => ! $official && $case !== null ? app(RegistrationReadinessQuery::class)->for($case) : null,
            'preparedForConfirmation' => ! $official && $this->preparedForConfirmation(),
            'regularWaiting' => ! $official && $case !== null ? $this->regularWaiting($case) : null,
            'paymentRequirement' => $requirement, 'accountPosition' => $position, 'assessment' => $assessment,
            'schedulePresentation' => ! $official ? $this->schedulePresentation($proposal, $case) : null,
            'paymentChannels' => ! $official ? $paymentChannelsClient->enabledChannels() : [],
            'howToPayDisplay' => $howToPayDisplay,
            'whereToPayDisplay' => $howToPayDisplay,
            'hasEnabledDigitalPaymentChannels' => $hasEnabledDigitalPaymentChannels,
            'registeredSubjects' => $official ? $case->courseEnrollments()
                ->where('is_current', true)->where('status', CourseEnrollment::StatusActive)
                ->with(['termOffering.curriculumEntry.courseSpecification.course', 'section'])->get() : collect(),
            'latestEvidence' => $case?->termAccount?->latestPaymentEvidenceVersion,
            'isStudent' => $this->actor()->hasAssignedRole('student'),
            'irregularRequest' => $irregularRequest,
            'irregularReview' => $irregularReview,
            'submittedIrregularSections' => $submittedIrregularSections,
            'unpaidPriorSummary' => $context['student_profile'] instanceof StudentProfile
                ? app(PriorTermBalanceService::class)->forStudent($context['student_profile'], $context['term'] ?? null)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    protected function entryContext(): array
    {
        return $this->cachedEntryContext ??= app(RegistrationEntryContext::class)->forUser(
            $this->actor(),
            $this->term !== null ? Term::query()->findOrFail($this->term) : null,
        );
    }

    protected function currentEnrollment(): ?EnrollmentRecord
    {
        if ($this->currentEnrollmentResolved) {
            return $this->cachedCurrentEnrollment;
        }

        $case = $this->entryContext()['enrollment'];
        $this->cachedCurrentEnrollment = $case?->loadMissing([
            'term.academicYear', 'studentProfile', 'admissionApplication.program', 'currentProposalVersion.curriculumVersion.program', 'currentProposalVersion.items.section',
            'currentProposalVersion.items.termOffering', 'currentProposalVersion.items.reservation', 'currentProposalVersion.confirmation',
            'currentProposalVersion.timetableVersion.scheduleRun', 'termAccount.latestPaymentEvidenceVersion', 'currentCorVersion.timetableVersion.scheduleRun',
        ]);
        $this->currentEnrollmentResolved = true;

        return $this->cachedCurrentEnrollment;
    }

    private function syncGraduatedWorkspaceContext(): void
    {
        $actor = $this->actor();
        $actor->unsetRelation('roles')->unsetRelation('studentProfile');

        $resolver = app(WorkspaceContextResolver::class);
        $wasApplicantContext = session(WorkspaceContextResolver::SessionKey) === 'applicant';
        $available = $resolver->availableContexts($actor);

        if (! array_key_exists('student', $available)) {
            return;
        }

        if ($wasApplicantContext || ($resolver->selected($actor) === null && count($available) === 1)) {
            $resolver->select($actor, 'student');
        }
    }

    private function resetEnrollmentCache(): void
    {
        $this->cachedEntryContext = null;
        $this->cachedCurrentEnrollment = null;
        $this->currentEnrollmentResolved = false;
        $this->cachedIsIrregular = null;
        $this->cachedIrregularPreStartReview = null;
    }

    /** @return array<string, mixed>|null */
    private function schedulePresentation(?RegistrationProposalVersion $proposal, ?EnrollmentRecord $case): ?array
    {
        return app(RegistrationSchedulePresentation::class)->for($proposal, $case);
    }

    protected function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function failedRegistrationNotification(): ?OperationalEvent
    {
        return OperationalEvent::query()->where('event_domain', OperationalEvent::DomainNotifications)
            ->whereIn('event_type', OperationalEvent::registrationNotificationTypes())
            ->where('user_id', $this->actor()->id)->where('status', OperationalEvent::StatusFailed)->latest('id')->first();
    }

    protected function failure(string $title, Throwable $exception): void
    {
        SafeUserNotification::sendError($title, $exception, persistent: true);
    }
}
