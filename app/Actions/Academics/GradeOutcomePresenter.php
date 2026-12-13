<?php

namespace App\Actions\Academics;

use App\Models\CourseEnrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRosterRow;
use App\Models\PriorAcademicCredit;

/**
 * Canonical presenter for grade codes, course-enrollment statuses, and curriculum checklist outcomes.
 *
 * Centralizes passing/failing predicates, human-readable remarks, and UI badge mappings across
 * TOR, COG, Unofficial Student Record, Faculty Grade Roster, Student Academics, and Registrar views.
 */
final class GradeOutcomePresenter
{
    public const PassingGradeMax = 4.00;

    public static function isPassingResult(mixed $code): bool
    {
        if (! is_string($code) && ! is_numeric($code)) {
            return false;
        }

        $normalized = strtoupper(is_string($code) ? trim($code) : (string) $code);

        return in_array($normalized, ['TC', 'CREDIT'], true)
            || (is_numeric($normalized) && (float) $normalized <= self::PassingGradeMax);
    }

    public static function isPassingNumericResult(mixed $code): bool
    {
        if (! is_string($code) && ! is_numeric($code)) {
            return false;
        }

        $normalized = is_string($code) ? trim($code) : (string) $code;

        return is_numeric($normalized) && (float) $normalized <= self::PassingGradeMax;
    }

    public static function isFailingNumericResult(mixed $code): bool
    {
        if (! is_string($code) && ! is_numeric($code)) {
            return false;
        }

        $normalized = is_string($code) ? trim($code) : (string) $code;

        return is_numeric($normalized) && (float) $normalized > self::PassingGradeMax;
    }

    public static function isDroppedOrWithdrawnCode(?string $code): bool
    {
        return in_array(strtoupper(trim((string) $code)), ['DRP', 'W'], true);
    }

    public static function isNonNumericRegistrarOutcome(?string $code): bool
    {
        return in_array(strtoupper(trim((string) $code)), ['DRP', 'W', 'CREDIT', 'TC'], true);
    }

    public static function formatGrade(?string $result, string $fallback = 'Pending'): string
    {
        $trimmed = trim((string) $result);

        if ($trimmed === '') {
            return $fallback;
        }

        return is_numeric($trimmed) ? number_format((float) $trimmed, 2, '.', '') : $trimmed;
    }

    public static function cogRemarks(?string $result): string
    {
        $trimmed = trim((string) $result);

        if (is_numeric($trimmed)) {
            return (float) $trimmed <= self::PassingGradeMax ? 'Passed' : 'Failed';
        }

        return match (strtoupper($trimmed)) {
            'INC' => 'Incomplete (INC)',
            'DRP' => 'Dropped',
            'W' => 'Withdrawn',
            'TC', 'CREDIT' => 'Credited',
            default => 'Pending',
        };
    }

    public static function transcriptCourseEnrollmentRemarks(?string $status): string
    {
        return match ($status) {
            CourseEnrollment::StatusDropped => 'Dropped',
            CourseEnrollment::StatusWithdrawn => 'Withdrawn',
            default => 'Recorded',
        };
    }

    public static function courseEnrollmentStatusLabel(?string $status): string
    {
        return match ($status) {
            CourseEnrollment::StatusActive => 'Active',
            CourseEnrollment::StatusDropped => 'Dropped',
            CourseEnrollment::StatusWithdrawn => 'Withdrawn',
            null, '' => 'Recorded',
            default => str($status)->headline()->toString(),
        };
    }

    public static function displayGradeLabel(?string $code, ?string $category = null): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $normalized = strtoupper(trim($code));

        return match (true) {
            is_numeric($code) => $code,
            $normalized === 'INC' || $category === GradeRosterRow::CategoryIncomplete => 'Incomplete',
            $normalized === 'P' || $category === GradeRosterRow::CategoryPending => 'Pending Grade',
            in_array($normalized, ['DRP', 'W'], true) || $category === GradeRosterRow::CategoryWithdrawn => 'Withdrawn',
            $normalized === 'TC' || $category === GradeRosterRow::CategoryTransferCredit => 'Transfer Credit',
            default => $code,
        };
    }

    public static function badgeColor(?string $code, string $passingColor = 'success'): string
    {
        $normalized = strtoupper(trim((string) $code));

        if ($normalized === 'INC') {
            return 'warning';
        }

        if (in_array($normalized, ['5.00', 'DRP', 'W', 'FAILED'], true) || self::isFailingNumericResult($normalized)) {
            return 'danger';
        }

        return $passingColor;
    }

    public static function checklistStateFromResult(?string $latestResult): string
    {
        $normalized = strtoupper(trim((string) $latestResult));

        return match (true) {
            self::isFailingNumericResult($normalized) => 'failed',
            $normalized === 'INC' => 'incomplete',
            self::isDroppedOrWithdrawnCode($normalized) => 'dropped',
            default => 'not_taken',
        };
    }

    /** @return array{label: string, color: string, icon: string} */
    public static function checklistPresentation(string $checklistState): array
    {
        return match ($checklistState) {
            'passed' => [
                'label' => 'Passed',
                'color' => 'success',
                'icon' => 'heroicon-o-check-circle',
            ],
            'pre_tala' => [
                'label' => 'Pre-TALA',
                'color' => 'success',
                'icon' => 'heroicon-o-archive-box',
            ],
            'credited' => [
                'label' => 'Credited',
                'color' => 'warning',
                'icon' => 'heroicon-o-document-check',
            ],
            'in_progress' => [
                'label' => 'In progress',
                'color' => 'info',
                'icon' => 'heroicon-o-clock',
            ],
            'failed' => [
                'label' => 'Failed',
                'color' => 'danger',
                'icon' => 'heroicon-o-x-circle',
            ],
            'incomplete' => [
                'label' => 'INC',
                'color' => 'warning',
                'icon' => 'heroicon-o-exclamation-circle',
            ],
            'dropped' => [
                'label' => 'Dropped',
                'color' => 'warning',
                'icon' => 'heroicon-o-exclamation-circle',
            ],
            'locked' => [
                'label' => 'Locked',
                'color' => 'gray',
                'icon' => 'heroicon-o-lock-closed',
            ],
            default => [
                'label' => 'Not taken',
                'color' => 'gray',
                'icon' => 'heroicon-o-minus-circle',
            ],
        };
    }

    public static function gradeOutcomeEventLabel(?string $eventType): ?string
    {
        if ($eventType === null || $eventType === '' || $eventType === GradeOutcomeEvent::TypeInitialRelease) {
            return null;
        }

        return match ($eventType) {
            GradeOutcomeEvent::TypePostedCorrection => 'Corrected result',
            GradeOutcomeEvent::TypeIncResolution => 'INC completed',
            default => str($eventType)->replace('_', ' ')->headline()->toString(),
        };
    }

    /** @return array<string, string> */
    public static function priorCreditStatusOptions(): array
    {
        return [
            PriorAcademicCredit::ResultPassed => 'Passed',
            PriorAcademicCredit::ResultCredited => 'Credited',
            PriorAcademicCredit::ResultFailed => 'Failed',
            PriorAcademicCredit::ResultInc => 'Incomplete (INC)',
            PriorAcademicCredit::ResultDropped => 'Dropped (DRP)',
        ];
    }
}
