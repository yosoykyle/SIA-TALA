<?php

namespace App\Actions\StudentHub;

use App\Actions\Academics\AcademicEnrollmentGuidance;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Cor\BuildCorOutput;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Finance\PriorTermBalanceService;
use App\Actions\Finance\StudentTermAccountPresenter;
use App\Actions\StudentLifecycle\HoldEvaluationService;
use App\Models\AcademicDecision;
use App\Models\ChecklistItem;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\GradeRosterRow;
use App\Models\Hold;
use App\Models\PaymentEvidenceVersion;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Resolves the single highest-priority actionable notice for the Student Hub
 * Dashboard, per PRD `12_student_hub.md` §12.2 (Student Hub Display Priority).
 *
 * TAL-91A implements the tiers whose signals already exist in
 * {@see HoldEvaluationService}, {@see FinanceEvidenceService}, and the
 * user's database notifications: security/account notice, enrollment
 * blocked, payment pending or rejected, COR blocked, and informational
 * notices.
 *
 * TAL-91C additionally implements the Capacity Pending and Pending Review
 * tiers. Slice 4 projects those tiers from the canonical Registration Case
 * readiness facts instead of the retired persisted gate engine.
 *
 * TAL-91E implements the remaining tiers 6-10: missing requirements
 * (reusing {@see ChecklistItem} and its `isResolved()` logic), active
 * academic guidance (reusing the canonical AcademicEnrollmentGuidance),
 * schedule available (reusing the exact published+active filter shape
 * from {@see StudentDashboardService::scheduleFor()}), COR available
 * (reusing {@see BuildCorOutput::forStudent()} directly rather than
 * re-deriving COR availability), and grades released (reusing the
 * released-grade existence filter shape from
 * {@see GradesView::releasedGradesQuery()}).
 * All eleven tiers of §12.2 are now implemented; none remain deferred.
 */
class StudentHubPriorityResolver
{
    public function __construct(
        private readonly HoldEvaluationService $holds,
        private readonly StudentTermAccountPresenter $finance,
        private readonly RegistrationReadinessQuery $registrationReadiness,
        private readonly BuildCorOutput $corOutput,
        private readonly AcademicEnrollmentGuidance $academicEnrollmentEffect,
        private readonly IrregularStudentReasons $irregularReasons,
        private readonly PriorTermBalanceService $priorTermBalances,
    ) {}

