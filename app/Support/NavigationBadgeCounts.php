<?php

namespace App\Support;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\AcademicSetup\AcademicReadinessService;
use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\IndividualAssessmentSources;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\Grades\IncDeadlineService;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Actions\SystemAdministration\SystemHealthPresenter;
use App\Filament\Pages\SystemHealth;
use App\Filament\Resources\Enrollments\Tables\EnrollmentsTable;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\CourseDropRecord;
use App\Models\Enrollment;
use App\Models\FaqEntry;
use App\Models\FinancialAccommodation;
use App\Models\GradeRoster;
use App\Models\IncCompletionSubmission;
use App\Models\PaymentEvidenceVersion;
use App\Models\PublicNotice;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationProposalVersion;
use App\Models\TermAccount;
use App\Models\TranscriptRequest;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\AdmissionQueueCounts;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Request-instance memoized sidebar badge counts across all panels and roles.
 *
 * Designed to avoid full-model hydration on unrelated pages: queries select
 * minimal columns or aggregate directly with SQL COUNT/GROUP BY.
 */
class NavigationBadgeCounts
{
    /** @var array{assessment: int, proof: int, payment: int, student_changes: int, promissory_notes: int, unique_total: int}|null */
    private ?array $accountingMemo = null;

    /** @var array{needs_review: int, waiting_for_applicant: int, official_credentials: int, ready_for_enrollment: int, expired: int, action: int}|null */
    private ?array $admissionsMemo = null;

    /** @var array{prepare: int, issues: int, ready: int, total: int}|null */
    private ?array $registrarEnrollmentMemo = null;

    /** @var array{grade_review: int, inc_corrections: int, student_records: int, completion_tor: int, total: int}|null */
    private ?array $registrarGradesMemo = null;

    /** @var array<int, int> */
    private array $facultyRosterMemo = [];

    /** @var array<int, int> */
    private array $facultyOpenIncMemo = [];

    /** @var array{courses_with_drafts: int, curricula_pending: int}|null */
    private ?array $catalogSidebarBadgesMemo = null;

    /** @var array<int, int> */
    private array $studentEnrollmentMemo = [];

    /** @var array<int, int> */
    private array $studentFinanceMemo = [];

    /** @var array<int, int> */
    private array $applicantActionMemo = [];

    /** @var array{attention: int, total: int, staff: int, learners: int, active_staff: int, staff_mfa_enrolled: int, multi_role: int}|null */
    private ?array $systemAdminUsersMemo = null;

    /** @var array{notices_live: int, notices_draft: int, faqs_live: int, faqs_draft: int}|null */
    private ?array $systemAdminPublicContentMemo = null;

    /** @var array{attention: int}|null */
    private ?array $systemAdminHealthMemo = null;

