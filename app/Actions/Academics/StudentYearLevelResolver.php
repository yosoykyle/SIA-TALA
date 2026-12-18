<?php

namespace App\Actions\Academics;

use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Models\CurriculumEntry;
use App\Models\PriorAcademicCredit;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentProfile;
use App\Models\TermCohort;
use Illuminate\Support\Collection;

/**
 * Universal year-level standing resolver (#94).
 *
 * Computes a student's official year standing (1..N) from cumulative earned + credited curriculum
 * units (respecting any optional Registrar override recorded during Transfer Crediting), rather
 * than inflating standing to the highest single subject year level in a mixed load.
 */
class StudentYearLevelResolver
{
    public const SourceRegistrarOverride = 'registrar_override';

    public const SourceEarnedUnits = 'earned_units';

    public const SourceEntryDefault = 'entry_default';

    public function __construct(
        private readonly RegistrationAcademicEligibilityQuery $eligibility,
    ) {}

    public function resolveYearNumber(StudentProfile $profile): int
    {
        return $this->forStudent($profile)['year_number'];
    }

    /**
     * @param  iterable<mixed>|null  $activeCourseLevels
     * @return array{
     *     year_number: int,
     *     year_label: string,
     *     is_mixed_load: bool,
     *     display_label: string,
     *     source: string
     * }
     */
    public function forStudent(StudentProfile $profile, ?iterable $activeCourseLevels = null): array
    {
        $profile->loadMissing('program');

        $entries = $profile->curriculum_version_id !== null
            ? CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $profile->curriculum_version_id)
                ->get()
            : collect();

