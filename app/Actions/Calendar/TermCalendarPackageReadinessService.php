<?php

namespace App\Actions\Calendar;

use App\Models\AcademicYear;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Support\DisplayDate;

final class TermCalendarPackageReadinessService
{
    /**
     * @return array{ready: bool, blockers: list<array{code: string, source: string, owner: string, reason: string, next_action: string, recovery: string}>}
     */
    public function for(TermCalendarPackage $package): array
    {
        $package->loadMissing(['term.academicYear', 'windows', 'teachingGridRows', 'datedExceptions']);
        $blockers = [];

        $administrativeStartsOn = DisplayDate::parseDate($package->administrative_starts_on);
        $administrativeEndsOn = DisplayDate::parseDate($package->administrative_ends_on);
        $classesStartOn = DisplayDate::parseDate($package->classes_start_on);
        $classesEndOn = DisplayDate::parseDate($package->classes_end_on);

        if ($administrativeStartsOn === null
            || $administrativeEndsOn === null
            || $classesStartOn === null
            || $classesEndOn === null
            || $administrativeEndsOn->lt($administrativeStartsOn)
            || $classesEndOn->lt($classesStartOn)
            || $classesStartOn->lt($administrativeStartsOn)
            || $classesEndOn->gt($administrativeEndsOn)) {
            $blockers[] = $this->blocker('calendar_bounds_invalid', 'Term calendar', 'Registrar', 'Term dates and class dates overlap or fall out of order.', 'Adjust the term start/end and class dates so classes stay within the term.', 'Save the corrected dates on the draft calendar before activating.');
        }

        $academicYear = $package->term?->academicYear;
        $ayStartsOn = ($academicYear instanceof AcademicYear) ? DisplayDate::parseDate($academicYear->starts_on) : null;
        $ayEndsOn = ($academicYear instanceof AcademicYear) ? DisplayDate::parseDate($academicYear->ends_on) : null;
        $termStartsOn = DisplayDate::parseDate($package->term?->starts_on);
        $termEndsOn = DisplayDate::parseDate($package->term?->ends_on);

        // Academic-year containment applies only when the Term itself sits inside its academic year;
        // a Term outside its year is a Term-level correction surfaced by the Term forms, not here.
        if ($ayStartsOn === null || $ayEndsOn === null || $termStartsOn === null || $termEndsOn === null
            || $termStartsOn->lt($ayStartsOn) || $termEndsOn->gt($ayEndsOn)) {
            $ayStartsOn = null;
            $ayEndsOn = null;
        }

        $windowsByType = [];
        foreach ($package->windows as $window) {
            $opensOn = DisplayDate::parseDate($window->opens_on);
            $closesOn = DisplayDate::parseDate($window->closes_on);

            if (! array_key_exists($window->window_type, TermCalendarWindow::typeOptions())
                || $opensOn === null
                || $closesOn === null
                || $closesOn->lt($opensOn)
                || ($window->cutoff_at !== null && ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', (string) $window->cutoff_at))) {
                $blockers[] = $this->blocker('operational_window_invalid', 'Key dates', 'Registrar', 'A key date period has an unsupported type, invalid date range, or invalid cutoff time.', 'Fix the start date, end date, or cutoff time so it fits this term.', 'Update the draft calendar until every key date period is valid.');
                break;
            }

            if ($ayStartsOn !== null && $ayEndsOn !== null && ($opensOn->lt($ayStartsOn) || $closesOn->gt($ayEndsOn))) {
                $blockers[] = $this->blocker('operational_window_out_of_ay_bounds', 'Key dates', 'Registrar', 'A key date period falls outside the parent academic year dates.', 'Adjust the period dates so they stay within '.$academicYear->displayLabel().'.', 'Update the draft calendar key dates to stay within the academic year.');
                break;
            }

            if ($administrativeStartsOn !== null && $administrativeEndsOn !== null) {
                $outsideTerm = match ($window->window_type) {
                    TermCalendarWindow::TypeEnrollment, TermCalendarWindow::TypeLateEnrollment => $closesOn->gt($administrativeEndsOn),
                    TermCalendarWindow::TypeGradeEntry => $opensOn->lt($administrativeStartsOn->min($classesStartOn ?? $administrativeStartsOn)),
                    default => $opensOn->lt($administrativeStartsOn) || $closesOn->gt($administrativeEndsOn),
                };

                if ($outsideTerm) {
                    $blockers[] = $this->blocker('operational_window_out_of_term_bounds', 'Key dates', 'Registrar', 'A key date period falls outside the allowed term calendar bounds.', 'Keep term-phase periods within the term dates (pre-term enrollment and post-term grade entry must remain within the academic year).', 'Update the draft calendar key dates before activating.');
                    break;
                }
            }

            if ($window->window_type === TermCalendarWindow::TypeGradeEntry && $classesStartOn !== null && $closesOn->lt($classesStartOn)) {
                $blockers[] = $this->blocker('grade_entry_before_classes_start', 'Key dates', 'Registrar', 'Grade entry closes before classes start.', 'Set the grade entry closing date on or after classes start.', 'Update the grade entry dates on the draft calendar.');
                break;
            }

            $windowsByType[$window->window_type] = ['opens_on' => $opensOn, 'closes_on' => $closesOn];
        }

        if (isset($windowsByType[TermCalendarWindow::TypeEnrollment], $windowsByType[TermCalendarWindow::TypeLateEnrollment])) {
            $enrollment = $windowsByType[TermCalendarWindow::TypeEnrollment];
            $lateEnrollment = $windowsByType[TermCalendarWindow::TypeLateEnrollment];

            if ($lateEnrollment['opens_on']->lt($enrollment['opens_on']) || $lateEnrollment['closes_on']->lt($enrollment['closes_on'])) {
                $blockers[] = $this->blocker('enrollment_window_order_invalid', 'Key dates', 'Registrar', 'Late enrollment dates cannot precede the regular enrollment window.', 'Ensure late enrollment opens and closes on or after regular enrollment.', 'Update the enrollment and late enrollment dates.');
            }
        }

        if ($package->teachingGridRows->isEmpty()) {
            $blockers[] = $this->blocker('teaching_grid_empty', 'Weekly teaching hours', 'Registrar', 'No school teaching days are set.', 'Add at least one teaching day with start and end hours.', 'Update the draft calendar and try activating again.');
        }

        foreach ($package->teachingGridRows as $row) {
            $starts = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at);
            $ends = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at);

            if ($row->day_of_week < 1 || $row->day_of_week > 7 || $starts === null || $ends === null || $ends <= $starts || ($starts % 30) !== 0 || ($ends % 30) !== 0) {
                $blockers[] = $this->blocker('teaching_grid_invalid', 'Weekly teaching hours', 'Registrar', 'A teaching day has invalid hours or times that are not on 30-minute intervals.', 'Fix the start and end times for the affected day.', 'Update the draft calendar until weekly teaching hours are valid.');
                break;
            }

            $breaks = is_array($row->breaks) ? $row->breaks : [];
            $breakIntervals = [];

            foreach ($breaks as $break) {
                if (! is_array($break) || blank($break['starts_at'] ?? null) || blank($break['ends_at'] ?? null)) {
                    $blockers[] = $this->blocker('teaching_grid_break_invalid', 'Scheduled breaks', 'Registrar', 'A scheduled break is incomplete, out of order, or not on 30-minute intervals.', 'Fix or remove the invalid break.', 'Update the draft calendar until all breaks are valid.');
                    break 2;
                }

                $bStarts = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['starts_at'] ?? ''));
                $bEnds = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['ends_at'] ?? ''));

                if ($bStarts === null || $bEnds === null || $bEnds <= $bStarts || ($bStarts % 30) !== 0 || ($bEnds % 30) !== 0) {
                    $blockers[] = $this->blocker('teaching_grid_break_invalid', 'Scheduled breaks', 'Registrar', 'A scheduled break is incomplete, out of order, or not on 30-minute intervals.', 'Fix the affected break times.', 'Update the draft calendar until all breaks are valid.');
                    break 2;
                }

                if ($bStarts < $starts || $bEnds > $ends) {
                    $blockers[] = $this->blocker('teaching_grid_break_out_of_bounds', 'Scheduled breaks', 'Registrar', 'A scheduled break falls outside the daily teaching hours.', 'Keep breaks within the daily start and end times.', 'Update the draft calendar until all breaks fall within teaching hours.');
                    break 2;
                }

                foreach ($breakIntervals as $existing) {
                    if ($bStarts < $existing['ends'] && $bEnds > $existing['starts']) {
                        $blockers[] = $this->blocker('teaching_grid_break_overlap', 'Scheduled breaks', 'Registrar', 'Scheduled breaks on the same day overlap each other.', 'Adjust the overlapping breaks on the affected day.', 'Update the draft calendar until breaks do not overlap.');
                        break 3;
                    }
                }

                $breakIntervals[] = ['starts' => $bStarts, 'ends' => $bEnds];
            }
        }

        $exceptionsList = [];
        foreach ($package->datedExceptions as $exception) {
            $exStarts = DisplayDate::parseDate($exception->starts_on);
            $exEnds = DisplayDate::parseDate($exception->ends_on);

            if ($exStarts === null
                || $exEnds === null
                || $exEnds->lt($exStarts)
                || ($administrativeStartsOn !== null && $exStarts->lt($administrativeStartsOn))
                || ($administrativeEndsOn !== null && $exEnds->gt($administrativeEndsOn))) {
                $blockers[] = $this->blocker('dated_exception_invalid', 'Holidays & special dates', 'Registrar', 'A holiday or special date has an invalid date range or falls outside the term dates.', 'Fix the start and end dates for the affected entry.', 'Update the draft calendar until all holidays and special dates are valid.');
                break;
            }

            $blocksTeaching = (bool) $exception->blocks_teaching;
            $normalizedType = strtolower(str_replace([' ', '_', '-'], '', (string) $exception->exception_type));

            if (($normalizedType === 'informationonly' && $blocksTeaching)
                || ($normalizedType === 'noclasses' && ! $blocksTeaching)
                || ($normalizedType === 'makeupallowed' && $blocksTeaching)) {
                $blockers[] = $this->blocker('dated_exception_effect_invalid', 'Holidays & special dates', 'Registrar', 'A holiday or special date has a mismatched class-suspension setting.', 'Set no-class days to suspend classes, and keep make-up days or notices open for classes.', 'Update the draft calendar until each entry is consistent.');
                break;
            }

            foreach ($exceptionsList as $existingEx) {
                if ($normalizedType === 'informationonly' || $existingEx['type'] === 'informationonly') {
                    continue;
                }
                if ($exStarts->lte($existingEx['ends']) && $exEnds->gte($existingEx['starts'])) {
                    $isConflict = false;

                    // 1. Contradictory teaching block effect
                    if ($blocksTeaching !== $existingEx['blocks_teaching']) {
                        $isConflict = true;
                    }

                    // 2. Contradictory exception types (e.g. no-class / holiday / suspension vs make-up / class-day)
                    $isNoClassA = in_array($normalizedType, ['holiday', 'noclass', 'noclasses', 'suspension', 'closure', 'break'], true);
                    $isNoClassB = in_array($existingEx['type'], ['holiday', 'noclass', 'noclasses', 'suspension', 'closure', 'break'], true);

                    $isTeachingA = in_array($normalizedType, ['makeup', 'makeupallowed', 'makeupday', 'classday', 'teachingday'], true);
                    $isTeachingB = in_array($existingEx['type'], ['makeup', 'makeupallowed', 'makeupday', 'classday', 'teachingday'], true);

                    if (($isNoClassA && $isTeachingB) || ($isTeachingA && $isNoClassB)) {
                        $isConflict = true;
                    }

                    if ($isConflict) {
                        $blockers[] = $this->blocker('dated_exception_conflict', 'Holidays & special dates', 'Registrar', 'Two holidays or special dates overlap with conflicting class-day rules.', 'Adjust the overlapping dates so they do not conflict.', 'Update the draft calendar until holidays and special dates do not conflict.');
                        break 2;
                    }
                }
            }

            $exceptionsList[] = [
                'starts' => $exStarts,
                'ends' => $exEnds,
                'blocks_teaching' => $blocksTeaching,
                'type' => $normalizedType,
            ];
        }

        if ($package->term->type === Term::TypeSpecialTerm && blank($package->special_term_schedule_basis)) {
            $blockers[] = $this->blocker('special_term_basis_missing', 'Special term schedule', 'Registrar', 'The approved schedule basis for this special term is missing.', 'Enter the approved class-hour and class-day basis for this special term.', 'Add the special term schedule basis on the draft calendar before activating.');
        }

        return ['ready' => $blockers === [], 'blockers' => $blockers];
    }

    /** @return array{code: string, source: string, owner: string, reason: string, next_action: string, recovery: string} */
    private function blocker(string $code, string $source, string $owner, string $reason, string $nextAction, string $recovery): array
    {
        return compact('code', 'source', 'owner', 'reason') + ['next_action' => $nextAction, 'recovery' => $recovery];
    }
}
