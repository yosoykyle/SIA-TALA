<?php

namespace App\Actions\Enrollment;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Finance\AccountingNotificationService;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Models\CorVersion;
use App\Models\CourseDropRecord;
use App\Models\CourseEnrollment;
use App\Models\CourseRequirement;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationLateAuthority;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordCourseDrop
{
    public function __construct(
        private readonly CalendarPhaseGateService $calendar,
        private readonly RegistrationNotificationLedger $notifications,
        private readonly SynchronizeOfficialGradeRoster $rosters,
        private readonly RegistrationAcademicEligibilityQuery $eligibility,
    ) {}

    public function execute(
        Enrollment $enrollment,
        CourseEnrollment $course,
        User $actor,
        string $reason,
        string $authorityReference = '',
        ?RegistrationLateAuthority $lateAuthority = null,
    ): CourseDropRecord {
        if (! $actor->canAuthenticate()
            || ! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only authorized Registrar staff may record a Course Drop.');
        }

        SeparationOfDuties::authorizeNotSelfEnrollment($actor, $enrollment);

        $drop = DB::transaction(function () use ($enrollment, $course, $actor, $reason, $authorityReference, $lateAuthority): CourseDropRecord {
            $lockedEnrollment = Enrollment::query()->with('studentProfile')->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            SeparationOfDuties::authorizeNotSelfEnrollment($actor, $lockedEnrollment);
            $lockedCourse = CourseEnrollment::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $currentCor = CorVersion::query()->whereKey($lockedEnrollment->current_cor_version_id)->lockForUpdate()->first();

            $late = $lateAuthority instanceof RegistrationLateAuthority
                ? RegistrationLateAuthority::query()->whereKey($lateAuthority->id)->lockForUpdate()->first()
                : null;
            if (! $late instanceof RegistrationLateAuthority) {
                $this->calendar->assertCourseDropWindowOpen((int) $lockedEnrollment->term_id);
            }

            if ($lockedEnrollment->canonical_outcome !== Enrollment::OutcomeOfficiallyEnrolled
                || (int) $lockedCourse->enrollment_id !== (int) $lockedEnrollment->id
                || ! $lockedCourse->is_current || ! $currentCor instanceof CorVersion
                || blank($reason)) {
                throw ValidationException::withMessages(['drop' => 'Course Drop requires a current official course, reason, and COR source.']);
            }

            if ($late instanceof RegistrationLateAuthority
                && (blank($authorityReference)
                    || (int) $late->enrollment_id !== (int) $lockedEnrollment->id
                    || (int) $late->term_id !== (int) $lockedEnrollment->term_id
                    || $late->action_type !== RegistrationLateAuthority::ActionCourseDrop
                    || (int) $late->before_course_enrollment_id !== (int) $lockedCourse->id
                    || $late->after_section_id !== null
                    || $late->authority_reference !== $authorityReference
                    || $late->consumed_at !== null
                    || $late->effective_at?->isFuture())) {
                throw ValidationException::withMessages(['late_authority' => 'The late approval is not yet effective, already used, or does not match this subject drop.']);
            }

            $remainingActiveCourses = CourseEnrollment::query()
                ->with('termOffering.curriculumEntry.courseSpecification')
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('is_current', true)
                ->where('status', CourseEnrollment::StatusActive)
                ->whereKeyNot($lockedCourse->id)
                ->lockForUpdate()
                ->get();

            if ($lockedCourse->status !== CourseEnrollment::StatusActive || $remainingActiveCourses->isEmpty()) {
                throw ValidationException::withMessages(['drop' => 'Dropping the final active course requires a full program withdrawal rather than a Course Drop.']);
            }

            if ($lockedCourse->gradeRosterRow()->whereNotNull('released_at')->exists()) {
                throw ValidationException::withMessages(['drop' => 'A released academic result requires the controlled academic-record correction workflow before Course Drop.']);
            }

            $this->assertRemainingCorequisitesSatisfied($lockedEnrollment, $remainingActiveCourses);

            $lockedCourse->update(['is_current' => false, 'status' => CourseEnrollment::StatusDropped, 'effective_until' => now(), 'dropped_at' => now(), 'status_reason' => $reason]);
            $lockedEnrollment->termAccount()->update(['state' => TermAccount::StateOpen]);
            $record = CourseDropRecord::query()->create([
                'enrollment_id' => $lockedEnrollment->id,
                'course_enrollment_id' => $lockedCourse->id,
                'authority_reference' => filled($authorityReference) ? $authorityReference : null,
                'reason' => $reason,
                'finance_state' => 'AccountingReviewPending',
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
            ]);
            $late?->update(['consumed_at' => now()]);

            RegistrationCaseEvent::query()->create([
                'enrollment_id' => $lockedEnrollment->id,
                'sequence' => ((int) $lockedEnrollment->registrationEvents()->lockForUpdate()->max('sequence')) + 1,
                'event_type' => $late instanceof RegistrationLateAuthority ? 'LateAuthorizedCourseDrop' : 'CourseDrop',
                'from_outcome' => $lockedEnrollment->canonical_outcome,
                'to_outcome' => $lockedEnrollment->canonical_outcome,
                'reason' => $reason,
                'authority_reference' => filled($authorityReference) ? $authorityReference : null,
                'actor_id' => $actor->id,
                'recorded_at' => now(),
            ]);

            $lockedEnrollment->loadMissing('studentSection');
            $snapshot = $currentCor->snapshot;
            $snapshot['student_section_id'] = $lockedEnrollment->student_section_id;
            $snapshot['student_section_reference'] = $lockedEnrollment->studentSection?->reference;
            $snapshot['courses'] = collect($snapshot['courses'] ?? [])->reject(fn (array $row): bool => (int) $row['course_enrollment_id'] === (int) $lockedCourse->id)->values()->all();
            $snapshot['change'] = ['type' => 'CourseDrop', 'record_id' => $record->id, 'finance_state' => 'AccountingReviewPending'];
            $snapshot['issued_by_user_id'] = $actor->id;
            $snapshot['issued_by_name'] = $actor->getFilamentName();
            $snapshot['issued_at'] = now()->toIso8601String();
            $successor = CorVersion::query()->create([
                'enrollment_id' => $lockedEnrollment->id,
                'supersedes_version_id' => $currentCor->id,
                'version' => $currentCor->version + 1,
                'registration_proposal_version_id' => $currentCor->registration_proposal_version_id,
                'assessment_id' => $currentCor->assessment_id,
                'published_timetable_version_id' => $currentCor->published_timetable_version_id,
                'snapshot' => $snapshot,
                'content_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
                'issued_by' => $actor->id,
                'issued_at' => now(),
            ]);
            $lockedEnrollment->update(['current_cor_version_id' => $successor->id, 'lock_version' => $lockedEnrollment->lock_version + 1]);

            $this->rosters->forSections([$lockedCourse->section_id], $actor);

            app(AccountingNotificationService::class)->notifyCourseDropForAssessmentReview($lockedEnrollment);

            return $record;
        }, attempts: 3);
        $this->notifications->recordCourseDrop($drop);

        return $drop;
    }

    /** @param Collection<int, CourseEnrollment> $remainingActiveCourses */
    private function assertRemainingCorequisitesSatisfied(Enrollment $enrollment, Collection $remainingActiveCourses): void
    {
        $remainingSpecificationIds = $remainingActiveCourses
            ->pluck('termOffering.curriculumEntry.course_specification_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($remainingSpecificationIds->isEmpty()) {
            return;
        }

        $requirements = CourseRequirement::query()
            ->with('relatedCourse')
            ->whereIn('course_specification_id', $remainingSpecificationIds)
            ->where('state', CourseRequirement::StateActive)
            ->where('rule_type', CourseRequirement::TypeCorequisite)
            ->get()
            ->groupBy(fn (CourseRequirement $requirement): string => $requirement->course_specification_id.':'.$requirement->group_key);

        if ($requirements->isEmpty()) {
            return;
        }

        $remainingCourseIds = $remainingActiveCourses
            ->pluck('termOffering.curriculumEntry.courseSpecification.course_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $satisfiedCourseIds = collect();
        $profile = $enrollment->studentProfile;

        if ($profile instanceof StudentProfile) {
            $priorPassedCourseIds = PriorAcademicCredit::query()
                ->active()
                ->where('student_profile_id', $profile->id)
                ->with('courseSpecification')
                ->get()
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing())
                ->pluck('courseSpecification.course_id')
                ->filter()
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values();

            $satisfiedCourseIds = $this->eligibility->satisfiedCourseIds($profile)
                ->merge($this->eligibility->expandWithEquivalentCourseIds($priorPassedCourseIds))
                ->unique()
                ->values();
        }

        foreach ($requirements as $alternatives) {
            $passes = $alternatives->contains(fn (CourseRequirement $requirement): bool => $remainingCourseIds->contains((int) $requirement->related_course_id)
                || $satisfiedCourseIds->contains((int) $requirement->related_course_id));

            if (! $passes) {
                $codes = $alternatives->pluck('relatedCourse.code')->filter()->implode(' or ');

                throw ValidationException::withMessages([
                    'drop' => 'Dropping this subject would leave a remaining active subject missing its required corequisite'.($codes !== '' ? ": {$codes}" : '').'.',
                ]);
            }
        }
    }
}
