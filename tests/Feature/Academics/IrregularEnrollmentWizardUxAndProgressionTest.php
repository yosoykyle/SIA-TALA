<?php

namespace Tests\Feature\Academics;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\RecordAcademicDecision;
use App\Actions\Enrollment\SubmitIrregularEnrollmentRequest;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PublishFeePlan;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Student\Pages\Dashboard as StudentDashboard;
use App\Filament\Student\Pages\Enrollment as StudentEnrollmentPage;
use App\Filament\Student\Pages\Profile as StudentProfilePage;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseRequirement;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\GradeRosterRow;
use App\Models\IrregularEnrollmentRequest;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\BuildsIrregularStudents;
use Tests\TestCase;

final class IrregularEnrollmentWizardUxAndProgressionTest extends TestCase
{
    use BuildsIrregularStudents;
    use DatabaseTransactions;

    private User $registrar;

    private User $accounting;

    private User $faculty;

    private Program $program;

    private CurriculumVersion $curriculum;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleFaculty] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->registrar = $this->staff(User::StaffRoleRegistrar);
        $this->accounting = $this->staff(User::StaffRoleAccounting);
        $this->faculty = $this->staff(User::StaffRoleFaculty);
        $this->program = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);
        $this->curriculum = CurriculumVersion::factory()->create([
            'program_id' => $this->program->id,
            'state' => CurriculumVersion::StateActive,
        ]);
    }

    public function test_student_picker_hides_already_passed_into_disclosure_groups_with_failure_origin_and_filters_by_year(): void
    {
        $student = $this->student();
        $pastAy = AcademicYear::factory()->create([
            'label' => '2025-2026',
            'starts_on' => now()->subYear()->toDateString(),
            'ends_on' => now()->subMonths(2)->toDateString(),
        ]);
        $pastTerm = Term::factory()->for($pastAy)->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateClosed,
            'starts_on' => now()->subMonths(8)->toDateString(),
            'ends_on' => now()->subMonths(4)->toDateString(),
        ]);
        $pastTerm2 = Term::factory()->for($pastAy)->create([
            'label' => 'First Semester (Retake)',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateClosed,
            'starts_on' => now()->subMonths(12)->toDateString(),
            'ends_on' => now()->subMonths(9)->toDateString(),
        ]);
        $currentTerm = $this->openTermWithTimetableAndFeePlan();
        $timetable = PublishedTimetableVersion::query()->where('term_id', $currentTerm->id)->firstOrFail();

        $passedEntry = $this->recurringEntry('GE-101', 'Understanding the Self', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $failedEntry = $this->recurringEntry('IT-101', 'Programming Fundamentals', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $eligibleY1Entry = $this->recurringEntry('GE-102', 'Purposive Communication', 3.0, 1, 'Second Semester', Term::TypeSecondSemester);
        $eligibleY2Entry = $this->recurringEntry('IT-202', 'Database Systems', 3.0, 2, 'Second Semester', Term::TypeSecondSemester);
        $lockedEntry = $this->recurringEntry('IT-201', 'Data Structures', 3.0, 2, 'Second Semester', Term::TypeSecondSemester);
        $fullEntry = $this->recurringEntry('CS-101', 'Discrete Logic', 3.0, 1, 'Second Semester', Term::TypeSecondSemester);

        CourseRequirement::factory()->create([
            'course_specification_id' => $lockedEntry->course_specification_id,
            'related_course_id' => $failedEntry->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'prereq-it101',
            'state' => CourseRequirement::StateActive,
        ]);

        $this->attempt($student, $pastTerm2, $passedEntry, '1.75', GradeRosterRow::CategoryPassing);
        $this->attempt($student, $pastTerm, $failedEntry, '5.00', GradeRosterRow::CategoryFailed);

        $passedSec = $this->publishedSection($currentTerm, $timetable, $passedEntry, 'GE-101-A', 1, '08:00:00', '09:30:00');
        $failedSec = $this->publishedSection($currentTerm, $timetable, $failedEntry, 'IT-101-A', 2, '08:00:00', '09:30:00');
        $eligibleY1Sec = $this->publishedSection($currentTerm, $timetable, $eligibleY1Entry, 'GE-102-A', 3, '08:00:00', '09:30:00');
        $eligibleY2Sec = $this->publishedSection($currentTerm, $timetable, $eligibleY2Entry, 'IT-202-A', 4, '08:00:00', '09:30:00');
        $lockedSec = $this->publishedSection($currentTerm, $timetable, $lockedEntry, 'IT-201-A', 5, '08:00:00', '09:30:00');
        $fullSec = $this->publishedSection($currentTerm, $timetable, $fullEntry, 'CS-101-A', 6, '08:00:00', '09:30:00', capacity: 1);

        // Fill CS-101-A completely so it is Locked (Full)
        $otherStudent = $this->student();
        $otherEnrollment = Enrollment::factory()->for($currentTerm)->for($otherStudent)->create([
            'credential_user_id' => $otherStudent->user_id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $otherEnrollment->id,
            'term_offering_id' => $fullSec->term_offering_id,
            'section_id' => $fullSec->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => 3.00,
        ]);

        $case = Enrollment::factory()->create([
            'credential_user_id' => $student->user_id,
            'student_profile_id' => $student->id,
            'term_id' => $currentTerm->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'current_proposal_version_id' => null,
        ]);

        // Registrar still sees "Already passed" on ViewEnrollment
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrarPage = Livewire::actingAs($this->registrar)->test(ViewEnrollment::class, ['record' => $case->id])->instance();
        $registrarOptions = (fn (): array => $this->sectionOptions())->call($registrarPage);
        $this->assertStringContainsString('Already passed', $registrarOptions[$passedSec->id]);

        // Student modal excludes GE-101 from CheckboxList, tucks it into collapsed disclosure, tags Failure Origin,
        // orders Mandatory -> Eligible -> Locked, and supports Year Level filter pills.
        Filament::setCurrentPanel(Filament::getPanel('student'));
        $studentModal = Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->mountAction('applyAsIrregular')
            ->assertMountedActionModalSee('Already passed (1)')
            ->assertMountedActionModalSee('GE-101')
            ->assertMountedActionModalSee('Understanding the Self')
            ->assertMountedActionModalDontSee('GE-101-A')
            ->assertMountedActionModalSee('Grades > Study plan')
            ->assertMountedActionModalSee('Mandatory retake (Failed in Year 1, First Semester (2025-2026))')
            ->assertMountedActionModalSee('Full')
            ->assertMountedActionModalSee('Filter by year level');

        $html = $studentModal->getMountedActionModalHtml();
        $itPos = strpos($html, 'IT-101-A');
        $gePos = strpos($html, 'GE-102-A');
        $lockedPos = strpos($html, 'IT-201-A');
        $this->assertNotFalse($itPos);
        $this->assertNotFalse($gePos);
        $this->assertNotFalse($lockedPos);
        $this->assertLessThan($gePos, $itPos, 'Mandatory retake should appear before eligible subjects.');
        $this->assertLessThan($lockedPos, $gePos, 'Eligible subjects should appear before locked subjects.');

        // Filtering by Year 2 narrows out Year 1 eligible GE-102-A while keeping Mandatory IT-101-A and Year 2 IT-202-A
        $studentModal
            ->set('mountedActions.0.data.subject_year_filter', '2')
            ->assertMountedActionModalSee('IT-101-A')
            ->assertMountedActionModalSee('IT-202-A')
            ->assertMountedActionModalDontSee('GE-102-A');
    }

    public function test_live_validation_alerts_surface_above_list_without_locking_swap_candidates_and_full_mandatory_retake_unblocks(): void
    {
        $student = $this->student();
        $pastTerm1 = $this->term(now()->subMonths(10), now()->subMonths(7));
        $pastTerm2 = $this->term(now()->subMonths(6), now()->subMonths(2));
        $currentTerm = $this->openTermWithTimetableAndFeePlan();
        $timetable = PublishedTimetableVersion::query()->where('term_id', $currentTerm->id)->firstOrFail();

        $failedOpen = $this->recurringEntry('IT-101', 'Programming Fundamentals', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $failedFullOnly = $this->recurringEntry('MATH-101', 'College Algebra', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $swapCourse = $this->recurringEntry('GE-102', 'Purposive Communication', 3.0, 1, 'Second Semester', Term::TypeSecondSemester);
        $coreqA = $this->recurringEntry('CS-201', 'Programming Lab A', 2.0, 1, 'Second Semester', Term::TypeSecondSemester);
        $coreqB = $this->recurringEntry('CS-201L', 'Programming Lab B', 1.0, 1, 'Second Semester', Term::TypeSecondSemester);
        $this->recurringEntry('GE-104', 'Art Appreciation', 3.0, 1, 'Second Semester', Term::TypeSecondSemester); // brings Second Sem normal load to 9 units

        CourseRequirement::factory()->create([
            'course_specification_id' => $coreqA->course_specification_id,
            'related_course_id' => $coreqB->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypeCorequisite,
            'group_key' => 'coreq-b',
            'state' => CourseRequirement::StateActive,
        ]);
        CourseRequirement::factory()->create([
            'course_specification_id' => $coreqB->course_specification_id,
            'related_course_id' => $coreqA->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypeCorequisite,
            'group_key' => 'coreq-a',
            'state' => CourseRequirement::StateActive,
        ]);

        $this->attempt($student, $pastTerm1, $failedOpen, '5.00', GradeRosterRow::CategoryFailed);
        $this->attempt($student, $pastTerm2, $failedFullOnly, '5.00', GradeRosterRow::CategoryFailed);

        $retakeOpenSec = $this->publishedSection($currentTerm, $timetable, $failedOpen, 'IT-101-A', 1, '08:00:00', '09:30:00');
        $fullRetakeSec = $this->publishedSection($currentTerm, $timetable, $failedFullOnly, 'MATH-101-A', 2, '08:00:00', '09:30:00', capacity: 1);
        $swapSecA = $this->publishedSection($currentTerm, $timetable, $swapCourse, 'GE-102-A', 3, '08:00:00', '09:30:00');
        $swapSecB = $this->publishedSection($currentTerm, $timetable, $swapCourse, 'GE-102-B', 1, '08:30:00', '10:00:00'); // clashes with IT-101-A and duplicates GE-102
        $coreqSecA = $this->publishedSection($currentTerm, $timetable, $coreqA, 'CS-201-A', 4, '10:00:00', '11:30:00');
        $coreqSecB = $this->publishedSection($currentTerm, $timetable, $coreqB, 'CS-201L-A', 5, '10:00:00', '11:30:00');

        // Fill MATH-101-A so the mandatory retake has ZERO open seats
        $filler = $this->student();
        $fillerEnrollment = Enrollment::factory()->for($currentTerm)->for($filler)->create([
            'credential_user_id' => $filler->user_id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $fillerEnrollment->id,
            'term_offering_id' => $fullRetakeSec->term_offering_id,
            'section_id' => $fullRetakeSec->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => 3.00,
        ]);

        $case = Enrollment::factory()->create([
            'credential_user_id' => $student->user_id,
            'student_profile_id' => $student->id,
            'term_id' => $currentTerm->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'current_proposal_version_id' => null,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        $modal = Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->mountAction('applyAsIrregular')
            ->assertMountedActionModalSee('MATH-101 — College Algebra · Mandatory retake · All sections full (Registrar will assist)');

        // Duplicate course + schedule clash + overload + unpaired corequisite all appear live in the banner
        $modal->set('mountedActions.0.data.section_ids', [$retakeOpenSec->id, $swapSecA->id, $swapSecB->id, $coreqSecA->id])
            ->assertMountedActionModalSee('Duplicate subject: Choose only one class for GE-102 (GE-102-A, GE-102-B)')
            ->assertMountedActionModalSee('Warning: schedule clash')
            ->assertMountedActionModalSee('Warning: exceeds maximum allowed load of 9 units')
            ->assertMountedActionModalSee('Corequisite needed: CS-201');

        // Unticking the open mandatory retake surfaces the live unticked-retake alert
        $modal->set('mountedActions.0.data.section_ids', [$swapSecA->id])
            ->assertMountedActionModalSee('Mandatory retake missing: You must retake IT-101.');

        // Pairing the mutual corequisite + keeping open mandatory retake clears alerts and submits even though MATH-101 is full!
        $request = app(SubmitIrregularEnrollmentRequest::class)->execute(
            $case,
            $student->user,
            [$retakeOpenSec->id, $swapSecA->id, $coreqSecA->id, $coreqSecB->id],
            'MATH-101 is full.',
        );
        $this->assertSame(IrregularEnrollmentRequest::StateSubmitted, $request->state);
        $this->assertCount(4, $request->sectionIds());
    }

    public function test_wave1_readiness_and_missing_prior_history_gate_self_service_entry(): void
    {
        $academicYear = AcademicYear::factory()->create([
            'label' => '2026-2027',
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $earlierAy = AcademicYear::factory()->create([
            'label' => '2024-2025',
            'starts_on' => now()->subYears(2)->toDateString(),
            'ends_on' => now()->subYear()->toDateString(),
            'state' => AcademicYear::StateClosed,
        ]);

        // 1) Open term missing Timetable + Fee Plan -> Enroll now / Enroll as irregular withheld
        $unreadyTerm = Term::factory()->for($academicYear)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'registration_applicability' => 'AllEligible',
        ]);
        $package = TermCalendarPackage::factory()->for($unreadyTerm)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addDays(10)->toDateString(),
        ]);

        $student = $this->student();
        $pastTerm = $this->term(now()->subMonths(6), now()->subMonths(2));
        $failedEntry = $this->recurringEntry('IT-101', 'Programming 1', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $this->attempt($student, $pastTerm, $failedEntry, '5.00', GradeRosterRow::CategoryFailed);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->assertSee('Enrollment is not ready yet')
            ->assertSee('Awaiting setup')
            ->assertActionHidden('startRegistration')
            ->assertDontSee('Enroll as irregular');

        // 2) Publish timetable + fee plan; now test multi-year irregular student with zero prior credits (hasMissingPriorHistory)
        PublishedTimetableVersion::factory()->for($unreadyTerm)->create(['state' => PublishedTimetableVersion::StatePublished]);
        $feePlan = app(CreateFeePlanDraft::class)->execute(
            $this->program,
            $unreadyTerm,
            [['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'Tuition', 'amount' => '3000.00']],
            $this->accounting,
            [['code' => 'DOWN', 'label' => 'Enrollment payment', 'purpose' => 'Enrollment', 'amount' => '3000.00', 'due_at' => now()->addDays(10)->toDateTimeString(), 'required_for_enrollment' => true]],
        );
        app(PublishFeePlan::class)->execute($feePlan, $this->accounting, 'AUTH-IRREG-GATE');

        $missingHistoryUser = User::factory()->create(['status' => User::StatusActive]);
        $missingHistoryUser->assignRole('student');
        $missingHistoryProfile = StudentProfile::factory()->for($missingHistoryUser, 'user')->for($this->program)->for($this->curriculum)->create([
            'entry_academic_year_id' => $earlierAy->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        app(RecordAcademicDecision::class)->execute(
            $missingHistoryProfile,
            $unreadyTerm,
            AcademicDecision::EffectAdvisingRequired,
            null,
            null,
            'Onboarded irregular awaiting prior transcript encoding.',
            today(),
            null,
            $this->registrar,
            StudentProfile::StandingIrregular,
        );

        $this->assertTrue(app(IrregularStudentReasons::class)->hasMissingPriorHistory($missingHistoryProfile, $unreadyTerm));

        Livewire::actingAs($missingHistoryUser)
            ->test(StudentEnrollmentPage::class)
            ->assertSee('Prior academic history needed')
            ->assertSee('Prior academic history from earlier academic years has not been encoded yet.')
            ->assertActionHidden('startRegistration')
            ->assertDontSee('Enroll as irregular');
    }

    public function test_auto_open_two_step_collapse_single_lead_card_stepper_and_submitted_subjects_progression(): void
    {
        $student = $this->student();
        $pastTerm = $this->term(now()->subMonths(6), now()->subMonths(2));
        $currentTerm = $this->openTermWithTimetableAndFeePlan();
        $timetable = PublishedTimetableVersion::query()->where('term_id', $currentTerm->id)->firstOrFail();

        $failedEntry = $this->recurringEntry('IT-101', 'Programming 1', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $eligibleEntry = $this->recurringEntry('GE-102', 'Purposive Communication', 3.0, 1, 'Second Semester', Term::TypeSecondSemester);
        $this->recurringEntry('GE-105', 'Ethics', 3.0, 1, 'Second Semester', Term::TypeSecondSemester); // Second Semester normal load = 6 units
        $this->attempt($student, $pastTerm, $failedEntry, '5.00', GradeRosterRow::CategoryFailed);

        $retakeSec = $this->publishedSection($currentTerm, $timetable, $failedEntry, 'IT-101-A', 1, '08:00:00', '09:30:00');
        $eligibleSec = $this->publishedSection($currentTerm, $timetable, $eligibleEntry, 'GE-102-A', 2, '10:00:00', '11:30:00');

        Filament::setCurrentPanel(Filament::getPanel('student'));

        // Clicking "Enroll as irregular" creates the case AND auto-opens applyAsIrregular in 2-step mode (no Confirm reason step)
        $page = Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->assertActionVisible('startRegistration')
            ->assertSee('Enroll as irregular')
            ->callAction('startRegistration')
            ->assertSet('mountedActions.0.name', 'applyAsIrregular')
            ->assertMountedActionModalSee('Choose subjects')
            ->assertMountedActionModalSee('Review & submit')
            ->assertMountedActionModalDontSee('Confirm reason')
            ->assertMountedActionModalDontSee('Supporting documents');

        $case = Enrollment::query()->where('student_profile_id', $student->id)->where('term_id', $currentTerm->id)->sole();
        $this->assertSame(Enrollment::SelectionIndividuallyAdvised, $case->selection_basis);

        // Unsubmitted irregular case enforces Single Lead Card Rule (suppresses academic-guidance card)
        $pageHtmlBeforeSubmit = Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->assertSee('Apply for irregular enrollment')
            ->assertDontSee('Needs attention')
            ->assertDontSee('Why these subjects')
            ->html();
        $this->assertStringNotContainsString('Advising required', $pageHtmlBeforeSubmit);

        // Submit the irregular application
        app(SubmitIrregularEnrollmentRequest::class)->execute(
            $case,
            $student->user,
            [$retakeSec->id, $eligibleSec->id],
            'Prefer morning classes.',
        );

        // Post-submission Enrollment page: Single Lead Card, Registrar review stepper (not Prepare subjects),
        // no Study plan redirect on step 2, and "Your submitted subjects (6 units)" instead of misleading projection.
        Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->assertSee('Irregular application submitted')
            ->assertSee('Waiting for Registrar')
            ->assertSee('Registrar review')
            ->assertDontSee('Prepare subjects')
            ->assertSee('Your submitted subjects (6 units)')
            ->assertSee('IT-101')
            ->assertSee('GE-102')
            ->assertSee('Prefer morning classes.')
            ->assertDontSee('The Registrar selected these subjects')
            ->assertDontSee('Needs attention');

        // Dashboard and Profile badges show "Under Registrar review" instead of "Advising required"
        Livewire::actingAs($student->user)
            ->test(StudentDashboard::class)
            ->assertSee('Under Registrar review')
            ->assertDontSee('Advising required');

        Livewire::actingAs($student->user)
            ->test(StudentProfilePage::class)
            ->assertSee('Under Registrar review')
            ->assertDontSee('Advising required');
    }

    public function test_returnee_irregular_wizard_keeps_three_step_flow_with_supporting_documents(): void
    {
        $student = $this->student();
        $pastTerm = $this->term(now()->subMonths(12), now()->subMonths(8));
        $currentTerm = $this->openTermWithTimetableAndFeePlan();
        $timetable = PublishedTimetableVersion::query()->where('term_id', $currentTerm->id)->firstOrFail();

        $entry = $this->recurringEntry('GE-103', 'Readings in Philippine History', 3.0, 1, 'First Semester', Term::TypeFirstSemester);
        $this->attempt($student, $pastTerm, $entry, '2.00', GradeRosterRow::CategoryPassing);

        StudentLifecycleChange::query()->create([
            'student_profile_id' => $student->id,
            'term_id' => $currentTerm->id,
            'type' => StudentLifecycleChange::TypeReactivation,
            'state' => StudentLifecycleChange::StateApplied,
            'effective_on' => now()->subDay()->toDateString(),
            'reason' => 'Returning from LOA',
            'recorded_by' => $this->registrar->id,
        ]);

        $this->publishedSection($currentTerm, $timetable, $entry, 'GE-103-A', 1, '08:00:00', '09:30:00');

        $case = Enrollment::factory()->create([
            'credential_user_id' => $student->user_id,
            'student_profile_id' => $student->id,
            'term_id' => $currentTerm->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'current_proposal_version_id' => null,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        Livewire::actingAs($student->user)
            ->test(StudentEnrollmentPage::class)
            ->mountAction('applyAsIrregular')
            ->assertMountedActionModalSee('Confirm reason')
            ->assertMountedActionModalSee('Supporting documents')
            ->assertMountedActionModalSee('Choose subjects')
            ->assertMountedActionModalSee('Review & submit');
    }

    private function openTermWithTimetableAndFeePlan(): Term
    {
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($academicYear)->create([
            'type' => Term::TypeSecondSemester,
            'label' => 'Second Semester',
            'state' => Term::StateActive,
            'starts_on' => now()->subDays(5)->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'registration_applicability' => 'AllEligible',
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addDays(10)->toDateString(),
        ]);

        PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);

        $plan = app(CreateFeePlanDraft::class)->execute(
            $this->program,
            $term,
            [['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'Tuition', 'amount' => '3000.00']],
            $this->accounting,
            [['code' => 'DOWN', 'label' => 'Enrollment payment', 'purpose' => 'Enrollment', 'amount' => '3000.00', 'due_at' => now()->addDays(10)->toDateTimeString(), 'required_for_enrollment' => true]],
        );
        app(PublishFeePlan::class)->execute($plan, $this->accounting, 'AUTH-UX-'.$term->id);

        return $term;
    }

    private function recurringEntry(
        string $code,
        string $title,
        float $units,
        int $yearLevel,
        string $termLabel,
        string $termType,
    ): CurriculumEntry {
        $specification = CourseSpecification::factory()->create([
            'course_id' => Course::factory()->create(['code' => $code])->id,
            'title' => $title,
            'credit_units' => $units,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'state' => CourseSpecification::StateActive,
        ]);

        return CurriculumEntry::factory()->create([
            'curriculum_version_id' => $this->curriculum->id,
            'course_specification_id' => $specification->id,
            'year_level' => (string) $yearLevel,
            'term_label' => $termLabel,
            'term_type' => $termType,
        ])->load('courseSpecification.course');
    }

    private function publishedSection(
        Term $term,
        PublishedTimetableVersion $timetable,
        CurriculumEntry $entry,
        string $sectionCode,
        int $dayOfWeek,
        string $startsAt,
        string $endsAt,
        int $capacity = 30,
    ): Section {
        $offering = TermOffering::query()
            ->where('term_id', $term->id)
            ->where('curriculum_entry_id', $entry->id)
            ->first()
            ?? TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
                'state' => TermOffering::StateScheduled,
                'category' => TermOffering::CategoryRegular,
            ]);

        $section = Section::factory()->create([
            'term_offering_id' => $offering->id,
            'code' => $sectionCode,
            'state' => Section::StateOpen,
            'capacity' => $capacity,
        ])->load('termOffering.curriculumEntry.courseSpecification.course');

        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
            'section_id' => $section->id,
            'day_of_week' => $dayOfWeek,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        return $section;
    }
}