    /**
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    public function resolve(StudentProfile $studentProfile): ?array
    {
        $user = $studentProfile->user;
        $currentEnrollment = $this->currentEnrollment($studentProfile);

        $enrollmentBlockingHold = $this->holds->mostRestrictiveActiveHold(
            $studentProfile,
            [Hold::BlockingEnrollment],
            $currentEnrollment,
        );

        if ($enrollmentBlockingHold instanceof Hold) {
            return $this->holdTier('Enrollment Blocked', $enrollmentBlockingHold);
        }

        $priorExcludeTermId = $currentEnrollment instanceof Enrollment
            && $currentEnrollment->canonical_outcome === Enrollment::OutcomeInProgress
            ? $currentEnrollment->term_id
            : null;
        $priorBalanceSummary = $this->priorTermBalances->forStudent($studentProfile, $priorExcludeTermId);
        if ($priorBalanceSummary['blocks_enrollment'] === true) {
            return [
                'tier' => 'Enrollment Blocked',
                'student_reason' => $this->priorTermBalances->blockingMessage($studentProfile, $priorExcludeTermId)
                    ?? 'You have an unpaid prior-term balance. Settle it or request a promissory note to unlock next-term enrollment.',
                'required_action' => 'Open Fees and payments to pay online or request a promissory note.',
                'office_to_contact' => 'Accounting Office',
            ];
        }

        $paymentTier = $this->paymentTier($studentProfile);

        if ($paymentTier !== null) {
            return $paymentTier;
        }

        $registrationReadiness = $currentEnrollment instanceof Enrollment
            && $currentEnrollment->canonical_outcome === Enrollment::OutcomeInProgress
            && ! in_array($currentEnrollment->status, ['completed', 'cancelled', 'dropped', 'withdrawn'], true)
                ? $this->registrationReadiness->for($currentEnrollment)
                : null;
        $capacityPendingTier = $this->capacityPendingTier($currentEnrollment, $registrationReadiness);

        if ($capacityPendingTier !== null) {
            return $capacityPendingTier;
        }

        $pendingReviewTier = $this->pendingReviewTier($currentEnrollment, $registrationReadiness);

        if ($pendingReviewTier !== null) {
            return $pendingReviewTier;
        }

        $corBlockingHold = $this->holds->mostRestrictiveActiveHold(
            $studentProfile,
            [Hold::BlockingCorPrint],
            $currentEnrollment,
        );

        if ($corBlockingHold instanceof Hold) {
            return $this->holdTier('COR Blocked', $corBlockingHold);
        }

        $missingRequirementsTier = $this->missingRequirementsTier($studentProfile);

        if ($missingRequirementsTier !== null) {
            return $missingRequirementsTier;
        }

        $academicDeficiencyTier = $this->academicDeficiencyTier($studentProfile, $currentEnrollment);

        if ($academicDeficiencyTier !== null) {
            return $academicDeficiencyTier;
        }

        $scheduleAvailableTier = $this->scheduleAvailableTier($currentEnrollment);

        if ($scheduleAvailableTier !== null) {
            return $scheduleAvailableTier;
        }

        $corAvailableTier = $user !== null ? $this->corAvailableTier($user) : null;

        if ($corAvailableTier !== null) {
            return $corAvailableTier;
        }

        $gradesReleasedTier = $this->gradesReleasedTier($studentProfile);

        if ($gradesReleasedTier !== null) {
            return $gradesReleasedTier;
        }

        $readNotification = $user !== null ? $this->latestNotification($user, unreadOnly: false) : null;

        if ($readNotification instanceof DatabaseNotification) {
            return $this->informationalNoticeTier($readNotification);
        }

        return null;
    }

    private function currentEnrollment(StudentProfile $studentProfile): ?Enrollment
    {
        return Enrollment::query()
            ->where('student_profile_id', $studentProfile->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}
     */
    private function informationalNoticeTier(DatabaseNotification $notification): array
    {
        $data = $notification->getAttribute('data');

        return [
            'tier' => 'Informational Notice',
            'student_reason' => data_get($data, 'body') ?? data_get($data, 'title') ?? 'You have a recent account notice.',
            'required_action' => null,
            'office_to_contact' => null,
        ];
    }

    /**
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:string}
     */
    private function holdTier(string $tier, Hold $hold): array
    {
        return [
            'tier' => $tier,
            'student_reason' => $hold->studentFacingMessage() ?? 'An active hold is affecting your account.',
            'required_action' => $hold->resolution_requirement,
            'office_to_contact' => $hold->studentFacingOfficeLabel(),
        ];
    }

