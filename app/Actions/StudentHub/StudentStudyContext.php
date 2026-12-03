<?php

namespace App\Actions\StudentHub;

use App\Actions\Academics\YearLevelStanding;
use App\Actions\Enrollment\CurrentOfficialEnrollmentResolver;
use App\Actions\Enrollment\EnrollmentAcademicContextResolver;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Models\CurriculumEntry;
use App\Models\PriorAcademicCredit;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Collection;

class StudentStudyContext
{
    public function __construct(
        private CurrentOfficialEnrollmentResolver $officialEnrollment,
        private EnrollmentAcademicContextResolver $academicContext,
        private RegistrationAcademicEligibilityQuery $eligibility,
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
                $provisionalLevels = $this->provisionalLevels($profile);
                if ($provisionalLevels !== []) {
                    $provisionalLabels = array_map(
                        fn (string $level): string => self::formatLevelLabel($level),
                        $provisionalLevels,
                    );

                    return array_replace($context, [
                        'curriculum_levels' => $provisionalLevels,
                        'study_level_label' => count($provisionalLabels) === 1
                            ? $provisionalLabels[0]
                            : (YearLevelStanding::describe($provisionalLevels) ?? 'Mixed levels ('.implode(', ', $provisionalLabels).')'),
                    ]);
                }
            }

