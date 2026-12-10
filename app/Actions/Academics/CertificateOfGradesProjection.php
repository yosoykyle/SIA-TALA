<?php

namespace App\Actions\Academics;

use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Completion\TranscriptSignatory;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\StudentLifecycle\HoldEvaluationService;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\Hold;
use App\Models\StudentProfile;
use App\Models\Term;

/**
 * Deterministic per-term Certificate of Grades (COG) projection (#94).
 *
 * Available once every subject for the term has a released academic outcome.
 * Official Registrar prints honor Accounting / record-release holds and include signatory metadata;
 * Unofficial Student Grade Slip copies are never blocked by financial holds (RA 11984 compliant).
 */
class CertificateOfGradesProjection
{
    public function __construct(
        private readonly OfficialCourseResultProjection $results,
        private readonly TermWeightedAverageProjection $termAverages,
        private readonly StudentYearLevelResolver $yearLevelResolver,
        private readonly OfficialOutputRestrictionService $restrictions,
        private readonly HoldEvaluationService $holds,
        private readonly TranscriptSignatory $signatory,
    ) {}

    /**
     * @return array{
     *     available: bool,
     *     has_open_inc: bool,
     *     unavailable_reason: ?string,
     *     official_restricted: bool,
     *     official_restriction_reason: ?string,
     *     term_label: string,
     *     academic_year_label: string,
     *     year_level_label: string,
     *     section_label: string,
     *     total_units: string,
     *     earned_units: string,
     *     term_gpa: ?string,
     *     term_gpa_state: string,
     *     term_gpa_reason: ?string,
     *     rows: list<array{
     *         course_code: string,
     *         course_title: string,
     *         units: string,
     *         grade: string,
     *         remarks: string
     *     }>,
     *     signatory: array{name: ?string, title: ?string, source_version: ?int}
     * }
     */
    public function forStudentAndTerm(StudentProfile $student, Term $term): array
    {
        $student->loadMissing(['user', 'program', 'curriculumVersion']);
        $term->loadMissing('academicYear');

        $termResults = $this->results->forStudent($student, $term);
        $average = $this->termAverages->forResults($termResults, $term);
        $available = $termResults->isNotEmpty()
            && $average['state'] !== AcademicAverageReadiness::GradesNotComplete;
        $hasOpenInc = $average['state'] === AcademicAverageReadiness::IncompleteResultPending;

        $enrollment = Enrollment::query()
            ->with('studentSection')
            ->where('student_profile_id', $student->id)
            ->where('term_id', $term->id)
            ->latest('id')
            ->first();

        $rawLevels = $termResults
            ->map(function (array $result): ?string {
                $level = $result['year_level'] ?? (($result['course_enrollment'] ?? null) instanceof CourseEnrollment
                    ? $result['course_enrollment']->termOffering?->curriculumEntry?->year_level
                    : null);

                return $level !== null && $level !== '' ? (string) $level : null;
            })
            ->filter();
        $distinctLevels = StudentYearLevelResolver::distinctLevels($rawLevels);
        $yearLevelLabel = match (true) {
            count($distinctLevels) === 1 => YearLevelStanding::label($distinctLevels[0]),
            count($distinctLevels) > 1 => $this->yearLevelResolver->forStudent($student, $rawLevels)['display_label'],
            default => $this->yearLevelResolver->forStudent($student)['year_label'],
        };

        $totalUnits = 0.0;
        $earnedUnits = 0.0;
        $rows = $termResults
            ->sortBy(fn (array $result): string => (string) ($result['course_specification']?->course?->code ?? ''))
            ->map(function (array $result) use (&$totalUnits, &$earnedUnits): array {
                $units = (float) ($result['units'] ?? 0);
                $totalUnits += $units;
                $code = (string) ($result['result'] ?? 'Pending');
                if (RegistrationAcademicEligibilityQuery::isPassingResult($code)) {
                    $earnedUnits += $units;
                }

                return [
                    'course_code' => (string) ($result['course_specification']?->course?->code ?? 'N/A'),
                    'course_title' => (string) ($result['course_specification']?->title ?? 'Untitled Subject'),
                    'units' => number_format($units, 2, '.', ''),
                    'grade' => is_numeric($code) ? number_format((float) $code, 2, '.', '') : $code,
                    'remarks' => self::remarksForResult($code),
                ];
            })
            ->values()
            ->all();

        $activeRestriction = $this->restrictions->activeFor($student)->first();
        $recordReleaseHolds = $this->holds->activeBlockingHolds($student, [Hold::BlockingRecordRelease], $enrollment, $term);
        $officialRestricted = $activeRestriction !== null || $recordReleaseHolds->isNotEmpty();
        $officialRestrictionReason = null;
        if ($activeRestriction !== null) {
            $officialRestrictionReason = 'Official grade certification is restricted by Accounting: '.$activeRestriction->reason;
        } elseif ($recordReleaseHolds->isNotEmpty()) {
            $hold = $recordReleaseHolds->first();
            $officialRestrictionReason = 'Official grade certification is blocked by an active record-release hold: '.($hold?->reason ?: 'Contact the Registrar or Accounting Office.');
        }

        return [
            'available' => $available,
            'has_open_inc' => $hasOpenInc,
            'unavailable_reason' => $available
                ? null
                : ($termResults->isEmpty()
                    ? 'No enrolled subjects are recorded for this term.'
                    : 'Certificate of Grades becomes available once all subject grades for this term are released.'),
            'official_restricted' => $officialRestricted,
            'official_restriction_reason' => $officialRestrictionReason,
            'term_label' => (string) ($term->label ?? 'Recorded Term'),
            'academic_year_label' => (string) ($term->academicYear?->label ?? 'Not recorded'),
            'year_level_label' => $yearLevelLabel,
            'section_label' => $enrollment?->studentSection?->reference ?? 'Not assigned',
            'total_units' => number_format($totalUnits, 2, '.', ''),
            'earned_units' => number_format($earnedUnits, 2, '.', ''),
            'term_gpa' => $average['value'],
            'term_gpa_state' => (string) $average['state'],
            'term_gpa_reason' => $average['reason'] ?? null,
            'rows' => $rows,
            'signatory' => $this->signatory->current(),
        ];
    }

    private static function remarksForResult(string $result): string
    {
        if (is_numeric($result)) {
            return (float) $result <= 4.00 ? 'Passed' : 'Failed';
        }

        return match (strtoupper(trim($result))) {
            'INC' => 'Incomplete (INC)',
            'DRP' => 'Dropped',
            'W' => 'Withdrawn',
            'TC', 'CREDIT' => 'Credited',
            default => 'Pending',
        };
    }
}