    /**
     * @return array{assessment: int, proof: int, payment: int, student_changes: int, promissory_notes: int, unique_total: int}
     */
    public function accounting(): array
    {
        if ($this->accountingMemo !== null) {
            return $this->accountingMemo;
        }

        $proofIds = PaymentEvidenceVersion::query()
            ->join('term_accounts', 'term_accounts.id', '=', 'payment_evidence_versions.term_account_id')
            ->where('payment_evidence_versions.state', PaymentEvidenceVersion::StateSubmitted)
            ->distinct()
            ->pluck('term_accounts.enrollment_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $studentChangeIds = app(LifecycleAccountingReview::class)->pendingEnrollmentIds();
        $assessmentIds = $this->accountingAssessmentIds();
        $paymentIds = $this->accountingAwaitingPaymentIds(
            array_values(array_unique([...$assessmentIds, ...$proofIds])),
        );
        $promissoryNoteEnrollmentIds = FinancialAccommodation::query()
            ->where('financial_accommodations.promissory_required', true)
            ->where('financial_accommodations.status', FinancialAccommodation::StatusPending)
            ->join('enrollments', function ($join): void {
                $join->on('enrollments.student_profile_id', '=', 'financial_accommodations.student_profile_id')
                    ->on('enrollments.term_id', '=', 'financial_accommodations.term_id');
            })
            ->pluck('enrollments.id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $uniqueTotal = collect([...$assessmentIds, ...$proofIds, ...$paymentIds, ...$studentChangeIds, ...$promissoryNoteEnrollmentIds])
            ->unique()
            ->count();

        return $this->accountingMemo = [
            'assessment' => count($assessmentIds),
            'proof' => count($proofIds),
            'payment' => count($paymentIds),
            'student_changes' => count($studentChangeIds),
            'promissory_notes' => count($promissoryNoteEnrollmentIds),
            'unique_total' => $uniqueTotal,
        ];
    }

    public function accountingTooltip(): ?string
    {
        $counts = $this->accounting();
        $parts = array_values(array_filter([
            $counts['assessment'] > 0 ? $counts['assessment'].' '.Str::plural('assessment review', $counts['assessment']) : null,
            $counts['proof'] > 0 ? $counts['proof'].' '.Str::plural('receipt', $counts['proof']) : null,
            $counts['payment'] > 0 ? $counts['payment'].' waiting for payment' : null,
            $counts['student_changes'] > 0 ? $counts['student_changes'].' '.Str::plural('status change', $counts['student_changes']) : null,
            $counts['promissory_notes'] > 0 ? $counts['promissory_notes'].' promissory '.Str::plural('note', $counts['promissory_notes']) : null,
        ]));

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    /**
     * @return array{needs_review: int, waiting_for_applicant: int, official_credentials: int, ready_for_enrollment: int, expired: int, action: int}
     */
    public function admissions(): array
    {
        if ($this->admissionsMemo !== null) {
            return $this->admissionsMemo;
        }

        $deadlines = app(AdmissionDeadlineStatus::class);
        $closedIds = $deadlines->idsWith(AdmissionDeadlineStatus::Closed);
        $expiredIds = $deadlines->idsWith(AdmissionDeadlineStatus::Expired);

        $stateCounts = AdmissionApplication::query()
            ->canonical()
            ->whereIn('application_state', [
                AdmissionApplication::StateSubmitted,
                AdmissionApplication::StateActionNeeded,
            ])
            ->when($closedIds !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $closedIds))
            ->selectRaw('application_state, COUNT(*) as aggregate')
            ->groupBy('application_state')
            ->pluck('aggregate', 'application_state');

        $readyApplicants = app(ReadyApplicantProjectionQuery::class);
        $readyIds = $readyApplicants->readyApplicationIds()->all();
        $notActive = [...$closedIds, ...$expiredIds];
        $notAwaitingClearance = [...$readyIds, ...$readyApplicants->officiallyEnrolledApplicationIds(), ...$notActive];

        $clearanceCount = AdmissionApplication::query()
            ->canonical()
            ->where('application_state', AdmissionApplication::StateAdmitted)
            ->when($notAwaitingClearance !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $notAwaitingClearance))
            ->count();

        $readyCount = $readyIds === []
            ? 0
            : AdmissionApplication::query()
                ->canonical()
                ->whereIn('id', $readyIds)
                ->when($notActive !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $notActive))
                ->count();

        $expiredCount = $expiredIds === [] ? 0 : AdmissionApplication::query()->canonical()->whereIn('id', $expiredIds)->count();
        $needsReview = (int) ($stateCounts[AdmissionApplication::StateSubmitted] ?? 0);
        $waiting = (int) ($stateCounts[AdmissionApplication::StateActionNeeded] ?? 0);

        return $this->admissionsMemo = [
            AdmissionQueueCounts::NeedsReview => $needsReview,
            AdmissionQueueCounts::WaitingForApplicant => $waiting,
            AdmissionQueueCounts::RegistrarClearance => $clearanceCount,
            AdmissionQueueCounts::ReadyForEnrollment => $readyCount,
            AdmissionQueueCounts::Expired => $expiredCount,
            'action' => $needsReview + $clearanceCount + $expiredCount,
        ];
    }