            return $context;
        }

        $enrollment->loadMissing('term.academicYear');
        $levels = $this->academicContext->forEnrollment($enrollment)['curriculum_levels'];
        $labels = array_map(fn (string $level): string => self::formatLevelLabel($level), $levels);

        return array_replace($context, [
            'curriculum_levels' => $levels,
            'study_level_label' => match (count($labels)) {
                0 => 'Unavailable',
                1 => $labels[0],
                // #117: a mixed load shows its highest year level, the same as every other screen.
                default => YearLevelStanding::describe($levels) ?? 'Mixed levels ('.implode(', ', $labels).')',
            },
            'semester' => Term::typeOptions()[$enrollment->term?->type] ?? null,
            'academic_year' => $enrollment->term?->academicYear?->label,
            'term_label' => $enrollment->term?->label,
            'enrollment_id' => (int) $enrollment->getKey(),
            'is_official' => true,
        ]);
    }

    /**
     * Derives provisional year standing for continuing/migrated students with active
     * prior credits (or completed prior-term subjects) who do not yet have a current
     * official TALA enrollment, using dynamic N-year cumulative curriculum unit brackets.
     *
     * @return list<string>
     */
    private function provisionalLevels(StudentProfile $profile): array
    {
        $activePriorCredits = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $profile->id)
            ->get();
        $satisfiedCourseIds = $this->eligibility->satisfiedCourseIds($profile);

        if ($activePriorCredits->isEmpty() && $satisfiedCourseIds->isEmpty()) {
            return [];
        }

        if ($profile->curriculum_version_id !== null) {
            $entries = CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $profile->curriculum_version_id)
                ->get();

            if ($entries->isNotEmpty()) {
                return [(string) $this->resolveCurriculumProvisionalYear(
                    $entries,
                    $satisfiedCourseIds,
                    $profile,
                    $activePriorCredits,
                )];
            }
        }

        $highestCompletedYear = $activePriorCredits
            ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing() && $credit->year_level !== null && $credit->year_level > 0)
            ->max('year_level');

        if (is_numeric($highestCompletedYear) && (int) $highestCompletedYear > 0) {
            $maxDuration = max(1, (int) ($profile->program?->duration_years ?: ((int) $highestCompletedYear + 1)));
            $nextYear = min((int) $highestCompletedYear + 1, $maxDuration);

            return [(string) $nextYear];
        }

        return [];
    }

    /**
     * Computes dynamic 1..N provisional year standing from the curriculum's actual per-year
     * credit-unit distribution with tolerance for one back subject (and graceful fallback to
     * subject counts or proportional 1/N brackets when unit or year metadata is absent).
     *
     * @param  Collection<int, CurriculumEntry>  $entries
     * @param  Collection<int, int>  $satisfiedCourseIds
     * @param  Collection<int, PriorAcademicCredit>  $activePriorCredits
     */
    private function resolveCurriculumProvisionalYear(
        Collection $entries,
        Collection $satisfiedCourseIds,
        StudentProfile $profile,
        Collection $activePriorCredits,
    ): int {
        $totalUnits = (float) $entries->sum(
            fn (CurriculumEntry $entry): float => max(0.0, (float) ($entry->courseSpecification?->credit_units ?? 0)),
        );
        $useUnitWeights = $totalUnits > 0.0;

        $weightByYear = [];
        $maxItemWeightByYear = [];
        $totalWeight = 0.0;
        $earnedWeight = 0.0;
        $maxEntryYear = null;

        foreach ($entries as $entry) {
            $itemWeight = $useUnitWeights
                ? max(0.0, (float) ($entry->courseSpecification?->credit_units ?? 0))
                : 1.0;
            $courseId = $entry->courseSpecification?->course_id;
            $isEarned = $courseId !== null && $satisfiedCourseIds->contains((int) $courseId);

            $totalWeight += $itemWeight;
            if ($isEarned) {
                $earnedWeight += $itemWeight;
            }

            $entryYear = CurriculumEntry::parseYearLevelNumber($entry->year_level);
            if ($entryYear > 0) {
                $maxEntryYear = $maxEntryYear === null ? $entryYear : max($maxEntryYear, $entryYear);
                $weightByYear[$entryYear] = ($weightByYear[$entryYear] ?? 0.0) + $itemWeight;
                $maxItemWeightByYear[$entryYear] = max($maxItemWeightByYear[$entryYear] ?? 0.0, $itemWeight);
            }
        }

        if ($earnedWeight <= 0.0) {
            return 1;
        }

        $totalYears = $this->resolveProgramYearSpan($maxEntryYear, $profile, $activePriorCredits);
        $placedWeight = array_sum($weightByYear);

        if ($placedWeight <= 0.0) {
            $earnedRatio = min(1.0, max(0.0, $earnedWeight / max(1.0, $totalWeight)));

            return min($totalYears, max(1, (int) floor(round($earnedRatio * $totalYears, 9)) + 1));
        }

        $cumulativeByYear = [];
        $maxCourseThroughYear = [];
        $runningTotal = 0.0;
        $runningMaxCourse = 0.0;

        for ($year = 1; $year <= $totalYears; $year++) {
            $runningTotal += (float) ($weightByYear[$year] ?? 0.0);
            $runningMaxCourse = max($runningMaxCourse, (float) ($maxItemWeightByYear[$year] ?? 0.0));
            $cumulativeByYear[$year] = $runningTotal;
            $maxCourseThroughYear[$year] = $runningMaxCourse;
        }

        for ($candidateYear = $totalYears; $candidateYear >= 2; $candidateYear--) {
            $previousYear = $candidateYear - 1;
            if (($weightByYear[$previousYear] ?? 0.0) <= 0.0) {
                continue;
            }

            $requiredCumulative = (float) ($cumulativeByYear[$previousYear] ?? 0.0);
            if ($requiredCumulative <= 0.0) {
                continue;
            }

            // Allow up to one back subject's unit weight, capped at ~34% of cumulative units so
            // half-completed small fixtures (e.g. 1 of 2 subjects in Year 1) are not promoted early.
            $singleCourseAllowance = (float) ($maxCourseThroughYear[$previousYear] ?? 0.0);
            $tolerance = min($singleCourseAllowance, round($requiredCumulative * 0.34, 6));
            $threshold = round(max(0.0, $requiredCumulative - $tolerance), 6);

            if ($earnedWeight + 1e-6 >= $threshold) {
                return $candidateYear;
            }
        }

        return 1;
    }

    /**
     * @param  Collection<int, PriorAcademicCredit>  $activePriorCredits
     */
    private function resolveProgramYearSpan(
        ?int $maxEntryYear,
        StudentProfile $profile,
        Collection $activePriorCredits,
    ): int {
        if ($maxEntryYear !== null && $maxEntryYear > 0) {
            return $maxEntryYear;
        }

        $programDuration = (int) ($profile->program?->duration_years ?? 0);
        if ($programDuration > 0) {
            return $programDuration;
        }

        $highestCreditYear = $activePriorCredits
            ->map(fn (PriorAcademicCredit $credit): int => (int) ($credit->year_level ?? 0))
            ->filter(fn (int $year): bool => $year > 0)
            ->max();

        return is_numeric($highestCreditYear) && (int) $highestCreditYear > 0
            ? (int) $highestCreditYear
            : 1;
    }

    private static function formatLevelLabel(string $level): string
    {
        return ctype_digit($level) ? 'Year '.$level : $level;
    }
}