    /**
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function paymentTier(StudentProfile $studentProfile): ?array
    {
        if ($studentProfile->user === null) {
            return null;
        }

        $finance = $this->finance->forUser($studentProfile->user);

        if (($finance['available'] ?? false) !== true) {
            return null;
        }

        $paymentStatus = $finance['state']['latest_evidence_state'] ?? null;

        if (! in_array($paymentStatus, [
            PaymentEvidenceVersion::StateSubmitted,
            PaymentEvidenceVersion::StateRejected,
        ], true)) {
            return null;
        }

        $enrollmentOutcome = data_get($finance, 'account.enrollment.canonical_outcome');
        if (is_string($enrollmentOutcome) && in_array($enrollmentOutcome, Enrollment::cancelledOutcomes(), true)) {
            return null;
        }

        if ($paymentStatus === PaymentEvidenceVersion::StateRejected
            && (float) ($finance['position']['current_due'] ?? 0) <= 0) {
            return null;
        }

        return [
            'tier' => 'Payment Pending or Rejected',
            'student_reason' => match ($paymentStatus) {
                PaymentEvidenceVersion::StateRejected => 'Your last submitted receipt was rejected.',
                default => 'Your submitted receipt is under review.',
            },
            'required_action' => match ($paymentStatus) {
                PaymentEvidenceVersion::StateRejected => 'Submit a replacement receipt for review.',
                default => 'No action is needed while the Accounting Office reviews your receipt.',
            },
            'office_to_contact' => 'Accounting Office',
        ];
    }

    /**
     * Capacity Pending tier (PRD `12_student_hub.md` §12.2 tier 4, rule 7).
     *
     * @param  array{ready:bool,proposal:bool,confirmation:bool,placement:bool,finance:bool,identity:bool,blockers:list<string>}|null  $readiness
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function capacityPendingTier(?Enrollment $currentEnrollment, ?array $readiness): ?array
    {
        if (! $currentEnrollment instanceof Enrollment
            || $readiness === null
            || $readiness['proposal'] !== true
            || $readiness['placement'] === true) {
            return null;
        }

        return [
            'tier' => 'Capacity Pending',
            'student_reason' => 'Your section placement is awaiting Registrar action.',
            'required_action' => null,
            'office_to_contact' => 'Registrar Office',
        ];
    }

    /**
     * Pending-Review tier (PRD `12_student_hub.md` §12.2 rule 8), projected from
     * the canonical Registration Case readiness facts.
     *
     * @param  array{ready:bool,proposal:bool,confirmation:bool,placement:bool,finance:bool,identity:bool,blockers:list<string>}|null  $readiness
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function pendingReviewTier(?Enrollment $currentEnrollment, ?array $readiness): ?array
    {
        if (! $currentEnrollment instanceof Enrollment || $readiness === null || $readiness['ready'] === true) {
            return null;
        }

        $blocker = $readiness['blockers'][0] ?? 'Registration review';
        $accountingBlocker = $blocker === 'Accounting clearance';

        return [
            'tier' => 'Pending Review',
            'student_reason' => match ($blocker) {
                'Confirmed Registration Proposal' => 'Your subject list is waiting for confirmation.',
                'Current Published Timetable source' => 'Your class schedule is being updated to match the latest timetable.',
                'Complete current placement' => 'Your confirmed subjects still need final class placement.',
                'Accounting clearance' => 'Your term fees or payment clearance is not yet complete.',
                'Authoritative learner identity' => 'Your student record needs a quick review by the Registrar.',
                default => 'Your enrollment needs a review by the Registrar.',
            },
            'required_action' => null,
            'office_to_contact' => $accountingBlocker ? 'Accounting Office' : 'Registrar Office',
        ];
    }

    /**
     * Missing Requirements tier (PRD `12_student_hub.md` §12.2 tier 6). Reuses
     * {@see ChecklistItem::isResolved()} rather than duplicating its logic; the
     * `requirement_type` value is a plain student-safe label already displayed
     * verbatim by `ChecklistItemsRelationManager`, so no additional formatting
     * is needed here.
     *
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function missingRequirementsTier(StudentProfile $studentProfile): ?array
    {
        $unresolvedItem = ChecklistItem::query()
            ->where('owner_type', ChecklistItem::OwnerStudent)
            ->where('student_profile_id', $studentProfile->id)
            ->oldest('deadline')
            ->oldest('id')
            ->get()
            ->first(fn (ChecklistItem $item): bool => ! $item->isResolved());

        if (! $unresolvedItem instanceof ChecklistItem) {
            return null;
        }

        return [
            'tier' => 'Missing Requirements',
            'student_reason' => 'You have an outstanding requirement: '.$unresolvedItem->requirement_type.'.',
            'required_action' => 'Submit or complete the outstanding requirement.',
            'office_to_contact' => 'Registrar Office',
        ];
    }

    /**
     * Active Academic Guidance tier projected from released facts and recorded authority.
     *
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function academicDeficiencyTier(StudentProfile $studentProfile, ?Enrollment $currentEnrollment = null): ?array
    {
        $effect = $this->academicEnrollmentEffect->forStudent($studentProfile);
        $irregular = $this->irregularReasons->forStudent($studentProfile);

        if (! $effect['needs_attention'] && ! $irregular['is_irregular']) {
            return null;
        }

        $confirmed = $irregular['is_irregular'] && ! $this->irregularReasons->needsReview($studentProfile);
        $enrolledThisTerm = $this->runningTermEnrollment($currentEnrollment);
        $retakingThisTerm = $irregular['is_irregular'] ? $this->retakesInCurrentEnrollment($irregular['reasons'], $enrolledThisTerm) : [];

        return [
            'tier' => 'Academic Guidance',
            'scope_label' => $effect['scope_label'],
            'term_id' => $effect['term_id'],
            'academic_effect' => $irregular['is_irregular'] ? AcademicDecision::EffectAdvisingRequired : $effect['effect'],
            'irregular' => $irregular['is_irregular'] ? [...$irregular, 'confirmed' => $confirmed] : null,
            'student_reason' => $irregular['is_irregular']
                ? (string) ($irregular['primary']['details'] ?? $effect['student_reason'] ?? $effect['reason'])
                : ($effect['student_reason'] ?? $effect['reason']),
            'required_action' => match (true) {
                // #117: a student already retaking the subject this term is not told to apply again.
                $retakingThisTerm !== [] => 'You are retaking '.implode(', ', $retakingThisTerm).' this term. Your status is reviewed again once grades are released.',
                $irregular['is_irregular'] && $confirmed && $enrolledThisTerm instanceof Enrollment => 'You are enrolled for this term. Your status is reviewed again once grades are released.',
                $irregular['is_irregular'] && $confirmed => 'You need to apply for irregular enrollment for the next term. Use Enroll as irregular when enrollment opens.',
                $irregular['is_irregular'] => 'You are flagged for irregular review. The Registrar will confirm your status before your next enrollment.',
                $effect['effect'] === AcademicDecision::EffectAdvisingRequired => 'Before your next enrollment, ask the Registrar Office to plan your subjects with you.',
                default => 'Contact the Registrar Office for the named academic review or authorized next step.',
            },
            'office_to_contact' => 'Registrar Office',
        ];
    }

    /**
     * The student's open or official enrollment in a term that is still running, not the past
     * term where a subject was failed (#117).
     */
    private function runningTermEnrollment(?Enrollment $enrollment): ?Enrollment
    {
        if (! $enrollment instanceof Enrollment
            || ! in_array($enrollment->canonical_outcome, [Enrollment::OutcomeInProgress, Enrollment::OutcomeOfficiallyEnrolled], true)) {
            return null;
        }

        $term = $enrollment->term;

        return $term instanceof Term
            && $term->state !== Term::StateClosed
            && ($term->ends_on === null || $term->ends_on->endOfDay()->isFuture())
                ? $enrollment
                : null;
    }

