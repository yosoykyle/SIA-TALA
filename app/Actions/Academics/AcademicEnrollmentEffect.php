<?php

namespace App\Actions\Academics;

use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\Grades\GradeWindowService;
use App\Actions\Grades\IncDeadlineService;
use App\Models\AcademicDecision;
use App\Models\CurriculumEntry;
use App\Models\ProgramShiftCreditEntry;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use Illuminate\Support\Collection;

class AcademicEnrollmentEffect
{
    public const SourceReleasedRecords = 'Current released academic and lifecycle records';

    public function __construct(
        private readonly OfficialCourseResultProjection $results,
        private readonly ?GradeWindowService $gradeWindows = null,
    ) {}

    private function gradeWindows(): GradeWindowService
    {
        return $this->gradeWindows ?? app(GradeWindowService::class);
    }

    /**
     * `student_reason` is the plain-language Student Hub wording, present when it differs from the staff-facing reason.
     *
     * @return array{effect: string, source: string, reason: string, student_reason?: string}
     */
    public function forStudent(StudentProfile $student, ?Term $term = null): array
    {
        if ($student->lifecycle_status === StudentProfile::LifecycleCompleted
            && $student->archived_at === null
            && $student->merged_into_id === null) {
            return [
                'effect' => AcademicDecision::EffectAllowed,
                'source' => 'Completed program lifecycle',
                'reason' => 'Program requirements are already completed.',
            ];
        }

        if ($student->blocksEnrollmentByLifecycle()) {
            return [
                'effect' => AcademicDecision::EffectBlocked,
                'source' => 'Current student lifecycle',
                'reason' => 'The current recorded lifecycle state blocks enrollment.',
            ];
        }

        $schoolDate = today('Asia/Manila')->toDateString();
        $decision = AcademicDecision::query()
            ->where('student_profile_id', $student->id)
            ->where('state', AcademicDecision::StateActive)
            ->whereDate('effective_from', '<=', $schoolDate)
            ->where(fn ($query) => $query->whereNull('term_id')->when($term, fn ($termQuery) => $termQuery->orWhere('term_id', $term->id)))
            ->orderByDesc('term_id')
            ->latest('recorded_at')
            ->latest('id')
            ->get()
            ->unique('term_id')
            ->first(fn (AcademicDecision $decision): bool => $decision->effective_until === null
                || $decision->effective_until->toDateString() >= $schoolDate);

        if ($decision instanceof AcademicDecision) {
            return [
                'effect' => $decision->effect,
                'source' => $decision->authority_reference ?: 'Recorded academic decision',
                'reason' => $decision->reason,
            ];
        }

        $attemptsByCourse = $this->results->forStudent($student)
            ->filter(fn (array $result): bool => $result['course_specification']?->course_id !== null)
            ->groupBy(fn (array $result): int => (int) $result['course_specification']->course_id);
        $creditedCourseIds = $this->creditedCourseIds($student);

        $requiresAdvising = $attemptsByCourse->contains(function (Collection $attempts, int $courseId) use ($creditedCourseIds): bool {
            if ($creditedCourseIds->contains($courseId)
                || $attempts->contains(fn (array $attempt): bool => RegistrationAcademicEligibilityQuery::isPassingResult($attempt['result'] ?? null))) {
                return false;
            }

            return $attempts->contains(function (array $result): bool {
                $pendingOverdue = ! $result['outcome_complete']
                    && $result['term'] instanceof Term
                    && $this->gradeWindows()->hasGradeEntryClosedForTerm($result['term'])
                    && ! $this->gradeWindows()->hasActiveLateAuthorizationForCourseEnrollment($result['course_enrollment'] ?? null);

                return $pendingOverdue
                    || GradeOutcomePresenter::isDroppedOrWithdrawnCode($result['result'])
                    || ($result['result'] === 'INC' && ($result['inc_state'] ?? null) !== IncDeadlineService::StateCompletionOpen)
                    || GradeOutcomePresenter::isFailingNumericResult($result['result']);
            });
        });

        if ($requiresAdvising) {
            return [
                'effect' => AcademicDecision::EffectAdvisingRequired,
                'source' => 'Released academic-record projection',
                'reason' => 'Current unresolved or deficient course results require an individually advised selection; only affected prerequisites remain unavailable.',
                'student_reason' => 'You have an unreleased or deficient subject result; contact your professor or instructor first if a grade is missing. You can still enroll in eligible subjects next term while only dependent subjects stay on hold.',
            ];
        }

        return [
            'effect' => AcademicDecision::EffectAllowed,
            'source' => self::SourceReleasedRecords,
            'reason' => 'No recorded academic or lifecycle authority blocks ordinary curriculum placement.',
        ];
    }

    /** @return Collection<int, int> */
    private function creditedCourseIds(StudentProfile $student): Collection
    {
        $transferEntryIds = RegistrationCreditEvaluation::creditedEntryIdsForStudent($student);
        $transferCourseIds = $transferEntryIds !== []
            ? CurriculumEntry::query()
                ->with('courseSpecification')
                ->whereIn('id', $transferEntryIds)
                ->get()
                ->pluck('courseSpecification.course_id')
            : collect();

        $shiftCreditCourseIds = ProgramShiftCreditEntry::query()
            ->with('curriculumEntry.courseSpecification')
            ->where('treatment', ProgramShiftCreditEntry::TreatmentAccepted)
            ->where('state', ProgramShiftCreditEntry::StateRecorded)
            ->whereHas('curriculumEntry', fn ($query) => $query->where('curriculum_version_id', $student->curriculum_version_id))
            ->whereHas('lifecycleChange', fn ($query) => $query
                ->where('student_profile_id', $student->id)
                ->where('state', StudentLifecycleChange::StateApplied))
            ->get()
            ->filter(fn (ProgramShiftCreditEntry $credit): bool => $credit->numeric_grade === null || GradeOutcomePresenter::isPassingNumericResult($credit->numeric_grade))
            ->pluck('curriculumEntry.courseSpecification.course_id');

        return $transferCourseIds
            ->merge($shiftCreditCourseIds)
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
    }
}
