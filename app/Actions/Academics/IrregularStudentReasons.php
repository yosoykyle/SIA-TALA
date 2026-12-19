<?php

namespace App\Actions\Academics;

use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\Grades\GradeWindowService;
use App\Actions\Grades\IncDeadlineService;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\CourseRequirement;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\ProgramShiftCreditEntry;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Names why a Student follows the Individually Advised ("irregular") path (#99 Scope 11).
 *
 * "Irregular" is a display label only (PRD 04 §2.1): the enrollment effect still comes from
 * {@see AcademicEnrollmentEffect}. This projection adds the named reasons and subjects behind it.
 */
class IrregularStudentReasons
{
    public const ReviewCountCacheKey = 'student-records:irregular-review-count';

    public const ReasonReturnee = 'returnee';

    public const ReasonShiftee = 'shiftee';

    public const ReasonFailed = 'failed';

    public const ReasonIncomplete = 'incomplete';

    public const ReasonDroppedSubject = 'dropped_subject';

    public const ReasonDroppedTerm = 'dropped_term';

    public const ReasonPendingResult = 'pending_result';

    public const ReasonPrerequisite = 'prerequisite';

    public const ReasonRegistrarDecision = 'registrar_decision';

    /** Display priority: the first reason present is the primary reason. */
    private const Priority = [
        self::ReasonReturnee,
        self::ReasonShiftee,
        self::ReasonFailed,
        self::ReasonIncomplete,
        self::ReasonDroppedSubject,
        self::ReasonDroppedTerm,
        self::ReasonPendingResult,
        self::ReasonPrerequisite,
        self::ReasonRegistrarDecision,
    ];

    public function __construct(
        private readonly AcademicEnrollmentEffect $effects,
        private readonly OfficialCourseResultProjection $results,
        private readonly ?GradeWindowService $gradeWindows = null,
    ) {}

    private function gradeWindows(): GradeWindowService
    {
        return $this->gradeWindows ?? app(GradeWindowService::class);
    }

    /**
     * @return array{
     *     is_irregular: bool,
     *     effect: string,
     *     kept_regular: bool,
     *     decision_reason: ?string,
     *     status_label: string,
     *     unresolved_deficiency_count: int,
     *     has_high_deficiency_count: bool,
     *     has_confirmed_deficiency: bool,
     *     has_missing_prior_history: bool,
     *     missing_prior_history_reason: ?string,
     *     failure_origins: list<array{
     *         course_id: ?int,
     *         course_code: string,
     *         course_title: ?string,
     *         result: string,
     *         reason_code: string,
     *         year_level: ?int,
     *         term_label: ?string,
     *         academic_year_label: ?string,
     *         label: string
     *     }>,
     *     primary: ?array{code: string, label: string, details: string, subjects: list<string>, origins: list<array<string, mixed>>},
     *     reasons: list<array{code: string, label: string, details: string, subjects: list<string>, origins: list<array<string, mixed>>}>
     * }
     */
    public function forStudent(StudentProfile $student, ?Term $term = null): array
    {
        $effect = $this->effects->forStudent($student, $term);
        $decision = $this->activeDecision($student, $term);
        $activeShift = $this->activeUnenrolledShift($student);
        $buckets = $this->openDeficiencyBuckets($student);
        $unresolvedDeficiencyCount = $buckets['failed']->count()
            + $buckets['incomplete']->count()
            + $buckets['dropped']->count()
            + $buckets['withdrawn']->count();
        $hasConfirmedDeficiency = $unresolvedDeficiencyCount > 0;
        $hasMissingPriorHistory = $this->hasMissingPriorHistory($student, $term);

        $reasons = collect()
            ->merge($this->returneeReasons($student))
            ->merge($this->shifteeReasons($student, $activeShift))
            ->merge($this->resultReasonsFromBuckets($student, $buckets));

        if ($decision?->effect === AcademicDecision::EffectAdvisingRequired && $reasons->isEmpty()) {
            $reasons->push($this->reason(self::ReasonRegistrarDecision, 'Registrar decision', (string) $decision->reason, []));
        }

        $reasons = $reasons
            ->sortBy(fn (array $reason): int => array_search($reason['code'], self::Priority, true))
            ->values();
        $decisionPredatesShift = $activeShift instanceof StudentLifecycleChange
            && $decision instanceof AcademicDecision
            && $decision->effect === AcademicDecision::EffectAllowed
            && $decision->recorded_at !== null
            && $activeShift->created_at !== null
            && $decision->recorded_at->lt($activeShift->created_at);
        $keptRegular = $decision?->effect === AcademicDecision::EffectAllowed
            && ! $decisionPredatesShift
            && $reasons->isNotEmpty();
        $isIrregular = ! $keptRegular
            && $effect['effect'] !== AcademicDecision::EffectBlocked
            && ($effect['effect'] === AcademicDecision::EffectAdvisingRequired || $reasons->contains(
                fn (array $reason): bool => in_array($reason['code'], [self::ReasonReturnee, self::ReasonShiftee], true),
            ));
        $primary = $isIrregular ? $reasons->first() : null;
        $failureOrigins = $isIrregular
            ? $reasons->flatMap(fn (array $reason): array => $reason['origins'] ?? [])->values()->all()
            : [];

        $incWarnings = $buckets['incomplete_warning']
            ->map(function (array $result): array {
                $deadline = $result['inc_deadline'] ?? null;
                $deadlineLabel = $deadline !== null
                    ? $deadline->timezone(config('app.display_timezone'))->format('M j, Y')
                    : 'deadline not set';
                $code = $this->subjectCode($result);
                $title = $result['course_specification']?->title;

                return [
                    'course_code' => $code,
                    'course_title' => $title,
                    'deadline_label' => $deadlineLabel,
                    'message' => $this->subjectLabel($result).': comply by '.$deadlineLabel.' or the grade will automatically lapse to 5.00 (Failed). Dependent prerequisite subjects remain unavailable until resolved.',
                ];
            })
            ->values()
            ->all();

        return [
            'is_irregular' => $isIrregular,
            'effect' => $effect['effect'],
            'kept_regular' => $keptRegular,
            'decision_reason' => $decision?->reason,
            'status_label' => $isIrregular ? 'Irregular'.($primary ? ' – '.$primary['label'] : '') : 'Regular',
            'unresolved_deficiency_count' => $unresolvedDeficiencyCount,
            'has_high_deficiency_count' => $unresolvedDeficiencyCount >= 3,
            'has_confirmed_deficiency' => $hasConfirmedDeficiency,
            'has_missing_prior_history' => $hasMissingPriorHistory,
            'missing_prior_history_reason' => $hasMissingPriorHistory
                ? 'Prior academic history from earlier academic years has not been encoded yet. Ask the Registrar to record prior subjects before irregular self-enrollment.'
                : null,
            'failure_origins' => $failureOrigins,
            'inc_warnings' => $incWarnings,
            'primary' => $primary,
            'reasons' => $isIrregular ? $reasons->all() : [],
        ];
    }

    /**
     * True when a multi-year continuing/onboarded student's entry academic year is strictly
     * earlier than the active/target term's academic year and they have zero prior credits or
     * completed course enrollments recorded in TALA.
     */
    public function hasMissingPriorHistory(StudentProfile $student, ?Term $term = null): bool
    {
        if ($student->entry_academic_year_id === null) {
            return false;
        }

        $student->loadMissing('entryAcademicYear');
        $entryAy = $student->entryAcademicYear;
        if (! $entryAy instanceof AcademicYear) {
            return false;
        }

        $targetAy = null;
        if ($term instanceof Term) {
            $term->loadMissing('academicYear');
            $targetAy = $term->academicYear;
        } else {
            $activeTerm = Term::query()
                ->with('academicYear')
                ->where('state', Term::StateActive)
                ->orderByDesc('starts_on')
                ->orderByDesc('id')
                ->first();
            $targetAy = $activeTerm?->academicYear
                ?? AcademicYear::query()
                    ->where('state', AcademicYear::StateActive)
                    ->orderByDesc('starts_on')
                    ->orderByDesc('id')
                    ->first();
        }

        if (! $targetAy instanceof AcademicYear || (int) $entryAy->id === (int) $targetAy->id) {
            return false;
        }

        $entryIsEarlier = $entryAy->starts_on !== null && $targetAy->starts_on !== null
            ? $entryAy->starts_on->lt($targetAy->starts_on)
            : (CurriculumVersion::extractAcademicYearStart($entryAy) ?? PHP_INT_MAX)
                < (CurriculumVersion::extractAcademicYearStart($targetAy) ?? PHP_INT_MIN);

        if (! $entryIsEarlier) {
            return false;
        }

        if (PriorAcademicCredit::query()->active()->where('student_profile_id', $student->id)->exists()) {
            return false;
        }

        $hasCompletedResult = $this->results->forStudent($student)
            ->contains(fn (array $result): bool => (bool) ($result['outcome_complete'] ?? false));
        if ($hasCompletedResult) {
            return false;
        }

        if (RegistrationCreditEvaluation::creditedEntryIdsForStudent($student) !== []) {
            return false;
        }

        return ! ProgramShiftCreditEntry::query()
            ->where('treatment', ProgramShiftCreditEntry::TreatmentAccepted)
            ->where('state', ProgramShiftCreditEntry::StateRecorded)
            ->whereHas('lifecycleChange', fn ($query) => $query
                ->where('student_profile_id', $student->id)
                ->where('state', StudentLifecycleChange::StateApplied))
            ->exists();
    }

    /**
     * Structured failure/deficiency origin records for a student's unresolved deficiencies.
     *
     * @return list<array{
     *     course_id: ?int,
     *     course_code: string,
     *     course_title: ?string,
     *     result: string,
     *     reason_code: string,
     *     year_level: ?int,
     *     term_label: ?string,
     *     academic_year_label: ?string,
     *     label: string
     * }>
     */
    public function failureOrigins(StudentProfile $student): array
    {
        $buckets = $this->openDeficiencyBuckets($student);

        return $this->resultReasonsFromBuckets($student, $buckets)
            ->flatMap(fn (array $reason): array => $reason['origins'] ?? [])
            ->values()
            ->all();
    }

    /**
     * Flagged by the records but not yet confirmed or kept regular by the Registrar.
     */
    public function needsReview(StudentProfile $student): bool
    {
        if ($student->lifecycle_status !== StudentProfile::LifecycleActive) {
            return false;
        }

        if ($this->activeUnenrolledShift($student) instanceof StudentLifecycleChange) {
            return false;
        }

        $activeTerm = Term::query()
            ->where('state', Term::StateActive)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->first();

        return $this->activeDecision($student, $activeTerm) === null
            && $this->forStudent($student)['is_irregular'];
    }

    /**
     * True when an Irregular student (either via standing or dynamic reasons) has zero recorded
     * failure/INC/DRP origins and no Returnee/Shiftee reason explaining their irregular path.
     *
     * @param  array<string, mixed>|null  $review
     */
    public function isMissingFailureOrigin(StudentProfile $student, ?array $review = null): bool
    {
        $review ??= $this->forStudent($student);

        if (($review['kept_regular'] ?? false) || ($review['effect'] ?? null) === AcademicDecision::EffectBlocked) {
            return false;
        }

        $hasStandingIrregular = $student->academic_standing === StudentProfile::StandingIrregular;
        $hasDynamicIrregular = (bool) ($review['is_irregular'] ?? false);

        if (! $hasStandingIrregular && ! $hasDynamicIrregular) {
            return false;
        }

        // A Regular student flagged solely because uncredited continuing history is missing
        // belongs in the "Missing prior history" queue rather than "Missing failure origin".
        if (! $hasStandingIrregular && (bool) ($review['has_missing_prior_history'] ?? false)) {
            return false;
        }

        if (! empty($review['failure_origins'])) {
            return false;
        }

        return ! collect($review['reasons'] ?? [])->contains(
            fn (array $reason): bool => in_array($reason['code'] ?? '', [self::ReasonReturnee, self::ReasonShiftee], true),
        );
    }

    /**
     * Staff-facing Standing badge label combining dynamic reasons with persisted Irregular standing.
     *
     * @param  array<string, mixed>|null  $review
     */
    public function standingBadgeLabel(StudentProfile $student, ?array $review = null): string
    {
        $review ??= $this->forStudent($student);

        if ($review['is_irregular'] ?? false) {
            return (string) $review['status_label'];
        }

        if ($student->academic_standing === StudentProfile::StandingIrregular && ! ($review['kept_regular'] ?? false)) {
            return 'Irregular';
        }

        return 'Regular';
    }

    /**
     * Scope a StudentProfile query to a named Registrar triage queue (`irregular_all`,
     * `irregular_missing_origin`, `missing_prior_history`, or `needs_irregular_review`).
     *
     * @param  Builder<StudentProfile>  $query
     * @return Builder<StudentProfile>
     */
    public function applyStandingQueueFilter(Builder $query, string $queue): Builder
    {
        return match ($queue) {
            'needs_irregular_review' => $query->whereKey(
                StudentProfile::query()
                    ->where('lifecycle_status', StudentProfile::LifecycleActive)
                    ->where(fn (Builder $q): Builder => $q
                        ->whereHas('enrollments', fn (Builder $enrollmentQuery): Builder => $enrollmentQuery->whereNotNull('officially_enrolled_at'))
                        ->orWhereHas('priorAcademicCredits', fn (Builder $creditQuery): Builder => $creditQuery->where('state', PriorAcademicCredit::StateActive)))
                    ->get()
                    ->filter(fn (StudentProfile $student): bool => $this->needsReview($student))
                    ->pluck('id')
                    ->all(),
            ),
            'missing_prior_history' => $query->whereKey(
                StudentProfile::query()
                    ->whereNotNull('entry_academic_year_id')
                    ->whereDoesntHave('priorAcademicCredits', fn (Builder $creditQuery): Builder => $creditQuery->where('state', PriorAcademicCredit::StateActive))
                    ->with(['entryAcademicYear', 'entryTerm.academicYear'])
                    ->get()
                    ->filter(fn (StudentProfile $student): bool => $this->hasMissingPriorHistory($student))
                    ->pluck('id')
                    ->all(),
            ),
            'irregular_all' => $query->whereKey(
                $this->irregularCandidateQuery()
                    ->get()
                    ->filter(function (StudentProfile $student): bool {
                        $review = $this->forStudent($student);

                        return (bool) ($review['is_irregular'] ?? false)
                            || ($student->academic_standing === StudentProfile::StandingIrregular && ! ($review['kept_regular'] ?? false));
                    })
                    ->pluck('id')
                    ->all(),
            ),
            'irregular_missing_origin' => $query->whereKey(
                $this->irregularCandidateQuery()
                    ->get()
                    ->filter(fn (StudentProfile $student): bool => $this->isMissingFailureOrigin($student))
                    ->pluck('id')
                    ->all(),
            ),
            default => $query,
        };
    }

    /**
     * @return Builder<StudentProfile>
     */
    private function irregularCandidateQuery(): Builder
    {
        return StudentProfile::query()
            ->where(function (Builder $candidates): void {
                $candidates->where('academic_standing', StudentProfile::StandingIrregular)
                    ->orWhereIn('id', AcademicDecision::query()->where('state', AcademicDecision::StateActive)->select('student_profile_id'))
                    ->orWhereHas('enrollments', fn (Builder $q): Builder => $q->whereNotNull('officially_enrolled_at'))
                    ->orWhereHas('priorAcademicCredits', fn (Builder $q): Builder => $q->where('state', PriorAcademicCredit::StateActive))
                    ->orWhereHas('lifecycleChanges', fn (Builder $q): Builder => $q->where('state', StudentLifecycleChange::StateApplied));
            });
    }

    /**
     * Active Students awaiting the Registrar's Irregular review, computed once per request.
     *
     * @return Collection<int, int>
     */
    public function flaggedStudentIds(): Collection
    {
        return once(fn (): Collection => StudentProfile::query()
            ->where('lifecycle_status', StudentProfile::LifecycleActive)
            ->where(fn ($query) => $query
                ->whereHas('enrollments', fn ($enrollmentQuery) => $enrollmentQuery->whereNotNull('officially_enrolled_at'))
                ->orWhereHas('priorAcademicCredits', fn ($creditQuery) => $creditQuery->where('state', PriorAcademicCredit::StateActive)))
            ->get()
            ->filter(fn (StudentProfile $student): bool => $this->needsReview($student))
            ->map(fn (StudentProfile $student): int => (int) $student->id)
            ->values());
    }

    /**
     * True when the Student returns after a Reactivation or a skipped regular semester (#99 Scope 11 decision).
     */
    public function isReturnee(StudentProfile $student): bool
    {
        return $this->returneeReasons($student)->isNotEmpty();
    }

    private function activeDecision(StudentProfile $student, ?Term $term): ?AcademicDecision
    {
        $schoolDate = today(config('app.display_timezone'))->toDateString();

        return AcademicDecision::query()
            ->where('student_profile_id', $student->id)
            ->where('state', AcademicDecision::StateActive)
            ->whereDate('effective_from', '<=', $schoolDate)
            ->where(fn ($query) => $query->whereNull('term_id')->when($term, fn ($termQuery) => $termQuery->orWhere('term_id', $term->id)))
            ->orderByDesc('term_id')
            ->latest('recorded_at')
            ->latest('id')
            ->get()
            ->first(fn (AcademicDecision $decision): bool => $decision->effective_until === null
                || $decision->effective_until->toDateString() >= $schoolDate);
    }

    /**
     * Courses the student must take again: failed, dropped, withdrawn, or an INC past its completion deadline.
     *
     * @return Collection<int, int>
     */
    public function mandatoryRetakeCourseIds(StudentProfile $student): Collection
    {
        $attempts = $this->results->forStudent($student)
            ->filter(fn (array $result): bool => $result['course_specification']?->course_id !== null);

        return $attempts
            ->groupBy(fn (array $result): int => (int) $result['course_specification']->course_id)
            ->reject(fn (Collection $courseAttempts): bool => $courseAttempts->contains(
                fn (array $attempt): bool => RegistrationAcademicEligibilityQuery::isPassingResult($attempt['result'] ?? null)
                    || ($attempt['result'] ?? null) === 'CREDIT',
            ))
            ->map(fn (Collection $courseAttempts): array => $courseAttempts->last())
            ->filter(fn (array $result): bool => GradeOutcomePresenter::isFailingNumericResult($result['result'])
                || GradeOutcomePresenter::isDroppedOrWithdrawnCode($result['result'])
                || ($result['result'] === 'INC' && ($result['inc_state'] ?? null) === IncDeadlineService::StateCompletionOverdue))
            ->keys()
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * @return array{
     *     creditedOrPassed: Collection<int, int>,
     *     failed: Collection<int|string, mixed>,
     *     incomplete_warning: Collection<int|string, mixed>,
     *     incomplete: Collection<int|string, mixed>,
     *     dropped: Collection<int|string, mixed>,
     *     withdrawn: Collection<int|string, mixed>,
     *     pending: Collection<int|string, mixed>
     * }
     */
    private function openDeficiencyBuckets(StudentProfile $student): array
    {
        $attempts = $this->results->forStudent($student)
            ->filter(fn (array $result): bool => $result['course_specification']?->course_id !== null);
        $byCourse = $attempts->groupBy(fn (array $result): int => (int) $result['course_specification']->course_id);
        $creditedOrPassed = $byCourse->filter(fn (Collection $courseAttempts): bool => $courseAttempts->contains(
            fn (array $attempt): bool => RegistrationAcademicEligibilityQuery::isPassingResult($attempt['result'] ?? null)
                || ($attempt['result'] ?? null) === 'CREDIT',
        ))->keys()->map(fn (mixed $id): int => (int) $id);

        $open = $byCourse->reject(fn (Collection $courseAttempts, int $courseId): bool => $creditedOrPassed->contains($courseId))
            ->map(fn (Collection $courseAttempts): array => $courseAttempts->last());

        return [
            'creditedOrPassed' => $creditedOrPassed,
            'failed' => $open->filter(fn (array $result): bool => GradeOutcomePresenter::isFailingNumericResult($result['result'])),
            'incomplete_warning' => $open->filter(fn (array $result): bool => $result['result'] === 'INC'
                && ($result['inc_state'] ?? null) === IncDeadlineService::StateCompletionOpen),
            'incomplete' => $open->filter(fn (array $result): bool => $result['result'] === 'INC'
                && ($result['inc_state'] ?? null) !== IncDeadlineService::StateCompletionOpen),
            'dropped' => $open->filter(fn (array $result): bool => $result['result'] === 'DRP'),
            'withdrawn' => $open->filter(fn (array $result): bool => $result['result'] === 'W'),
            'pending' => $open->filter(fn (array $result): bool => ! $result['outcome_complete']
                && $result['result'] !== 'INC'
                && $result['term'] instanceof Term
                && $this->gradeWindows()->hasGradeEntryClosedForTerm($result['term'])
                && ! $this->gradeWindows()->hasActiveLateAuthorizationForCourseEnrollment($result['course_enrollment'] ?? null)),
        ];
    }

    /**
     * @param  array{
     *     creditedOrPassed: Collection<int, int>,
     *     failed: Collection<int|string, mixed>,
     *     incomplete_warning: Collection<int|string, mixed>,
     *     incomplete: Collection<int|string, mixed>,
     *     dropped: Collection<int|string, mixed>,
     *     withdrawn: Collection<int|string, mixed>,
     *     pending: Collection<int|string, mixed>
     * }  $buckets
     * @return Collection<int, array{code: string, label: string, details: string, subjects: list<string>}>
     */
    private function resultReasonsFromBuckets(StudentProfile $student, array $buckets): Collection
    {
        $creditedOrPassed = $buckets['creditedOrPassed'];
        $failed = $buckets['failed'];
        $incomplete = $buckets['incomplete'];
        $dropped = $buckets['dropped'];
        $withdrawn = $buckets['withdrawn'];
        $pending = $buckets['pending'];
        $entriesBySpecId = $student->curriculum_version_id !== null
            ? CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $student->curriculum_version_id)
                ->get()
                ->keyBy('course_specification_id')
            : collect();

        $reasons = collect();
        if ($failed->isNotEmpty()) {
            $origins = $failed->map(fn (array $result): array => $this->buildOrigin($result, self::ReasonFailed, $entriesBySpecId))->values()->all();
            $reasons->push($this->reason(self::ReasonFailed, 'Failed subject', 'You did not pass '.$failed->map(
                fn (array $result): string => $this->subjectLabel($result).' (Grade: '.number_format((float) $result['result'], 2).') in '.$this->resultTermLabel($result),
            )->implode('; ').'.', $failed->map($this->subjectCode(...))->values()->all(), $origins));
        }
        if ($incomplete->isNotEmpty()) {
            $origins = $incomplete->map(fn (array $result): array => $this->buildOrigin($result, self::ReasonIncomplete, $entriesBySpecId))->values()->all();
            $reasons->push($this->reason(self::ReasonIncomplete, 'Incomplete grade (INC)', $incomplete->map(function (array $result): string {
                $deadline = $result['inc_deadline'] ?? null;
                $overdue = ($result['inc_state'] ?? null) === IncDeadlineService::StateCompletionOverdue;

                return $this->subjectLabel($result).': '.match (true) {
                    $overdue => 'INC – deadline passed, retake required',
                    $deadline !== null => 'comply by '.$deadline->timezone(config('app.display_timezone'))->format('M j, Y').' to avoid a retake',
                    default => 'completion deadline not set yet',
                };
            })->implode('; ').'.', $incomplete->map($this->subjectCode(...))->values()->all(), $origins));
        }
        if ($dropped->isNotEmpty()) {
            $origins = $dropped->map(fn (array $result): array => $this->buildOrigin($result, self::ReasonDroppedSubject, $entriesBySpecId))->values()->all();
            $reasons->push($this->reason(self::ReasonDroppedSubject, 'Dropped subject', 'Approved drop: '.$dropped->map($this->subjectLabel(...))->implode('; ').'. You need to take it again.', $dropped->map($this->subjectCode(...))->values()->all(), $origins));
        }
        if ($withdrawn->isNotEmpty()) {
            $origins = $withdrawn->map(fn (array $result): array => $this->buildOrigin($result, self::ReasonDroppedTerm, $entriesBySpecId))->values()->all();
            $terms = $withdrawn->map(fn (array $result): string => $this->resultTermLabel($result))->unique()->implode(', ');
            $reasons->push($this->reason(self::ReasonDroppedTerm, 'Dropped term', 'You withdrew from '.$terms.'. Subjects to take again: '.$withdrawn->map($this->subjectCode(...))->implode(', ').'.', $withdrawn->map($this->subjectCode(...))->values()->all(), $origins));
        }
        if ($pending->isNotEmpty()) {
            $reasons->push($this->reason(self::ReasonPendingResult, 'Result not yet recorded', 'No final result is recorded yet for '.$pending->map($this->subjectLabel(...))->implode('; ').'.', $pending->map($this->subjectCode(...))->values()->all()));
        }

        $unpassedCourseIds = $failed->merge($incomplete)->merge($dropped)->merge($withdrawn)
            ->map(fn (array $result): int => (int) $result['course_specification']->course_id)
            ->values();
        $prerequisite = $this->prerequisiteReason($student, $unpassedCourseIds, $creditedOrPassed);
        if ($prerequisite !== null) {
            $reasons->push($prerequisite);
        }

        return $reasons;
    }

    /**
     * @param  Collection<int, int>  $unpassedCourseIds
     * @param  Collection<int, int>  $satisfiedCourseIds
     * @return array{code: string, label: string, details: string, subjects: list<string>}|null
     */
    private function prerequisiteReason(StudentProfile $student, Collection $unpassedCourseIds, Collection $satisfiedCourseIds): ?array
    {
        if ($unpassedCourseIds->isEmpty() || $student->curriculum_version_id === null) {
            return null;
        }

        $entries = CurriculumEntry::query()
            ->with('courseSpecification.course')
            ->where('curriculum_version_id', $student->curriculum_version_id)
            ->get()
            ->reject(fn (CurriculumEntry $entry): bool => $satisfiedCourseIds->contains((int) $entry->courseSpecification?->course_id)
                || $unpassedCourseIds->contains((int) $entry->courseSpecification?->course_id));

        $blocked = CourseRequirement::query()
            ->with('relatedCourse')
            ->whereIn('course_specification_id', $entries->pluck('course_specification_id'))
            ->where('state', CourseRequirement::StateActive)
            ->where('rule_type', CourseRequirement::TypePrerequisite)
            ->whereIn('related_course_id', $unpassedCourseIds)
            ->get()
            ->map(function (CourseRequirement $requirement) use ($entries): ?string {
                $entry = $entries->firstWhere('course_specification_id', $requirement->course_specification_id);
                $locked = $entry?->courseSpecification?->course?->code;

                return $locked === null ? null : ($requirement->relatedCourse?->code ?? 'a prerequisite').' → cannot take '.$locked;
            })
            ->filter()
            ->unique()
            ->values();

        return $blocked->isEmpty()
            ? null
            : $this->reason(self::ReasonPrerequisite, 'Prerequisite not met', 'Prerequisite not passed: '.$blocked->implode('; ').'.', $blocked->all());
    }

    /** @return Collection<int, array{code: string, label: string, details: string, subjects: list<string>}> */
    private function returneeReasons(StudentProfile $student): Collection
    {
        $lastEnrollment = Enrollment::query()
            ->with('term.academicYear')
            ->where('student_profile_id', $student->id)
            ->whereNotNull('officially_enrolled_at')
            ->get()
            ->sortByDesc(fn (Enrollment $enrollment): string => (string) $enrollment->term?->starts_on?->toDateString())
            ->first();

        if (! $lastEnrollment instanceof Enrollment || $lastEnrollment->term === null) {
            return collect();
        }

        $reactivation = StudentLifecycleChange::query()
            ->where('student_profile_id', $student->id)
            ->where('type', StudentLifecycleChange::TypeReactivation)
            ->where('state', StudentLifecycleChange::StateApplied)
            ->latest('effective_on')
            ->first();
        $reactivatedAfterLastEnrollment = $reactivation?->effective_on !== null
            && $reactivation->effective_on->toDateString() >= $lastEnrollment->term->starts_on->toDateString();

        $skipped = Term::query()
            ->with('academicYear')
            ->whereIn('type', [Term::TypeFirstSemester, Term::TypeSecondSemester])
            ->whereIn('state', [Term::StateActive, Term::StateClosed])
            ->whereDate('starts_on', '>', $lastEnrollment->term->ends_on ?? $lastEnrollment->term->starts_on)
            ->whereDate('ends_on', '<', today(config('app.display_timezone')))
            ->orderBy('starts_on')
            ->get();

        if (! $reactivatedAfterLastEnrollment && $skipped->isEmpty()) {
            return collect();
        }

        $details = 'Last enrolled: '.$this->termLabel($lastEnrollment->term).'.'
            .($skipped->isNotEmpty() ? ' Not enrolled: '.$skipped->map($this->termLabel(...))->implode(', ').'.' : '')
            .($reactivatedAfterLastEnrollment ? ' Returned on '.$reactivation->effective_on->format('M j, Y').'.' : '');

        return collect([$this->reason(self::ReasonReturnee, 'Returnee', $details, [])]);
    }

    /**
     * Returns the student's latest applied Program Shift matching their current curriculum when
     * they have not yet officially enrolled since that shift.
     */
    public function activeUnenrolledShift(StudentProfile $student): ?StudentLifecycleChange
    {
        if ($student->curriculum_version_id === null) {
            return null;
        }

        $shift = StudentLifecycleChange::query()
            ->with(['targetProgram', 'targetCurriculumVersion', 'term'])
            ->where('student_profile_id', $student->id)
            ->where('type', StudentLifecycleChange::TypeProgramShift)
            ->where('state', StudentLifecycleChange::StateApplied)
            ->where('target_curriculum_version_id', $student->curriculum_version_id)
            ->latest('effective_on')
            ->latest('id')
            ->first();

        if (! $shift instanceof StudentLifecycleChange) {
            return null;
        }

        $enrolledSinceShift = Enrollment::query()
            ->where('student_profile_id', $student->id)
            ->whereNotNull('officially_enrolled_at')
            ->where(function ($query) use ($shift): void {
                $query->where('term_id', $shift->term_id);

                $shiftTermStartsOn = $shift->term?->starts_on?->toDateString();
                if ($shiftTermStartsOn !== null) {
                    $query->orWhere(function ($laterTermQuery) use ($shift, $shiftTermStartsOn): void {
                        $laterTermQuery
                            ->whereHas('term', fn ($termQuery) => $termQuery->whereDate('starts_on', '>=', $shiftTermStartsOn))
                            ->when(
                                $shift->created_at !== null,
                                fn ($timeQuery) => $timeQuery->where('officially_enrolled_at', '>=', $shift->created_at),
                            );
                    });
                }
            })
            ->exists();

        return $enrolledSinceShift ? null : $shift;
    }

    /** @return Collection<int, array{code: string, label: string, details: string, subjects: list<string>}> */
    private function shifteeReasons(StudentProfile $student, ?StudentLifecycleChange $shift = null): Collection
    {
        $shift ??= $this->activeUnenrolledShift($student);

        if (! $shift instanceof StudentLifecycleChange) {
            return collect();
        }

        $credited = ProgramShiftCreditEntry::query()
            ->where('student_lifecycle_change_id', $shift->id)
            ->where('treatment', ProgramShiftCreditEntry::TreatmentAccepted)
            ->where('state', ProgramShiftCreditEntry::StateRecorded)
            ->count();
        $total = CurriculumEntry::query()->where('curriculum_version_id', $student->curriculum_version_id)->count();

        return collect([$this->reason(
            self::ReasonShiftee,
            'Shiftee',
            'Shifted to '.($shift->targetProgram?->name ?? 'a new program').'. Credited subjects: '.$credited.' / '.$total.'. Remaining: '.max(0, $total - $credited).'.',
            [],
        )]);
    }

    /**
     * @param  list<string>  $subjects
     * @param  list<array<string, mixed>>  $origins
     * @return array{code: string, label: string, details: string, subjects: list<string>, origins: list<array<string, mixed>>}
     */
    private function reason(string $code, string $label, string $details, array $subjects, array $origins = []): array
    {
        return [
            'code' => $code,
            'label' => $label,
            'details' => $details,
            'subjects' => array_values($subjects),
            'origins' => array_values($origins),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  Collection<int, CurriculumEntry>  $entriesBySpecId
     * @return array{
     *     course_id: ?int,
     *     course_code: string,
     *     course_title: ?string,
     *     result: string,
     *     reason_code: string,
     *     year_level: ?int,
     *     term_label: ?string,
     *     academic_year_label: ?string,
     *     label: string
     * }
     */
    private function buildOrigin(array $result, string $reasonCode, Collection $entriesBySpecId): array
    {
        $spec = $result['course_specification'] ?? null;
        $specId = $spec?->id !== null ? (int) $spec->id : null;
        $courseId = $spec?->course_id !== null ? (int) $spec->course_id : null;
        /** @var CurriculumEntry|null $fallbackEntry */
        $fallbackEntry = $specId !== null ? $entriesBySpecId->get($specId) : null;

        $rawYear = $result['year_level']
            ?? ($result['prior_credit'] ?? null)?->curriculumEntry?->year_level
            ?? ($result['course_enrollment'] ?? null)?->termOffering?->curriculumEntry?->year_level
            ?? $fallbackEntry?->year_level;
        $yearLevel = is_numeric($rawYear)
            ? (int) $rawYear
            : TermCohort::parseYearLevelValue($rawYear);
        if ($yearLevel !== null && $yearLevel <= 0) {
            $yearLevel = null;
        }

        $term = $result['term'] ?? null;
        $rawTermLabel = $term instanceof Term
            ? $term->label
            : ($result['period_label'] ?? null);
        $termLabel = filled($rawTermLabel) && ! in_array((string) $rawTermLabel, ['Prior Term', 'Recorded Term'], true)
            ? trim((string) $rawTermLabel)
            : ($fallbackEntry !== null && filled($fallbackEntry->term_label) ? trim((string) $fallbackEntry->term_label) : null);

        $rawAyLabel = $term instanceof Term
            ? $term->academicYear?->label
            : ($result['academic_year_label'] ?? null);
        $ayLabel = filled($rawAyLabel) && (string) $rawAyLabel !== 'Prior Institutional Record'
            ? trim((string) $rawAyLabel)
            : null;

        $verb = match ($reasonCode) {
            self::ReasonFailed => 'Failed',
            self::ReasonIncomplete => 'INC',
            self::ReasonDroppedSubject => 'Dropped',
            self::ReasonDroppedTerm => 'Withdrawn',
            default => 'Unresolved',
        };

        $location = implode(', ', array_filter([
            $yearLevel !== null ? 'Year '.$yearLevel : null,
            $termLabel,
        ]));
        $aySuffix = $ayLabel !== null ? " ({$ayLabel})" : '';
        $label = $location !== ''
            ? "{$verb} in {$location}{$aySuffix}"
            : ($aySuffix !== '' ? "{$verb}{$aySuffix}" : $verb);

        return [
            'course_id' => $courseId,
            'course_code' => $this->subjectCode($result),
            'course_title' => $spec?->title,
            'result' => (string) ($result['result'] ?? ''),
            'reason_code' => $reasonCode,
            'year_level' => $yearLevel,
            'term_label' => $termLabel,
            'academic_year_label' => $ayLabel,
            'label' => $label,
        ];
    }

    /** @param array<string, mixed> $result */
    private function subjectCode(array $result): string
    {
        return (string) ($result['course_specification']?->course?->code ?? 'Subject');
    }

    /** @param array<string, mixed> $result */
    private function subjectLabel(array $result): string
    {
        $title = $result['course_specification']?->title;

        return $this->subjectCode($result).($title ? ' – '.$title : '');
    }

    /** @param array<string, mixed> $result */
    private function resultTermLabel(array $result): string
    {
        $term = $result['term'] ?? null;
        if ($term instanceof Term) {
            return $this->termLabel($term);
        }

        $priorLabel = collect([
            $result['period_label'] ?? null,
            $result['academic_year_label'] ?? null,
        ])->filter()->implode(' ');

        return $priorLabel !== '' ? $priorLabel : 'an earlier term';
    }

    private function termLabel(?Term $term): string
    {
        return $term === null ? 'an earlier term' : collect([$term->label, $term->academicYear?->label])->filter()->implode(' ');
    }
}
