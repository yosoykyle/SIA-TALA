<?php

namespace Tests\Feature\Enrollment;

use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Actions\Enrollment\PrepareStandardRegistration;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\StudentLifecycle\ShiftProgramAndStartEnrollment;
use App\Filament\Applicant\Pages\Dashboard as ApplicantDashboard;
use App\Filament\Applicant\Pages\Enrollment as ApplicantEnrollment;
use App\Filament\Pages\TermCalendar;
use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\FeePlans\Pages\ListFeePlans;
use App\Filament\Resources\FeePlans\Schemas\FeePlanForm;
use App\Filament\Student\Pages\Dashboard as StudentDashboard;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentSeatReservation;
use App\Models\FeePlan;
use App\Models\OfficialCredentialResult;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class FeePlanAndTimetableEnrollmentGateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        foreach ([User::StaffRoleAccounting, User::StaffRoleRegistrar, 'student', 'applicant'] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Mail::fake();
    }

    #[Test]
    public function accounting_can_select_and_draft_fee_plans_for_draft_terms_and_teach_out_inactive_programs(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $academicYear = AcademicYear::factory()->create([
            'label' => 'AY 2027-2028',
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
        ]);
        $draftTerm = Term::factory()->for($academicYear)->create([
            'label' => '1st Semester (Draft)',
            'state' => Term::StateDraft,
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
        ]);

        $activeProgram = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);
        $teachOutProgram = Program::factory()->create(['is_active' => false, 'code' => 'BSIS', 'name' => 'BS Information Systems']);
        $emptyInactiveProgram = Program::factory()->create(['is_active' => false, 'code' => 'OLDX', 'name' => 'Legacy Program']);

        StudentProfile::factory()->for($teachOutProgram)->create([
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $termOptions = FeePlanForm::termOptions();
        $this->assertArrayHasKey($draftTerm->id, $termOptions);

        $programOptions = FeePlanForm::programOptions();
        $this->assertArrayHasKey($activeProgram->id, $programOptions);
        $this->assertArrayHasKey($teachOutProgram->id, $programOptions);
        $this->assertStringContainsString('Teach-out', $programOptions[$teachOutProgram->id]);
        $this->assertArrayNotHasKey($emptyInactiveProgram->id, $programOptions);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $dueAt = now()->addDays(10)->setTimezone('Asia/Manila')->format('Y-m-d 10:00:00');

        Livewire::actingAs($accounting)
            ->test(ListFeePlans::class)
            ->mountAction('createDraft')
            ->setActionData([
                'program_id' => $teachOutProgram->id,
                'term_id' => $draftTerm->id,
                'charges' => [['label' => 'Tuition', 'amount' => '1500.00']],
                'obligations' => [['label' => 'Enrollment payment', 'amount' => '1500.00', 'due_at' => $dueAt]],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $plan = FeePlan::query()
            ->where('program_id', $teachOutProgram->id)
            ->where('term_id', $draftTerm->id)
            ->sole();

        $published = app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'AUTH-DRAFT-TEACHOUT',
            CarbonImmutable::now('Asia/Manila'),
        );

        $this->assertSame(FeePlan::StatePublished, $published->state);
    }

    #[Test]
    public function term_planning_calendar_shows_soft_fee_plan_warning_without_blocking_activation(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $todayManila = CarbonImmutable::today('Asia/Manila');
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => $todayManila->subMonth()->toDateString(),
            'ends_on' => $todayManila->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($academicYear)->create([
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'label' => '1st Semester',
            'starts_on' => $todayManila->startOfMonth()->toDateString(),
            'ends_on' => $todayManila->addMonths(4)->toDateString(),
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
            'administrative_starts_on' => $term->starts_on,
            'administrative_ends_on' => $term->ends_on,
            'classes_start_on' => $term->starts_on,
            'classes_end_on' => $term->ends_on,
        ]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        $missingProgram = Program::factory()->create(['is_active' => true, 'code' => 'BSHM', 'name' => 'BS Hospitality Management']);
        $readyProgram = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);
        $this->publishFeePlan($readyProgram, $term, $accounting);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::actingAs($registrar)
            ->withQueryParams(['termId' => $term->id])
            ->test(TermCalendar::class)
            ->assertSee('Fee plans pending in Accounting')
            ->assertSee('BS Hospitality Management (BSHM)')
            ->assertDontSee('BS Information Technology (BSIT)');

        $page->mountAction('addOperationalDates')
            ->assertMountedActionModalSee('Fee plans pending in Accounting')
            ->assertMountedActionModalSee('BS Hospitality Management (BSHM)')
            ->setActionData([
                'source_package_id' => $package->id,
                'source_token' => $package->concurrencyToken(),
                'windows' => [[
                    'window_type' => TermCalendarWindow::TypeEnrollment,
                    'opens_on' => $todayManila->toDateString(),
                    'closes_on' => $todayManila->addDays(10)->toDateString(),
                    'cutoff_at' => null,
                ]],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Activity dates updated');
    }

    #[Test]
    public function accounting_overview_and_fee_plans_show_proactive_readiness_banner_when_enrollment_open_or_opening_within_7_days(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);

        // Open term with missing Fee Plan -> MUST alert
        $openTerm = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->subDay(), now()->addDays(5), '1st Semester');
        // Opening in 5 days -> MUST alert
        $soonTerm = $this->termWithWindow($academicYear, Term::TypeSecondSemester, now()->addDays(5), now()->addDays(15), '2nd Semester');
        // Opening in 15 days -> MUST NOT alert
        $farTerm = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->addDays(15), now()->addDays(25), 'Far Future Term');
        // Special term -> MUST NOT alert (exempt)
        $specialTerm = $this->termWithWindow($academicYear, Term::TypeSpecialTerm, now()->subDay(), now()->addDays(5), 'Special Term');

        $program = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($accounting)
            ->test(ListEnrollments::class)
            ->assertSee('Enrollment is open for')
            ->assertSee('1st Semester')
            ->assertSee('Enrollment opens on')
            ->assertSee('2nd Semester')
            ->assertSee('BSIT')
            ->assertSee('Create fee plan')
            ->assertDontSee('Far Future Term, but')
            ->assertDontSee('Special Term, but');

        $alertTermIds = collect(app(EnrollmentStartReadinessQuery::class)->accountingReadinessAlerts())
            ->pluck('term_id')
            ->all();
        $this->assertContains($openTerm->id, $alertTermIds);
        $this->assertContains($soonTerm->id, $alertTermIds);
        $this->assertNotContains($farTerm->id, $alertTermIds);
        $this->assertNotContains($specialTerm->id, $alertTermIds);

        $feePlansPage = Livewire::actingAs($accounting)
            ->test(ListFeePlans::class)
            ->assertSee('BSIT')
            ->assertSee('Create fee plan');

        $feePlansPage->call('createFeePlanFor', $program->id, $openTerm->id)
            ->assertActionMounted('createDraft');

        // Publish Fee Plan for openTerm & soonTerm -> alert clears completely
        $this->publishFeePlan($program, $openTerm, $accounting);
        $this->publishFeePlan($program, $soonTerm, $accounting);

        Livewire::actingAs($accounting)
            ->test(ListEnrollments::class)
            ->assertDontSee('has no published Fee Plan yet')
            ->assertDontSee('accounting-readiness', false);
    }

    #[Test]
    public function accounting_overview_and_fee_plans_consolidate_multi_term_and_multi_program_readiness_without_stacking_cards(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);

        // 1 term + 3 missing programs -> consolidated single card with inline + <details> overflow
        $termOne = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->subDay(), now()->addDays(5), '1st Semester');
        $progA = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);
        $progB = Program::factory()->create(['is_active' => true, 'code' => 'BSCS', 'name' => 'BS Computer Science']);
        $progC = Program::factory()->create(['is_active' => true, 'code' => 'BSHM', 'name' => 'BS Hospitality Management']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $singleTermOverview = Livewire::actingAs($accounting)
            ->test(ListEnrollments::class)
            ->assertSee('Needs review')
            ->assertSee('3 programs missing published Fee Plans')
            ->assertSee('BSIT')
            ->assertDontSee('Show 1 more program (BSIT)')
            ->assertSee('create_program='.$progA->id, false)
            ->assertSee('create_program='.$progB->id, false)
            ->assertSee('create_program='.$progC->id, false)
            ->assertDontSee('tala-warning-banner', false);
        $this->assertSame(1, substr_count($singleTermOverview->html(), 'accounting-summary-bar__row'));

        $singleTermFeePlans = Livewire::actingAs($accounting)
            ->test(ListFeePlans::class)
            ->assertSee('3 programs missing published Fee Plans')
            ->assertSee('BSIT')
            ->assertDontSee('Show 1 more program (BSIT)');
        $this->assertSame(1, substr_count($singleTermFeePlans->html(), 'accounting-readiness-banner'));

        // Add 2 more open/soon terms + 4th program -> 3 terms total, term #3 + program #4 collapsed cleanly into <details>
        $progD = Program::factory()->create(['is_active' => true, 'code' => 'BSA', 'name' => 'BS Accountancy']);
        $termTwo = $this->termWithWindow($academicYear, Term::TypeSecondSemester, now()->addDays(2), now()->addDays(10), '2nd Semester');
        $termThree = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->addDays(4), now()->addDays(12), '3rd Regular Term');

        $multiTermOverview = Livewire::actingAs($accounting)
            ->test(ListEnrollments::class)
            ->assertSee('3 terms have 12 programs missing published Fee Plans')
            ->assertSee('1st Semester')
            ->assertSee('2nd Semester')
            ->assertSee('Show 1 more term')
            ->assertSee('3rd Regular Term')
            ->assertSee('Create fee plan ('.$progA->code.')')
            ->assertSee('Create fee plan ('.$progD->code.')')
            ->assertDontSee('tala-warning-banner', false);
        $this->assertSame(1, substr_count($multiTermOverview->html(), 'accounting-summary-bar__row'));

        $multiTermFeePlans = Livewire::actingAs($accounting)
            ->test(ListFeePlans::class)
            ->assertSee('3 terms have 12 programs missing published Fee Plans')
            ->assertSee('Show 1 more term')
            ->assertSee('Create fee plan ('.$progA->code.')')
            ->assertSee('Create fee plan ('.$progD->code.')');
        $this->assertSame(1, substr_count($multiTermFeePlans->html(), 'accounting-readiness-banner'));
        $this->assertSame(1, substr_count($multiTermFeePlans->html(), 'tala-access-alert--warning'));
    }

    #[Test]
    public function enrollment_start_readiness_blocks_regular_semesters_without_timetable_or_fee_plan_and_exempts_special_term(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $regularTerm = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->subDay(), now()->addDays(5), '1st Semester');
        $specialTerm = $this->termWithWindow($academicYear, Term::TypeSpecialTerm, now()->subDay(), now()->addDays(5), 'Special Term');
        $program = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);

        $query = app(EnrollmentStartReadinessQuery::class);

        // 1) Missing both
        $bothMissing = $query->evaluate($regularTerm, $program);
        $this->assertFalse($bothMissing['ready']);
        $this->assertSame('missing_timetable_and_fee_plan', $bothMissing['blocked_code']);
        $this->assertTrue($bothMissing['missing_timetable']);
        $this->assertTrue($bothMissing['missing_fee_plan']);

        // 2) Publish timetable -> still missing fee plan
        PublishedTimetableVersion::factory()->create(['term_id' => $regularTerm->id]);
        $missingFeePlan = $query->evaluate($regularTerm, $program);
        $this->assertFalse($missingFeePlan['ready']);
        $this->assertSame('missing_fee_plan', $missingFeePlan['blocked_code']);
        $this->assertFalse($missingFeePlan['missing_timetable']);
        $this->assertTrue($missingFeePlan['missing_fee_plan']);

        // 3) Publish fee plan -> ready!
        $this->publishFeePlan($program, $regularTerm, $accounting);
        $ready = $query->evaluate($regularTerm, $program);
        $this->assertTrue($ready['ready']);
        $this->assertNull($ready['blocked_code']);

        // 4) Special term exempts timetable and fee plan
        $special = $query->evaluate($specialTerm, $program);
        $this->assertTrue($special['ready']);
        $this->assertTrue($special['exempt_special_term']);
        $this->assertFalse($special['missing_timetable']);
        $this->assertFalse($special['missing_fee_plan']);
    }

    #[Test]
    public function missing_fee_plan_blocks_self_service_and_standard_registrar_starts_and_reserves_zero_seats(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $term = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->subDay(), now()->addDays(5), '1st Semester');
        $program = Program::factory()->create(['is_active' => true, 'code' => 'BSIT', 'name' => 'BS Information Technology']);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $spec = CourseSpecification::factory()->create(['credit_units' => 3.00]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'year_level' => 1,
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        $section = Section::factory()->for($offering, 'termOffering')->create(['state' => Section::StateOpen, 'capacity' => 30]);
        $timetable = PublishedTimetableVersion::factory()->create(['term_id' => $term->id]);
        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create(['section_id' => $section->id]);

        // Continuing regular student
        $studentProfile = StudentProfile::factory()->for($program)->for($curriculum, 'curriculumVersion')->create([
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $studentProfile->user->update(['status' => User::StatusActive]);
        $studentProfile->user->assignRole('student');

        // Ready applicant (First Year -> StandardCurriculum)
        $application = $this->readyApplicant($term, $program, AdmissionApplication::PathFirstYear);

        // 1) Student entry context & dashboard hide Go to Enrollment and expose structured flags
        $context = app(RegistrationEntryContext::class)->forUser($studentProfile->user->fresh());
        $this->assertFalse($context['can_start']);
        $this->assertSame('missing_fee_plan', $context['blocked_code']);
        $this->assertTrue($context['missing_fee_plan']);
        $this->assertFalse($context['missing_timetable']);
        $this->assertStringContainsString('fees for BS Information Technology are not finalized yet', (string) $context['blocked_reason']);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        Livewire::actingAs($studentProfile->user->fresh())
            ->test(StudentDashboard::class)
            ->assertSee('Awaiting setup')
            ->assertSee('fees for BS Information Technology are not finalized yet')
            ->assertDontSee('Go to Enrollment');

        // 2) Applicant projection, dashboard, and enrollment page withhold clickable Open enrollment / Enroll now
        $availability = app(ReadyApplicantProjectionQuery::class)->enrollmentAvailability($application);
        $this->assertFalse($availability['available']);
        $this->assertSame('missing_fee_plan', $availability['status']);

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        Livewire::actingAs($application->user->fresh())
            ->test(ApplicantDashboard::class)
            ->assertSee('Enrollment dates are open')
            ->assertSee('fees for BS Information Technology are not finalized yet')
            ->assertDontSee('Open enrollment');

        Livewire::actingAs($application->user->fresh())
            ->test(ApplicantEnrollment::class)
            ->assertSee('fees for BS Information Technology are not finalized yet')
            ->assertActionHidden('startRegistration');

        // 3) Server-side StartRegistrationCase rejects SelfService and RegistrarAssisted StandardCurriculum
        try {
            app(StartRegistrationCase::class)->forContinuingStudent($studentProfile, $term, $studentProfile->user->fresh());
            $this->fail('Expected ValidationException for SelfService continuing student without Fee Plan.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('enrollments', 0);
        }

        try {
            app(StartRegistrationCase::class)->forReadyApplicant($application, $term, $registrar, 'RegistrarAssisted');
            $this->fail('Expected ValidationException for RegistrarAssisted StandardCurriculum applicant without Fee Plan.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('enrollments', 0);
        }

        // 4) PrepareStandardRegistration called on an un-assessable standard case reserves ZERO seats and notifies 0 Accounting users
        $accounting = $this->staff(User::StaffRoleAccounting);
        $manualStandardCase = Enrollment::factory()->for($term)->create([
            'student_profile_id' => $studentProfile->id,
            'credential_user_id' => $studentProfile->user_id,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'started_by' => $studentProfile->user_id,
        ]);

        app(PrepareStandardRegistration::class)->execute($manualStandardCase, $studentProfile->user->fresh());

        $this->assertSame(0, EnrollmentSeatReservation::query()->where('enrollment_id', $manualStandardCase->id)->count());
        $this->assertNull($manualStandardCase->fresh()->current_proposal_version_id);
        $this->assertCount(0, $accounting->notifications()->get()->filter(
            fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review',
        ));
    }

    #[Test]
    public function registrar_assisted_individually_advised_and_late_exceptions_require_override_and_special_term_passes(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $registrar->givePermissionTo(Permission::findOrCreate('approve-documents', 'web'));

        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $regularTerm = $this->termWithWindow($academicYear, Term::TypeFirstSemester, now()->subDay(), now()->addDays(5), '1st Semester');
        $specialTerm = $this->termWithWindow($academicYear, Term::TypeSpecialTerm, now()->subDay(), now()->addDays(5), 'Special Term');
        $program = Program::factory()->create(['is_active' => true, 'code' => 'BSHM', 'name' => 'BS Hospitality Management']);
        $targetCurriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);

        // Transferee ready applicant (IndividuallyAdvised) without Fee Plan or Timetable
        $transfereeApp = $this->readyApplicant($regularTerm, $program, AdmissionApplication::PathTransferee);

        // Server-side rejects without explicit override flag
        try {
            app(StartRegistrationCase::class)->forReadyApplicant($transfereeApp, $regularTerm, $registrar, 'RegistrarAssisted');
            $this->fail('Expected ValidationException when override flag is omitted.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('enrollments', ['admission_application_id' => $transfereeApp->id]);
        }

        // ViewAdmissionApplication shows blocker/warning and allows Registrar-assisted IndividuallyAdvised with confirmation checkbox
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($registrar)
            ->test(ViewAdmissionApplication::class, ['record' => $transfereeApp->id])
            ->assertActionVisible('startEnrollment')
            ->mountAction('startEnrollment')
            ->assertMountedActionModalSee('Accounting has not published a Fee Plan yet')
            ->setActionData(['confirm_unready_override' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Enrollment started');

        $this->assertDatabaseHas('enrollments', [
            'admission_application_id' => $transfereeApp->id,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
        ]);

        // Shiftee via ShiftProgramAndStartEnrollment rejects without override and succeeds with override
        $student = StudentProfile::factory()->create(['lifecycle_status' => StudentProfile::LifecycleActive]);
        $student->user->assignRole('student');
        $shiftPayload = [
            'student_profile_id' => $student->id,
            'term_id' => $regularTerm->id,
            'effective_on' => $regularTerm->starts_on->toDateString(),
            'reason' => 'Approved shift',
            'target_program_id' => $program->id,
            'target_curriculum_version_id' => $targetCurriculum->id,
            'credit_entries' => [],
        ];

        try {
            app(ShiftProgramAndStartEnrollment::class)->recordAndOptionallyEnroll($shiftPayload, $registrar, applyAndEnroll: true);
            $this->fail('Expected ValidationException when ShiftProgramAndStartEnrollment lacks override.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('enrollments', ['student_profile_id' => $student->id, 'term_id' => $regularTerm->id]);
        }

        $shifted = app(ShiftProgramAndStartEnrollment::class)->recordAndOptionallyEnroll(
            $shiftPayload,
            $registrar,
            applyAndEnroll: true,
            allowUnreadyFeeOrTimetableOverride: true,
        );
        $this->assertInstanceOf(Enrollment::class, $shifted['enrollment']);

        // Special Term allows SelfService continuing student WITHOUT Fee Plan or Timetable
        $specialStudent = StudentProfile::factory()->for($program)->for($targetCurriculum, 'curriculumVersion')->create([
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $specialStudent->user->update(['status' => User::StatusActive]);
        $specialStudent->user->assignRole('student');

        $specialCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $specialStudent,
            $specialTerm,
            $specialStudent->user->fresh(),
        );
        $this->assertSame($specialTerm->id, $specialCase->term_id);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    private function termWithWindow(
        AcademicYear $academicYear,
        string $type,
        CarbonInterface $opensOn,
        CarbonInterface $closesOn,
        string $label,
    ): Term {
        $term = Term::factory()->for($academicYear)->create([
            'type' => $type,
            'label' => $label,
            'state' => Term::StateActive,
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'registration_applicability' => 'AllEligible',
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);

        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => $opensOn->toDateString(),
            'closes_on' => $closesOn->toDateString(),
        ]);

        return $term;
    }

    private function publishFeePlan(Program $program, Term $term, User $accounting): FeePlan
    {
        $plan = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'Tuition', 'amount' => '5000.00']],
            $accounting,
            [[
                'code' => 'DOWN',
                'label' => 'Enrollment payment',
                'purpose' => 'Enrollment',
                'amount' => '5000.00',
                'due_at' => now()->addDays(10)->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
        );

        return app(PublishFeePlan::class)->execute($plan, $accounting, 'AUTH-READY-'.$program->id);
    }

    private function readyApplicant(Term $term, Program $program, string $path): AdmissionApplication
    {
        $cycle = AdmissionCycle::factory()->for($term)->create();
        $requirementSet = AdmissionRequirementSet::factory()->for($cycle)->create([
            'state' => AdmissionRequirementSet::StateDraft,
            'application_path' => $path,
        ]);
        $requirement = AdmissionRequirement::factory()->create([
            'admission_requirement_set_id' => $requirementSet->id,
            'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
        ]);
        $requirementSet->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'effective_at' => now(),
            'published_at' => now(),
        ]);

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');

        $application = AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateAdmitted,
            'application_path' => $path,
        ]);

        $version = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_set_id' => $requirementSet->id,
        ]);
        $application->update(['current_submission_version_id' => $version->id]);

        $decision = AdmissionDecision::factory()->create([
            'admission_application_id' => $application->id,
            'application_submission_version_id' => $version->id,
            'decision' => AdmissionDecision::DecisionAdmitted,
        ]);

        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($application)->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $decision->decided_by,
        ]);

        OfficialCredentialResult::factory()->verified()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_id' => $requirement->id,
        ]);

        return $application->fresh();
    }
}