    /**
     * @return array{prepare: int, issues: int, ready: int, total: int}
     */
    public function registrarEnrollment(): array
    {
        if ($this->registrarEnrollmentMemo !== null) {
            return $this->registrarEnrollmentMemo;
        }

        $counts = [
            'prepare' => Enrollment::query()
                ->where('canonical_outcome', Enrollment::OutcomeInProgress)
                ->where(function (Builder $query): void {
                    $query->whereNull('current_proposal_version_id')
                        ->orWhereHas('currentProposalVersion', fn (Builder $proposal): Builder => $proposal
                            ->where('state', RegistrationProposalVersion::StateDraft));
                })
                ->count(),
            'issues' => 0,
            'ready' => 0,
        ];

        $cases = Enrollment::query()
            ->where('canonical_outcome', Enrollment::OutcomeInProgress)
            ->whereNotNull('current_proposal_version_id')
            ->whereHas('currentProposalVersion', fn (Builder $proposal): Builder => $proposal
                ->where('state', '!=', RegistrationProposalVersion::StateDraft))
            ->with([
                'term',
                'credentialUser',
                'admissionApplication',
                'studentProfile',
                'currentProposalVersion.confirmation',
                'currentProposalVersion.curriculumVersion.program',
                'currentProposalVersion.items.reservation',
                'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
                'termAccount.enrollment',
                'termAccount.assessments.obligations.paymentAllocations.payment',
                'termAccount.assessments.obligations.coverages',
                'termAccount.latestPaymentEvidenceVersion',
            ])
            ->get();

        foreach ($cases as $case) {
            $bucket = match (EnrollmentsTable::stage($case)) {
                'Prepare subjects' => 'prepare',
                'Ready to finalize' => 'ready',
                'Waiting for learner', 'Payment or fee review' => null,
                default => 'issues',
            };

            if ($bucket !== null) {
                $counts[$bucket]++;
            }
        }

        return $this->registrarEnrollmentMemo = [
            ...$counts,
            'total' => $counts['prepare'] + $counts['issues'] + $counts['ready'],
        ];
    }

