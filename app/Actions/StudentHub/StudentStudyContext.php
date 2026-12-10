<?php

namespace App\Actions\StudentHub;

use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Enrollment\CurrentOfficialEnrollmentResolver;
use App\Actions\Enrollment\EnrollmentAcademicContextResolver;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Models\PriorAcademicCredit;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;

class StudentStudyContext
{
    public function __construct(
        private CurrentOfficialEnrollmentResolver $officialEnrollment,
        private EnrollmentAcademicContextResolver $academicContext,
        private RegistrationAcademicEligibilityQuery $eligibility,
        private StudentYearLevelResolver $yearLevelResolver,
    ) {}

    /**
     * @return array{program_name:?string, curriculum_levels:list<string>, study_level_label:string, semester:?string, academic_year:?string, term_label:?string, enrollment_id:?int, is_official:bool}
     */
    public function forStudent(User $student): array
    {
        $profile = $student->studentProfile()->with('program')->first();
        $enrollment = $profile === null ? null : $this->officialEnrollment->forProfile($profile);
        $context = [
            'program_name' => $profile?->program?->name,
            'curriculum_levels' => [],
            'study_level_label' => 'Unavailable',
            'semester' => null,
            'academic_year' => null,
            'term_label' => null,
            'enrollment_id' => null,
            'is_official' => false,
        ];

        if ($enrollment === null) {
            if ($profile instanceof StudentProfile) {
                $hasPriorOrCredits = PriorAcademicCredit::query()->active()->where('student_profile_id', $profile->id)->exists()
                    || $this->eligibility->satisfiedCourseIds($profile)->isNotEmpty();

                if ($hasPriorOrCredits) {
                    $standing = $this->yearLevelResolver->forStudent($profile);

                    return array_replace($context, [
                        'curriculum_levels' => [(string) $standing['year_number']],
                        'study_level_label' => $standing['display_label'],
                    ]);
                }
            }

            return $context;
        }

        $enrollment->loadMissing('term.academicYear');
        $levels = $this->academicContext->forEnrollment($enrollment)['curriculum_levels'];
        $standing = $profile instanceof StudentProfile
            ? $this->yearLevelResolver->forStudent($profile, $levels)
            : null;

        return array_replace($context, [
            'curriculum_levels' => $levels,
            'study_level_label' => $standing !== null
                ? ($levels === [] && $standing['source'] === StudentYearLevelResolver::SourceEntryDefault ? 'Unavailable' : $standing['display_label'])
                : 'Unavailable',
            'semester' => Term::typeOptions()[$enrollment->term?->type] ?? null,
            'academic_year' => $enrollment->term?->academicYear?->label,
            'term_label' => $enrollment->term?->label,
            'enrollment_id' => (int) $enrollment->getKey(),
            'is_official' => true,
        ]);
    }
}