    /**
     * The subjects to take again that are already in the student's running-term enrollment.
     *
     * @param  list<array{code: string, subjects: list<string>}>  $reasons
     * @return list<string>
     */
    private function retakesInCurrentEnrollment(array $reasons, ?Enrollment $enrollment): array
    {
        if (! $enrollment instanceof Enrollment) {
            return [];
        }

        $retakes = collect($reasons)
            ->whereIn('code', [
                IrregularStudentReasons::ReasonFailed,
                IrregularStudentReasons::ReasonIncomplete,
                IrregularStudentReasons::ReasonDroppedSubject,
                IrregularStudentReasons::ReasonDroppedTerm,
            ])
            ->flatMap(fn (array $reason): array => $reason['subjects'])
            ->unique();

        if ($retakes->isEmpty()) {
            return [];
        }

        $offerings = $enrollment->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled
            ? $enrollment->courseEnrollments()->where('is_current', true)->with('termOffering.curriculumEntry.courseSpecification.course')->get()->pluck('termOffering')
            : ($enrollment->currentProposalVersion?->items()->with('termOffering.curriculumEntry.courseSpecification.course')->get()->pluck('termOffering') ?? collect());
        $enrolledCodes = $offerings->map(fn ($offering): ?string => $offering?->curriculumEntry?->courseSpecification?->course?->code)->filter();

        return $retakes->intersect($enrolledCodes)->values()->all();
    }