    public function registrarEnrollmentTooltip(): ?string
    {
        $counts = $this->registrarEnrollment();
        $parts = array_values(array_filter([
            $counts['prepare'] > 0 ? $counts['prepare'].' to prepare' : null,
            $counts['issues'] > 0 ? $counts['issues'].' '.Str::plural('issue', $counts['issues']) : null,
            $counts['ready'] > 0 ? $counts['ready'].' ready to finalize' : null,
        ]));

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    /**
     * @return array{grade_review: int, inc_corrections: int, student_records: int, completion_tor: int, total: int}
     */
    public function registrarGrades(): array
    {
        if ($this->registrarGradesMemo !== null) {
            return $this->registrarGradesMemo;
        }

        $gradeReview = GradeRosterResource::getEloquentQuery()
            ->where('state', GradeRoster::StateSubmitted)
            ->count();

        $incCorrections = IncCompletionSubmission::query()
            ->where('state', IncCompletionSubmission::StateSubmitted)
            ->count();

        $studentRecords = (int) Cache::remember(
            IrregularStudentReasons::ReviewCountCacheKey,
            now()->addMinutes(5),
            fn (): int => app(IrregularStudentReasons::class)->flaggedStudentIds()->count(),
        );

        $completionTor = TranscriptRequest::query()
            ->where('state', TranscriptRequest::StateOpen)
            ->count();

        return $this->registrarGradesMemo = [
            'grade_review' => $gradeReview,
            'inc_corrections' => $incCorrections,
            'student_records' => $studentRecords,
            'completion_tor' => $completionTor,
            'total' => $gradeReview + $incCorrections + $studentRecords + $completionTor,
        ];
    }

    public function registrarGradesTooltip(): ?string
    {
        $counts = $this->registrarGrades();
        $parts = array_values(array_filter([
            $counts['grade_review'] > 0 ? $counts['grade_review'].' class '.Str::plural('roster', $counts['grade_review']) : null,
            $counts['inc_corrections'] > 0 ? $counts['inc_corrections'].' INC '.Str::plural('submission', $counts['inc_corrections']) : null,
            $counts['student_records'] > 0 ? $counts['student_records'].' irregular '.Str::plural('review', $counts['student_records']) : null,
            $counts['completion_tor'] > 0 ? $counts['completion_tor'].' open TOR '.Str::plural('request', $counts['completion_tor']) : null,
        ]));

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    public function facultyGradeRosterActionCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        if (array_key_exists($user->id, $this->facultyRosterMemo)) {
            return $this->facultyRosterMemo[$user->id];
        }

        return $this->facultyRosterMemo[$user->id] = app(FacultyGradeWork::class)->needsActionCount($user);
    }

    public function facultyOpenIncCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        if (array_key_exists($user->id, $this->facultyOpenIncMemo)) {
            return $this->facultyOpenIncMemo[$user->id];
        }

        $rosters = GradeRoster::query()
            ->whereIn('section_id', ClassOfferingTeachingAssignment::query()
                ->select('section_id')
                ->where('faculty_user_id', $user->id)
                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                ->where('role', ClassOfferingTeachingAssignment::RoleDesignated))
            ->where('state', GradeRoster::StateReleased)
            ->whereHas('teachingAssignment', fn (Builder $query): Builder => $query
                ->where('faculty_user_id', $user->id)
                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                ->where('role', ClassOfferingTeachingAssignment::RoleDesignated))
            ->whereHas('rows', fn (Builder $query): Builder => $query->where('current_outcome_code', 'INC'))
            ->with(['rows' => fn ($query) => $query
                ->where('current_outcome_code', 'INC')
                ->with(['latestReleasedOutcome.completionSubmissions', 'latestReleasedOutcome.deadlineAmendments'])])
            ->get();

        if ($rosters->isEmpty()) {
            return $this->facultyOpenIncMemo[$user->id] = 0;
        }

        $incDeadlines = app(IncDeadlineService::class);
        $count = 0;

        foreach ($rosters as $roster) {
            foreach ($roster->rows as $row) {
                if ($row->latestReleasedOutcome?->result_code === 'INC'
                    && ! $row->latestReleasedOutcome->completionSubmissions->contains('state', IncCompletionSubmission::StateSubmitted)
                    && $incDeadlines->state($row->latestReleasedOutcome) === IncDeadlineService::StateCompletionOpen) {
                    $count++;
                }
            }
        }

        return $this->facultyOpenIncMemo[$user->id] = $count;
    }

    /**
     * @return array{courses_with_drafts: int, curricula_pending: int}
     */
    public function catalogSidebarBadges(): array
    {
        if ($this->catalogSidebarBadgesMemo !== null) {
            return $this->catalogSidebarBadgesMemo;
        }

        return $this->catalogSidebarBadgesMemo = app(AcademicReadinessService::class)->sidebarBadges();
    }

    public function studentEnrollmentActionCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        if (array_key_exists($user->id, $this->studentEnrollmentMemo)) {
            return $this->studentEnrollmentMemo[$user->id];
        }