        $activePriorCredits = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $profile->id)
            ->get();

        $satisfiedCourseIds = $this->eligibility->satisfiedCourseIds($profile);
        $totalYears = $this->resolveProgramYearSpan($entries, $profile, $activePriorCredits);

        $earnedUnitYear = 1;
        $source = self::SourceEntryDefault;

        if ($entries->isNotEmpty()) {
            $earnedUnitYear = self::resolveYearFromEntries(
                $entries,
                $satisfiedCourseIds,
                $totalYears,
            );
            $source = $satisfiedCourseIds->isNotEmpty()
                ? self::SourceEarnedUnits
                : self::SourceEntryDefault;
        } elseif ($activePriorCredits->isNotEmpty()) {
            $highestCompletedYear = $activePriorCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing() && $credit->year_level !== null && $credit->year_level > 0)
                ->max('year_level');

            if (is_numeric($highestCompletedYear) && (int) $highestCompletedYear > 0) {
                $earnedUnitYear = min((int) $highestCompletedYear + 1, $totalYears);
                $source = self::SourceEarnedUnits;
            }
        }

        $override = $this->effectiveOverrideYear($profile);
        $yearNumber = $earnedUnitYear;

        if ($override !== null && $override > 0) {
            $clampedOverride = min($override, max($totalYears, $override));
            if ($clampedOverride >= $earnedUnitYear) {
                $yearNumber = $clampedOverride;
                $source = self::SourceRegistrarOverride;
            }
        }

        $yearNumber = max(1, $yearNumber);
        $distinctActiveLevels = self::distinctLevels($activeCourseLevels ?? []);
        if ($source === self::SourceEntryDefault && count($distinctActiveLevels) === 1) {
            $yearNumber = $distinctActiveLevels[0];
        }
        $yearLabel = YearLevelStanding::label($yearNumber);
        $isMixedLoad = count($distinctActiveLevels) > 1;

        return [
            'year_number' => $yearNumber,
            'year_label' => $yearLabel,
            'is_mixed_load' => $isMixedLoad,
            'display_label' => $isMixedLoad ? $yearLabel.YearLevelStanding::MixedLoadNote : $yearLabel,
            'source' => $source,
        ];
    }

    /**
     * Resolves year standing directly from a recorded transfer credit evaluation
     * (used before official enrollment creates a StudentProfile, e.g. fee plan calculation).
     */
    public static function resolveYearNumberForEvaluation(RegistrationCreditEvaluation $evaluation): int
    {
        $entries = CurriculumEntry::query()
            ->with('courseSpecification')
            ->where('curriculum_version_id', $evaluation->curriculum_version_id)
            ->get();

        $creditedEntryIds = array_map(
            fn (mixed $id): int => (int) $id,
            $evaluation->credited_curriculum_entry_ids ?? [],
        );

        $creditedCourseIds = $entries
            ->whereIn('id', $creditedEntryIds)
            ->pluck('courseSpecification.course_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $earnedUnitYear = self::resolveYearFromEntries($entries, $creditedCourseIds);
        $override = $evaluation->assessed_year_level !== null && $evaluation->assessed_year_level > 0
            ? (int) $evaluation->assessed_year_level
            : null;

        if ($override !== null && $override >= $earnedUnitYear) {
            return max(1, $override);
        }

        return max(1, $earnedUnitYear);
    }

    /**
     * Computes dynamic 1..N year standing from a curriculum's actual per-year credit-unit
     * distribution using a non-compounding 75% per-year bracket: a student promotes to
     * Year Y once cumulative earned/credited units reach prior years + 75% of Year Y-1.
     *
     * @param  Collection<int, CurriculumEntry>  $entries
     * @param  Collection<int, int>  $satisfiedCourseIds
     */
    public static function resolveYearFromEntries(
        Collection $entries,
        Collection $satisfiedCourseIds,
        ?int $durationYears = null,
    ): int {
        if ($entries->isEmpty()) {
            return 1;
        }

        $totalUnits = (float) $entries->sum(
            fn (CurriculumEntry $entry): float => max(0.0, (float) ($entry->courseSpecification?->credit_units ?? 0)),
        );
        $useUnitWeights = $totalUnits > 0.0;

        $weightByYear = [];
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
            }
        }

        if ($earnedWeight <= 0.0) {
            return 1;
        }

        $totalYears = max(1, (int) ($maxEntryYear ?? $durationYears ?? 1));
        $placedWeight = array_sum($weightByYear);

        if ($placedWeight <= 0.0) {
            $earnedRatio = min(1.0, max(0.0, $earnedWeight / max(1.0, $totalWeight)));

            return min($totalYears, max(1, (int) floor(round($earnedRatio * $totalYears, 9)) + 1));
        }

        $cumulativeByYear = [];
        $runningTotal = 0.0;

        for ($year = 1; $year <= $totalYears; $year++) {
            $runningTotal += (float) ($weightByYear[$year] ?? 0.0);
            $cumulativeByYear[$year] = $runningTotal;
        }

        for ($candidateYear = $totalYears; $candidateYear >= 2; $candidateYear--) {
            $previousYear = $candidateYear - 1;
            $previousYearWeight = (float) ($weightByYear[$previousYear] ?? 0.0);
            if ($previousYearWeight <= 0.0) {
                continue;
            }

            $requiredCumulative = (float) ($cumulativeByYear[$previousYear] ?? 0.0);
            if ($requiredCumulative <= 0.0) {
                continue;
            }

            $tolerance = round($previousYearWeight * 0.25, 6);
            $threshold = round(max(0.0, $requiredCumulative - $tolerance), 6);

            if ($earnedWeight + 1e-6 >= $threshold) {
                return $candidateYear;
            }
        }

        return 1;
    }

    /**
     * @param  iterable<mixed>  $rawLevels
     * @return list<int>
     */
    public static function distinctLevels(iterable $rawLevels): array
    {
        $levels = [];
        foreach ($rawLevels as $raw) {
            $parsed = TermCohort::parseYearLevelValue($raw);
            if ($parsed !== null && $parsed > 0) {
                $levels[$parsed] = true;
            }
        }

        $keys = array_keys($levels);
        sort($keys);

        return $keys;
    }

    /**
     * @param  iterable<mixed>  $rawLevels
     */
    public static function hasMixedLevels(iterable $rawLevels): bool
    {
        return count(self::distinctLevels($rawLevels)) > 1;
    }

    private function effectiveOverrideYear(StudentProfile $profile): ?int
    {
        $effective = RegistrationCreditEvaluation::effectiveForStudent($profile);
        if ($effective instanceof RegistrationCreditEvaluation && $effective->assessed_year_level !== null && $effective->assessed_year_level > 0) {
            return (int) $effective->assessed_year_level;
        }

        return null;
    }

    /**
     * @param  Collection<int, CurriculumEntry>  $entries
     * @param  Collection<int, PriorAcademicCredit>  $activePriorCredits
     */
    private function resolveProgramYearSpan(
        Collection $entries,
        StudentProfile $profile,
        Collection $activePriorCredits,
    ): int {
        $maxEntryYear = $entries
            ->map(fn (CurriculumEntry $entry): int => CurriculumEntry::parseYearLevelNumber($entry->year_level))
            ->filter(fn (int $year): bool => $year > 0)
            ->max();

        if (is_numeric($maxEntryYear) && (int) $maxEntryYear > 0) {
            return (int) $maxEntryYear;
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
}