    /**
     * Schedule Available tier (PRD `12_student_hub.md` §12.2 tier 8). Reuses the exact
     * published+active filter shape from
     * {@see StudentDashboardService::scheduleFor()} (published `scheduleRun.status`
     * plus active `sectionMeeting.state`) rather than re-deriving a separate filter,
     * to avoid the class of divergence bug fixed in TAL-91C.
     *
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function scheduleAvailableTier(?Enrollment $currentEnrollment): ?array
    {
        if (! $currentEnrollment instanceof Enrollment) {
            return null;
        }

        $currentVersionId = PublishedTimetableVersion::query()
            ->where('term_id', $currentEnrollment->term_id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->value('id');
        $sectionIds = CourseEnrollment::query()
            ->where('enrollment_id', $currentEnrollment->id)
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->whereNotNull('section_id')
            ->pluck('section_id');
        $hasPublishedActiveSchedule = $currentVersionId !== null
            && $sectionIds->isNotEmpty()
            && PublishedTimetableMeeting::query()
                ->where('published_timetable_version_id', $currentVersionId)
                ->whereIn('section_id', $sectionIds)
                ->exists();

        if (! $hasPublishedActiveSchedule) {
            return null;
        }

        return [
            'tier' => 'Schedule Available',
            'student_reason' => 'Your class schedule has been published and is available to view.',
            'required_action' => null,
            'office_to_contact' => null,
        ];
    }

    /**
     * COR Available tier (PRD `12_student_hub.md` §12.2 tier 9). Reuses
     * {@see BuildCorOutput::forStudent()} directly rather than re-implementing COR
     * availability logic, to avoid the exact class of divergence bug found and fixed
     * in TAL-91C.
     *
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function corAvailableTier(User $user): ?array
    {
        $corOutput = $this->corOutput->forStudent($user);

        if (($corOutput['available'] ?? false) !== true) {
            return null;
        }

        return [
            'tier' => 'COR Available',
            'student_reason' => 'Your Certificate of Registration is available to view and print.',
            'required_action' => null,
            'office_to_contact' => null,
        ];
    }

    /**
     * Grades Released tier (PRD `12_student_hub.md` §12.2 tier 10). Reuses the
     * `whereNotNull('released_at')` plus own-enrollment filter shape from
     * {@see GradesView::releasedGradesQuery()} as an
     * existence check, rather than re-deriving a separate filter.
     *
     * @return array{tier:string, student_reason:string, required_action:?string, office_to_contact:?string}|null
     */
    private function gradesReleasedTier(StudentProfile $studentProfile): ?array
    {
        $hasReleasedGrade = GradeRosterRow::query()
            ->whereNotNull('released_at')
            ->whereHas('courseEnrollment.enrollment', fn (Builder $query) => $query->where('student_profile_id', $studentProfile->id))
            ->exists();

        if (! $hasReleasedGrade) {
            return null;
        }

        return [
            'tier' => 'Grades Released',
            'student_reason' => 'New grades have been released and are available to view.',
            'required_action' => null,
            'office_to_contact' => null,
        ];
    }

    private function latestNotification(User $user, bool $unreadOnly): ?DatabaseNotification
    {
        $query = $user->notifications()->latest();

        if ($unreadOnly) {
            $query->whereNull('read_at');
        } else {
            $query->whereNotNull('read_at');
        }

        return $query->first();
    }
}