        return $this->studentEnrollmentMemo[$user->id] = Enrollment::query()
            ->where('credential_user_id', $user->id)
            ->where('canonical_outcome', Enrollment::OutcomeInProgress)
            ->whereHas('currentProposalVersion', fn (Builder $query): Builder => $query
                ->where('state', RegistrationProposalVersion::StateIssued)
                ->whereDoesntHave('confirmation'))
            ->count();
    }

    public function studentFinanceActionCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        if (array_key_exists($user->id, $this->studentFinanceMemo)) {
            return $this->studentFinanceMemo[$user->id];
        }

        $accounts = TermAccount::query()
            ->with([
                'term',
                'enrollment',
                'assessments' => fn ($query) => $query->where('state', Assessment::StateActive)->latest('version'),
                'assessments.obligations.paymentAllocations.payment',
                'assessments.obligations.coverages',
                'latestPaymentEvidenceVersion',
            ])
            ->where('credential_user_id', $user->id)
            ->latest('id')
            ->get();

        if ($accounts->isEmpty()) {
            return $this->studentFinanceMemo[$user->id] = 0;
        }

        $projection = app(TermAccountProjection::class);
        $money = app(DecimalMoney::class);
        $count = 0;

        foreach ($accounts as $account) {
            if ($account->enrollment instanceof Enrollment
                && in_array($account->enrollment->canonical_outcome, Enrollment::cancelledOutcomes(), true)) {
                continue;
            }

            $position = $projection->forAccount($account, useLoadedRelations: true);
            if ($position['state'] === 'ActionNeeded') {
                $count++;

                continue;
            }

            if ($position['state'] !== 'Unavailable'
                && $money->greaterThanZero((string) $position['current_due'])
                && $account->latestPaymentEvidenceVersion?->state === PaymentEvidenceVersion::StateRejected) {
                $count++;
            }
        }

        return $this->studentFinanceMemo[$user->id] = $count;
    }

    public function applicantActionCount(?User $user): int
    {
        if (! $user instanceof User) {
            return 0;
        }

        if (array_key_exists($user->id, $this->applicantActionMemo)) {
            return $this->applicantActionMemo[$user->id];
        }

        return $this->applicantActionMemo[$user->id] = AdmissionApplication::query()
            ->canonical()
            ->where('user_id', $user->id)
            ->where('application_state', AdmissionApplication::StateActionNeeded)
            ->count();
    }

    /**
     * @return array{attention: int, total: int, staff: int, learners: int, active_staff: int, staff_mfa_enrolled: int, multi_role: int}
     */
    public function systemAdminUsers(): array
    {
        if ($this->systemAdminUsersMemo !== null) {
            return $this->systemAdminUsersMemo;
        }

        $total = User::query()->count();

        $attention = User::query()
            ->needsAttention()
            ->count();

        $staffRoles = User::staffRoleNames();

        $staffQuery = User::query()
            ->whereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', $staffRoles));

        $staff = (clone $staffQuery)->count();
        $activeStaff = (clone $staffQuery)
            ->where('status', User::StatusActive)
            ->count();
        $staffMfaEnrolled = (clone $staffQuery)
            ->whereNotNull('two_factor_confirmed_at')
            ->count();

        $learners = User::query()
            ->whereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', ['student', 'applicant']))
            ->count();

        $multiRole = User::query()
            ->has('roles', '>', 1)
            ->count();

        return $this->systemAdminUsersMemo = [
            'attention' => $attention,
            'total' => $total,
            'staff' => $staff,
            'learners' => $learners,
            'active_staff' => $activeStaff,
            'staff_mfa_enrolled' => $staffMfaEnrolled,
            'multi_role' => $multiRole,
        ];
    }

    /**
     * @return array{notices_live: int, notices_draft: int, faqs_live: int, faqs_draft: int}
     */
    public function systemAdminPublicContent(): array
    {
        if ($this->systemAdminPublicContentMemo !== null) {
            return $this->systemAdminPublicContentMemo;
        }

        return $this->systemAdminPublicContentMemo = [
            'notices_live' => PublicNotice::query()->effective()->count(),
            'notices_draft' => PublicNotice::query()
                ->where('state', 'Draft')
                ->where('ever_published', false)
                ->count(),
            'faqs_live' => FaqEntry::query()->effective()->count(),
            'faqs_draft' => FaqEntry::query()
                ->where('is_published', false)
                ->where('ever_published', false)
                ->count(),
        ];
    }

    /**
     * @return array{attention: int}
     */
    public function systemAdminHealth(): array
    {
        if ($this->systemAdminHealthMemo !== null) {
            return $this->systemAdminHealthMemo;
        }

        $cacheKey = 'tala.nav.system_admin_health';
        $onHealthPage = \Filament\Support\original_request()->routeIs(SystemHealth::getRouteName());

        if (! $onHealthPage) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['attention']) && is_int($cached['attention'])) {
                return $this->systemAdminHealthMemo = ['attention' => $cached['attention']];
            }
        }

        try {
            $capture = app(SystemHealthPresenter::class)->capture();
        } catch (Throwable) {
            return $this->systemAdminHealthMemo = ['attention' => 0];
        }

        $excludedKeys = [
            'backup',
            'restore',
            'primary-host-backups',
            'provider-dashboards',
            'independent-provider',
            'physical-custody',
        ];

        $sourceRows = isset($capture['cards']) && is_array($capture['cards'])
            ? $capture['cards']
            : ($capture['local_rows'] ?? $capture['rows'] ?? []);

        $attention = collect($sourceRows)
            ->reject(function (array $row, int|string $key) use ($excludedKeys): bool {
                $rowKey = is_string($row['key'] ?? null) ? $row['key'] : (string) $key;

                return (bool) ($row['is_external'] ?? false) || in_array($rowKey, $excludedKeys, true);
            })
            ->whereIn('status', [
                SystemHealthPresenter::NeedsAttention,
                SystemHealthPresenter::Unavailable,
            ])
            ->count();

        $result = ['attention' => $attention];
        Cache::put($cacheKey, $result, now()->addSeconds(30));

        return $this->systemAdminHealthMemo = $result;
    }

    /**
     * @return list<int>
     */
    private function accountingAssessmentIds(): array
    {
        $ids = [];

        // 1. In-progress enrollments with a ready proposal missing an active assessment for their current proposal version.
        $inProgressCases = Enrollment::query()
            ->where('canonical_outcome', Enrollment::OutcomeInProgress)
            ->whereNotNull('current_proposal_version_id')
            ->whereHas('currentProposalVersion', fn (Builder $query): Builder => $query->whereIn('state', [
                RegistrationProposalVersion::StateDraft,
                RegistrationProposalVersion::StateIssued,
                RegistrationProposalVersion::StateConfirmed,
            ]))
            ->with([
                'term',
                'credentialUser',
                'admissionApplication',
                'studentProfile',
                'currentProposalVersion.curriculumVersion.program',
                'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.items.reservation',
                'termAccount.assessments' => fn ($query) => $query
                    ->where('state', Assessment::StateActive)
                    ->orderByDesc('version')
                    ->select(['id', 'term_account_id', 'version', 'source_proposal_version_id', 'state']),
            ])
            ->get();

        $publishedTimetableIdByTerm = [];
        if ($inProgressCases->isNotEmpty()) {
            $termIds = $inProgressCases->pluck('term_id')->filter()->unique()->values()->all();
            if ($termIds !== []) {
                PublishedTimetableVersion::query()
                    ->whereIn('term_id', $termIds)
                    ->where('state', PublishedTimetableVersion::StatePublished)
                    ->orderByDesc('version')
                    ->get(['id', 'term_id'])
                    ->each(function (PublishedTimetableVersion $version) use (&$publishedTimetableIdByTerm): void {
                        $publishedTimetableIdByTerm[(int) $version->term_id] ??= (int) $version->id;
                    });
            }
        }

        foreach ($inProgressCases as $case) {
            $assessment = $case->termAccount?->assessments->first();

            if ($assessment === null || (int) $assessment->source_proposal_version_id !== (int) $case->current_proposal_version_id) {
                $proposal = $case->currentProposalVersion;
                if ($proposal === null
                    || ($publishedTimetableIdByTerm[(int) $case->term_id] ?? null) !== (int) $proposal->published_timetable_version_id) {
                    continue;
                }

                if (! $this->hasReadyProposalForAssessment($case)) {
                    continue;
                }

                $ids[$case->id] = (int) $case->id;
            }
        }

        // 2. Official enrollments with confirmed adjustment proposals or recorded course drops pending reassessment.
        $officialCandidates = Enrollment::query()
            ->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled)
            ->where(function (Builder $query): void {
                $query->whereHas('currentProposalVersion', fn (Builder $proposal): Builder => $proposal
                    ->where('purpose', RegistrationProposalVersion::PurposeAdjustment)
                    ->where('state', RegistrationProposalVersion::StateConfirmed)
                    ->whereHas('confirmation'))
                    ->orWhereIn('id', CourseDropRecord::query()
                        ->whereNotNull('recorded_at')
                        ->select('enrollment_id'));
            })
            ->with([
                'term',
                'currentProposalVersion.confirmation',
                'currentCorVersion',
                'termAccount.assessments' => fn ($query) => $query
                    ->where('state', Assessment::StateActive)
                    ->orderByDesc('version')
                    ->select(['id', 'term_account_id', 'version', 'source_proposal_version_id', 'state']),
            ])
            ->get();

        if ($officialCandidates->isNotEmpty()) {
            $sourcesResolver = app(IndividualAssessmentSources::class);

            foreach ($officialCandidates as $case) {
                $assessment = $case->termAccount?->assessments->first();
                $sources = $sourcesResolver->forEnrollment($case, useLoadedRelations: true);

                if ($sources['course_drop'] !== null
                    || ($sources['adjustment'] && (int) $assessment?->source_proposal_version_id !== (int) $case->current_proposal_version_id)) {
                    $ids[$case->id] = (int) $case->id;
                }
            }
        }

        // 3. Re-assessed accounts (active assessment version > 1) that require payment/coverage reconciliation.
        $reassessedAccounts = TermAccount::query()
            ->whereHas('assessments', fn (Builder $query): Builder => $query
                ->where('state', Assessment::StateActive)
                ->where('version', '>', 1))
            ->when($ids !== [], fn (Builder $query): Builder => $query->whereNotIn('enrollment_id', array_values($ids)))
            ->with([
                'enrollment',
                'assessments.obligations.paymentAllocations.payment',
                'assessments.obligations.coverages',
            ])
            ->get();

        if ($reassessedAccounts->isNotEmpty()) {
            $projection = app(TermAccountProjection::class);

            foreach ($reassessedAccounts as $account) {
                $assessment = $account->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();

                if ($assessment === null || (int) $assessment->version <= 1) {
                    continue;
                }

                $position = $projection->forAccount($account, useLoadedRelations: true);

                if ($position['reconciliation_required'] ?? false) {
                    $ids[(int) $account->enrollment_id] = (int) $account->enrollment_id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * @param  list<int>  $excludedIds
     * @return list<int>
     */
    private function accountingAwaitingPaymentIds(array $excludedIds): array
    {
        $candidates = Enrollment::query()
            ->where('canonical_outcome', Enrollment::OutcomeInProgress)
            ->whereHas('termAccount')
            ->when($excludedIds !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $excludedIds))
            ->with([
                'termAccount.enrollment',
                'termAccount.assessments.obligations.paymentAllocations.payment',
                'termAccount.assessments.obligations.coverages',
            ])
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        $projection = app(EnrollmentPaymentRequirementProjection::class);
        $ids = [];

        foreach ($candidates as $case) {
            $assessment = $case->termAccount?->assessments
                ->where('state', Assessment::StateActive)
                ->sortByDesc('version')
                ->first();

            if ($case->termAccount === null
                || $assessment === null
                || (int) $assessment->source_proposal_version_id !== (int) $case->current_proposal_version_id) {
                continue;
            }

            $requirement = $projection->forEnrollment($case, activeAssessment: $assessment, useLoadedRelations: true);

            if ($requirement['state'] === 'ActionNeeded') {
                $ids[] = (int) $case->id;
            }
        }

        return $ids;
    }

    private function hasReadyProposalForAssessment(Enrollment $case): bool
    {
        $proposal = $case->currentProposalVersion;
        if ($proposal === null) {
            return false;
        }

        try {
            app(RegistrationPlacementValidator::class)->assertCurrent($case, $proposal, requireConfirmation: false);
            app(RegistrationReadinessQuery::class)->assertSourcesCurrent($case, $proposal);

            return true;
        } catch (ValidationException|\DomainException) {
            return false;
        }
    }
}
