<?php

namespace Tests\Feature\Academics;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Enrollment\RegistrationSelectionBasisResolver;
use App\Models\AcademicDecision;
use App\Models\CourseEnrollment;
use App\Models\CourseRequirement;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\GradeRosterRow;
use App\Models\Program;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\BuildsIrregularStudents;
use Tests\TestCase;

class IrregularStudentReasonsTest extends TestCase
{
    use BuildsIrregularStudents;
    use DatabaseTransactions;

    private User $registrar;

    private User $faculty;

    private CurriculumVersion $curriculum;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleFaculty] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->registrar = $this->staff(User::StaffRoleRegistrar);
        $this->faculty = $this->staff(User::StaffRoleFaculty);
        $this->curriculum = CurriculumVersion::factory()->create(['program_id' => Program::factory()->create()->id]);
    }

    public function test_failed_subject_names_the_subject_and_locks_its_dependent(): void
    {
        $student = $this->student();
        $term = $this->term(now()->subMonths(6), now()->subMonths(2));
        $dataStructures = $this->entry('IT-101A', 'Data Structures');
        $advanced = $this->entry('IT-101B', 'Advanced Data Structures');
        CourseRequirement::factory()->create([
            'course_specification_id' => $advanced->course_specification_id,
            'related_course_id' => $dataStructures->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'g1',
            'state' => CourseRequirement::StateActive,
        ]);
        $this->attempt($student, $term, $dataStructures, '5.00', GradeRosterRow::CategoryFailed);

        $reasons = app(IrregularStudentReasons::class)->forStudent($student);

        $this->assertTrue($reasons['is_irregular']);
        $this->assertSame('Irregular – Failed subject', $reasons['status_label']);
        $this->assertSame(IrregularStudentReasons::ReasonFailed, $reasons['primary']['code']);
        $this->assertStringContainsString('IT-101A – Data Structures (Grade: 5.00)', $reasons['primary']['details']);
        $this->assertSame(['IT-101A'], $reasons['primary']['subjects']);
        $prerequisite = collect($reasons['reasons'])->firstWhere('code', IrregularStudentReasons::ReasonPrerequisite);
        $this->assertSame(['IT-101A → cannot take IT-101B'], $prerequisite['subjects']);
    }

    public function test_open_inc_shows_the_compliance_deadline_wording(): void
    {
        $student = $this->student();
        $term = $this->term(now()->subMonths(6), now()->subMonths(2));
        $this->attempt($student, $term, $this->entry('GE-105', 'Ethics'), 'INC', GradeRosterRow::CategoryIncomplete);

        $reasons = app(IrregularStudentReasons::class)->forStudent($student);

        $this->assertTrue($reasons['is_irregular']);
        $this->assertSame(IrregularStudentReasons::ReasonIncomplete, $reasons['primary']['code']);
        $this->assertStringContainsString('GE-105 – Ethics', $reasons['primary']['details']);
    }

    public function test_keep_regular_decision_hides_the_irregular_label(): void
    {
        $student = $this->student();
        $term = $this->term(now()->subMonths(6), now()->subMonths(2));
        $this->attempt($student, $term, $this->entry('IT-201', 'Networks'), '5.00', GradeRosterRow::CategoryFailed);
        AcademicDecision::query()->create([
            'student_profile_id' => $student->id,
            'effect' => AcademicDecision::EffectAllowed,
            'reason' => 'Grade appeal pending for IT-201.',
            'effective_from' => today()->toDateString(),
            'state' => AcademicDecision::StateActive,
            'recorded_by' => $this->registrar->id,
            'recorded_at' => now(),
        ]);

        $reasons = app(IrregularStudentReasons::class)->forStudent($student);

        $this->assertFalse($reasons['is_irregular']);
        $this->assertTrue($reasons['kept_regular']);
        $this->assertSame('Regular', $reasons['status_label']);
        $this->assertSame([], $reasons['reasons']);
    }

    public function test_returnee_after_a_skipped_semester_is_routed_to_individually_advised(): void
    {
        $student = $this->student();
        $first = $this->term(now()->subMonths(14), now()->subMonths(10), Term::TypeFirstSemester, Term::StateClosed);
        $this->term(now()->subMonths(9), now()->subMonths(5), Term::TypeSecondSemester, Term::StateClosed);
        $this->attempt($student, $first, $this->entry('IT-100', 'Intro'), '2.00', GradeRosterRow::CategoryPassing);

        $reasons = app(IrregularStudentReasons::class)->forStudent($student);

        $this->assertTrue($reasons['is_irregular']);
        $this->assertSame(IrregularStudentReasons::ReasonReturnee, $reasons['primary']['code']);
        $this->assertStringContainsString('Not enrolled:', $reasons['primary']['details']);
        $this->assertSame(Enrollment::SelectionIndividuallyAdvised, app(RegistrationSelectionBasisResolver::class)->forContinuingStudent($student));
    }

    public function test_continuous_passing_student_stays_regular_and_standard(): void
    {
        $student = $this->student();
        $term = $this->term(now()->subMonths(5), now()->subMonths(1), Term::TypeFirstSemester, Term::StateClosed);
        $this->attempt($student, $term, $this->entry('IT-100', 'Intro'), '1.75', GradeRosterRow::CategoryPassing);

        $reasons = app(IrregularStudentReasons::class)->forStudent($student);

        $this->assertFalse($reasons['is_irregular']);
        $this->assertSame('Regular', $reasons['status_label']);
        $this->assertSame(Enrollment::SelectionStandardCurriculum, app(RegistrationSelectionBasisResolver::class)->forContinuingStudent($student));
    }

    public function test_unrecorded_grade_is_not_flagged_irregular_while_grade_entry_window_is_still_open(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 16:00:00', 'Asia/Manila'));

        $student = $this->student();
        $term = $this->term(
            CarbonImmutable::parse('2026-08-01', 'Asia/Manila'),
            CarbonImmutable::parse('2026-12-18', 'Asia/Manila'),
            Term::TypeFirstSemester,
            Term::StateActive,
        );
        $entry = $this->entry('BMX-2101', 'Managerial Accounting');
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => $entry->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id]);
        $enrollment = Enrollment::factory()->create([
            'credential_user_id' => $student->user_id,
            'student_profile_id' => $student->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now()->subMonths(3),
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => 3.00,
            'added_at' => now()->subMonths(3),
        ]);

        $package = TermCalendarPackage::factory()->create([
            'term_id' => $term->id,
            'version' => 1,
            'state' => TermCalendarPackage::StateActive,
            'authority_reference' => 'CAL-QA6-OPEN',
            'recorded_by' => $this->registrar->id,
            'activated_at' => now()->subDays(10),
        ]);
        TermCalendarWindow::query()->create([
            'term_calendar_package_id' => $package->id,
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => '2026-12-10',
            'closes_on' => '2026-12-19',
            'cutoff_at' => '18:00:00',
        ]);

        $duringWindow = app(IrregularStudentReasons::class)->forStudent($student, $term);
        $this->assertFalse($duringWindow['is_irregular']);
        $this->assertSame('Regular', $duringWindow['status_label']);

        $this->travelTo(CarbonImmutable::parse('2026-12-19 18:05:00', 'Asia/Manila'));
        $afterWindow = app(IrregularStudentReasons::class)->forStudent($student, $term);
        $this->assertTrue($afterWindow['is_irregular']);
        $this->assertSame(IrregularStudentReasons::ReasonPendingResult, $afterWindow['primary']['code']);
    }
}
