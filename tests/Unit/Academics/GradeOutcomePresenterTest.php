<?php

namespace Tests\Unit\Academics;

use App\Actions\Academics\GradeOutcomePresenter;
use App\Models\CourseEnrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRosterRow;
use App\Models\PriorAcademicCredit;
use PHPUnit\Framework\TestCase;

final class GradeOutcomePresenterTest extends TestCase
{
    public function test_passing_and_failing_predicates_respect_servitech_4_00_boundary(): void
    {
        $this->assertTrue(GradeOutcomePresenter::isPassingResult('1.00'));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult('3.00'));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult('4.00'));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult(4.0));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult('CREDIT'));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult('TC'));
        $this->assertTrue(GradeOutcomePresenter::isPassingResult(' tc '));

        $this->assertFalse(GradeOutcomePresenter::isPassingResult('4.25'));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult('5.00'));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult('INC'));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult('DRP'));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult('W'));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult(null));
        $this->assertFalse(GradeOutcomePresenter::isPassingResult(''));

        $this->assertTrue(GradeOutcomePresenter::isPassingNumericResult('1.75'));
        $this->assertTrue(GradeOutcomePresenter::isPassingNumericResult('4.00'));
        $this->assertFalse(GradeOutcomePresenter::isPassingNumericResult('CREDIT'));
        $this->assertFalse(GradeOutcomePresenter::isPassingNumericResult('5.00'));

        $this->assertTrue(GradeOutcomePresenter::isFailingNumericResult('5.00'));
        $this->assertTrue(GradeOutcomePresenter::isFailingNumericResult('4.01'));
        $this->assertFalse(GradeOutcomePresenter::isFailingNumericResult('4.00'));
        $this->assertFalse(GradeOutcomePresenter::isFailingNumericResult('INC'));
    }

    public function test_cog_remarks_preserve_exact_official_wording_for_all_grade_outcomes(): void
    {
        $this->assertSame('Passed', GradeOutcomePresenter::cogRemarks('1.00'));
        $this->assertSame('Passed', GradeOutcomePresenter::cogRemarks('4.00'));
        $this->assertSame('Failed', GradeOutcomePresenter::cogRemarks('5.00'));
        $this->assertSame('Incomplete (INC)', GradeOutcomePresenter::cogRemarks('INC'));
        $this->assertSame('Incomplete (INC)', GradeOutcomePresenter::cogRemarks(' inc '));
        $this->assertSame('Dropped', GradeOutcomePresenter::cogRemarks('DRP'));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::cogRemarks('W'));
        $this->assertSame('Credited', GradeOutcomePresenter::cogRemarks('TC'));
        $this->assertSame('Credited', GradeOutcomePresenter::cogRemarks('CREDIT'));
        $this->assertSame('Pending', GradeOutcomePresenter::cogRemarks('Pending'));
        $this->assertSame('Pending', GradeOutcomePresenter::cogRemarks(null));
        $this->assertSame('Pending', GradeOutcomePresenter::cogRemarks(''));
    }

    public function test_course_enrollment_remarks_and_labels_cover_all_statuses(): void
    {
        $this->assertSame('Dropped', GradeOutcomePresenter::transcriptCourseEnrollmentRemarks(CourseEnrollment::StatusDropped));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::transcriptCourseEnrollmentRemarks(CourseEnrollment::StatusWithdrawn));
        $this->assertSame('Recorded', GradeOutcomePresenter::transcriptCourseEnrollmentRemarks(CourseEnrollment::StatusActive));
        $this->assertSame('Recorded', GradeOutcomePresenter::transcriptCourseEnrollmentRemarks(null));

        $this->assertSame('Active', GradeOutcomePresenter::courseEnrollmentStatusLabel(CourseEnrollment::StatusActive));
        $this->assertSame('Dropped', GradeOutcomePresenter::courseEnrollmentStatusLabel(CourseEnrollment::StatusDropped));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::courseEnrollmentStatusLabel(CourseEnrollment::StatusWithdrawn));
        $this->assertSame('Recorded', GradeOutcomePresenter::courseEnrollmentStatusLabel(null));
        $this->assertSame('Recorded', GradeOutcomePresenter::courseEnrollmentStatusLabel(''));
    }

    public function test_display_grade_label_matches_student_grade_formatter_contract(): void
    {
        $this->assertNull(GradeOutcomePresenter::displayGradeLabel(null));
        $this->assertNull(GradeOutcomePresenter::displayGradeLabel(''));
        $this->assertSame('1.75', GradeOutcomePresenter::displayGradeLabel('1.75', GradeRosterRow::CategoryPassing));
        $this->assertSame('Incomplete', GradeOutcomePresenter::displayGradeLabel('INC'));
        $this->assertSame('Incomplete', GradeOutcomePresenter::displayGradeLabel('X', GradeRosterRow::CategoryIncomplete));
        $this->assertSame('Pending Grade', GradeOutcomePresenter::displayGradeLabel('P'));
        $this->assertSame('Pending Grade', GradeOutcomePresenter::displayGradeLabel('X', GradeRosterRow::CategoryPending));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::displayGradeLabel('DRP'));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::displayGradeLabel('W'));
        $this->assertSame('Withdrawn', GradeOutcomePresenter::displayGradeLabel('X', GradeRosterRow::CategoryWithdrawn));
        $this->assertSame('Transfer Credit', GradeOutcomePresenter::displayGradeLabel('TC'));
        $this->assertSame('Transfer Credit', GradeOutcomePresenter::displayGradeLabel('X', GradeRosterRow::CategoryTransferCredit));
        $this->assertSame('CREDIT', GradeOutcomePresenter::displayGradeLabel('CREDIT'));
    }

    public function test_badge_colors_format_grade_and_checklist_states_are_consistent(): void
    {
        $this->assertSame('warning', GradeOutcomePresenter::badgeColor('INC'));
        $this->assertSame('danger', GradeOutcomePresenter::badgeColor('5.00'));
        $this->assertSame('danger', GradeOutcomePresenter::badgeColor('DRP'));
        $this->assertSame('danger', GradeOutcomePresenter::badgeColor('W'));
        $this->assertSame('danger', GradeOutcomePresenter::badgeColor('FAILED'));
        $this->assertSame('success', GradeOutcomePresenter::badgeColor('1.50'));
        $this->assertSame('gray', GradeOutcomePresenter::badgeColor('1.50', 'gray'));

        $this->assertSame('1.50', GradeOutcomePresenter::formatGrade('1.5'));
        $this->assertSame('INC', GradeOutcomePresenter::formatGrade('INC'));
        $this->assertSame('Pending', GradeOutcomePresenter::formatGrade(null));
        $this->assertSame('Not released', GradeOutcomePresenter::formatGrade('', 'Not released'));

        $this->assertSame('failed', GradeOutcomePresenter::checklistStateFromResult('5.00'));
        $this->assertSame('incomplete', GradeOutcomePresenter::checklistStateFromResult('INC'));
        $this->assertSame('dropped', GradeOutcomePresenter::checklistStateFromResult('DRP'));
        $this->assertSame('dropped', GradeOutcomePresenter::checklistStateFromResult('W'));
        $this->assertSame('not_taken', GradeOutcomePresenter::checklistStateFromResult(null));

        $this->assertSame(
            ['label' => 'Passed', 'color' => 'success', 'icon' => 'heroicon-o-check-circle'],
            GradeOutcomePresenter::checklistPresentation('passed'),
        );
        $this->assertSame(
            ['label' => 'Pre-TALA', 'color' => 'success', 'icon' => 'heroicon-o-archive-box'],
            GradeOutcomePresenter::checklistPresentation('pre_tala'),
        );
        $this->assertSame(
            ['label' => 'Credited', 'color' => 'warning', 'icon' => 'heroicon-o-document-check'],
            GradeOutcomePresenter::checklistPresentation('credited'),
        );
        $this->assertSame(
            ['label' => 'In progress', 'color' => 'info', 'icon' => 'heroicon-o-clock'],
            GradeOutcomePresenter::checklistPresentation('in_progress'),
        );
        $this->assertSame(
            ['label' => 'Failed', 'color' => 'danger', 'icon' => 'heroicon-o-x-circle'],
            GradeOutcomePresenter::checklistPresentation('failed'),
        );
        $this->assertSame(
            ['label' => 'INC', 'color' => 'warning', 'icon' => 'heroicon-o-exclamation-circle'],
            GradeOutcomePresenter::checklistPresentation('incomplete'),
        );
        $this->assertSame(
            ['label' => 'Dropped', 'color' => 'warning', 'icon' => 'heroicon-o-exclamation-circle'],
            GradeOutcomePresenter::checklistPresentation('dropped'),
        );
        $this->assertSame(
            ['label' => 'Locked', 'color' => 'gray', 'icon' => 'heroicon-o-lock-closed'],
            GradeOutcomePresenter::checklistPresentation('locked'),
        );
        $this->assertSame(
            ['label' => 'Not taken', 'color' => 'gray', 'icon' => 'heroicon-o-minus-circle'],
            GradeOutcomePresenter::checklistPresentation('not_taken'),
        );
    }

    public function test_outcome_event_labels_and_prior_credit_status_options_preserve_exact_copy(): void
    {
        $this->assertNull(GradeOutcomePresenter::gradeOutcomeEventLabel(null));
        $this->assertNull(GradeOutcomePresenter::gradeOutcomeEventLabel(''));
        $this->assertNull(GradeOutcomePresenter::gradeOutcomeEventLabel(GradeOutcomeEvent::TypeInitialRelease));
        $this->assertSame('Corrected result', GradeOutcomePresenter::gradeOutcomeEventLabel(GradeOutcomeEvent::TypePostedCorrection));
        $this->assertSame('INC completed', GradeOutcomePresenter::gradeOutcomeEventLabel(GradeOutcomeEvent::TypeIncResolution));

        $this->assertSame([
            PriorAcademicCredit::ResultPassed => 'Passed',
            PriorAcademicCredit::ResultCredited => 'Credited',
            PriorAcademicCredit::ResultFailed => 'Failed',
            PriorAcademicCredit::ResultInc => 'Incomplete (INC)',
            PriorAcademicCredit::ResultDropped => 'Dropped (DRP)',
        ], GradeOutcomePresenter::priorCreditStatusOptions());
    }
}
