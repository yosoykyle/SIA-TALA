<?php

namespace Tests\Feature\Finance;

use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\PrepareStandardRegistration;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PaymentPostedNotificationService;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\Hold;
use App\Models\Payment;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ConnectedAccountingNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        foreach ([
            'applicant',
            'student',
            User::StaffRoleAccounting,
            User::StaffRoleRegistrar,
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Mail::fake();
        Storage::fake('local');
    }

    public function test_payment_posted_sends_bell_notification_to_pre_student_applicant_and_student_without_duplication(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $applicantCase = Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $applicant->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $applicantAccount = TermAccount::factory()->create([
            'enrollment_id' => $applicantCase->id,
            'credential_user_id' => $applicant->id,
            'term_id' => $term->id,
        ]);
        $applicantPayment = Payment::factory()->create([
            'term_account_id' => $applicantAccount->id,
            'student_profile_id' => null,
            'term_id' => $term->id,
            'state' => Payment::StatePosted,
            'amount' => '3500.00',
            'provider_reference' => 'APP-PAY-001',
        ]);

        app(PaymentPostedNotificationService::class)->record($applicantPayment);

        $applicantNotifications = $applicant->notifications()->get();
        $this->assertCount(1, $applicantNotifications);
        $this->assertSame('Payment posted', data_get($applicantNotifications->first()->data, 'title'));
        $this->assertSame(
            route('filament.applicant.pages.dashboard'),
            data_get($applicantNotifications->first()->data, 'actions.0.url'),
        );
        $this->assertTrue($registrar->notifications()->get()->contains(
            fn ($n): bool => (string) data_get($n->data, 'title') === 'Payment verified for pending enrollment',
        ));

        $dualRoleStudent = User::factory()->create(['status' => User::StatusActive]);
        $dualRoleStudent->assignRole(['applicant', 'student']);
        $profile = StudentProfile::factory()->create(['user_id' => $dualRoleStudent->id]);
        $studentCase = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $dualRoleStudent->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $studentAccount = TermAccount::factory()->create([
            'enrollment_id' => $studentCase->id,
            'credential_user_id' => $dualRoleStudent->id,
            'term_id' => $term->id,
        ]);
        $studentPayment = Payment::factory()->create([
            'term_account_id' => $studentAccount->id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'state' => Payment::StatePosted,
            'amount' => '4500.00',
            'provider_reference' => 'STU-PAY-001',
        ]);

        app(PaymentPostedNotificationService::class)->record($studentPayment, suppressRegistrarAlert: true);

        $studentNotifications = $dualRoleStudent->notifications()->get();
        $this->assertCount(1, $studentNotifications);
        $this->assertSame('Payment posted', data_get($studentNotifications->first()->data, 'title'));
        $this->assertSame(
            route('filament.student.pages.finance'),
            data_get($studentNotifications->first()->data, 'actions.0.url'),
        );
    }

    public function test_rejecting_payment_evidence_notifies_owning_student_and_applicant_with_note_and_link(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $term = Term::factory()->create(['state' => Term::StateActive, 'label' => '1st Semester 2027-2028']);
        $this->enableDigitalChannels($accounting);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id]);
        $studentEvidence = $this->submittedEvidenceFor($studentUser, $term, $studentProfile);

        app(ReviewPaymentEvidence::class)->reject($studentEvidence, $accounting, 'Receipt image is cropped.');

        $studentAlert = $studentUser->notifications()->latest()->first();
        $this->assertNotNull($studentAlert);
        $this->assertSame('Payment receipt needs attention', data_get($studentAlert->data, 'title'));
        $this->assertSame('warning', data_get($studentAlert->data, 'status'));
        $this->assertStringContainsString('Receipt image is cropped.', (string) data_get($studentAlert->data, 'body'));
        $this->assertSame(route('filament.student.pages.finance'), data_get($studentAlert->data, 'actions.0.url'));

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $applicantEvidence = $this->submittedEvidenceFor($applicant, $term, null);

        app(ReviewPaymentEvidence::class)->reject($applicantEvidence, $accounting, 'Reference number does not match bank slip.');

        $applicantAlert = $applicant->notifications()->latest()->first();
        $this->assertNotNull($applicantAlert);
        $this->assertSame('Payment receipt needs attention', data_get($applicantAlert->data, 'title'));
        $this->assertSame('warning', data_get($applicantAlert->data, 'status'));
        $this->assertStringContainsString('Reference number does not match bank slip.', (string) data_get($applicantAlert->data, 'body'));
        $this->assertSame(route('filament.applicant.pages.dashboard'), data_get($applicantAlert->data, 'actions.0.url'));
    }

    public function test_tor_hold_placed_and_lifted_notify_active_registrars_once_per_transition(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $activeRegistrar = $this->staff(User::StaffRoleRegistrar);
        $inactiveRegistrar = User::factory()->create(['status' => User::StatusDisabled]);
        $inactiveRegistrar->assignRole(User::StaffRoleRegistrar);

        $student = StudentProfile::factory()->create([
            'first_name' => 'Maria',
            'middle_name' => null,
            'last_name' => 'Santos',
            'student_number' => '2026-00987',
        ]);

        $service = app(OfficialOutputRestrictionService::class);
        $restriction = $service->record($student, $accounting, 'Unpaid library and tuition balance');
        // Recording the exact same active hold again is idempotent and must not duplicate notifications.
        $service->record($student, $accounting, 'Unpaid library and tuition balance');

        $placedNotifications = $activeRegistrar->notifications()->get()
            ->filter(fn ($n): bool => data_get($n->data, 'title') === 'TOR payment hold placed')
            ->values();

        $this->assertCount(1, $placedNotifications);
        $this->assertSame('warning', data_get($placedNotifications->first()->data, 'status'));
        $this->assertStringContainsString('Maria Santos', (string) data_get($placedNotifications->first()->data, 'body'));
        $this->assertSame(
            route('filament.admin.pages.completion-and-tor', ['work' => 'tor', 'find' => '2026-00987']),
            data_get($placedNotifications->first()->data, 'actions.0.url'),
        );
        $this->assertCount(0, $inactiveRegistrar->notifications()->get());

        $service->resolve($restriction, $accounting, 'Cleared via cashier payment OR-9910');
        // Resolving an already-resolved restriction must not notify again.
        $service->resolve($restriction->fresh(), $accounting, 'Duplicate resolve');

        $liftedNotifications = $activeRegistrar->notifications()->get()
            ->filter(fn ($n): bool => data_get($n->data, 'title') === 'TOR payment hold lifted')
            ->values();

        $this->assertCount(1, $liftedNotifications);
        $this->assertSame('success', data_get($liftedNotifications->first()->data, 'status'));
        $this->assertStringContainsString('Maria Santos', (string) data_get($liftedNotifications->first()->data, 'body'));
        $this->assertSame(
            route('filament.admin.pages.completion-and-tor', ['work' => 'tor', 'find' => '2026-00987']),
            data_get($liftedNotifications->first()->data, 'actions.0.url'),
        );
    }

    public function test_preparing_and_reserving_subjects_notifies_accounting_only_when_assessment_is_needed(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        $setup = $this->registrationSetup();
        $term = $setup['term'];
        $program = $setup['program'];
        $curriculum = $setup['curriculum'];
        $section = $setup['section'];

        // 1) Standard curriculum WITHOUT a Published Fee Plan -> reserves seats, fails auto-assessment, notifies Accounting.
        $standardNoPlan = $this->readyApplicantCase($program, $term, $registrar);
        app(PrepareStandardRegistration::class)->execute($standardNoPlan, $registrar);

        $standardNoPlan = $standardNoPlan->fresh();
        $this->assertNotNull($standardNoPlan->current_proposal_version_id);
        $this->assertSame(RegistrationProposalVersion::StateDraft, $standardNoPlan->currentProposalVersion->state);

        $assessmentAlerts = $accounting->notifications()->get()
            ->filter(fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review')
            ->values();
        $this->assertCount(1, $assessmentAlerts);
        $this->assertSame(
            route('filament.admin.resources.enrollments.view', [
                'record' => $standardNoPlan->id,
                'from_tab' => 'assessment_required',
            ]),
            data_get($assessmentAlerts->first()->data, 'actions.0.url'),
        );

        // 2) Standard curriculum WITH a Published Fee Plan -> auto-creates Assessment, must NOT notify Accounting.
        $plan = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'TUITION', 'label' => 'Tuition', 'category' => 'tuition', 'amount' => '6000.00']],
            $accounting,
            obligations: [[
                'code' => 'DOWN',
                'label' => 'Downpayment',
                'purpose' => 'Enrollment',
                'amount' => '6000.00',
                'due_at' => now()->addDays(7)->toDateString(),
                'required_for_enrollment' => true,
            ]],
        );
        app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'AUTH-PLAN-1',
            CarbonImmutable::now(config('app.timezone')),
        );

        $standardWithPlan = $this->readyApplicantCase($program, $term, $registrar);
        app(PrepareStandardRegistration::class)->execute($standardWithPlan, $registrar);
        $this->assertCount(1, $accounting->notifications()->get()->filter(
            fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review',
        ));

        // 3) Individually Advised: PrepareRegistrationProposal alone waits for Registrar (no alert);
        //    PlaceRegistrationProposal reserves seats and enters Accounting's queue (sends alert).
        $advisedStudent = StudentProfile::factory()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);
        $advisedStudent->user->update(['status' => User::StatusActive]);
        $advisedStudent->user->assignRole('student');
        $advisedCase = Enrollment::factory()->create([
            'student_profile_id' => $advisedStudent->id,
            'credential_user_id' => $advisedStudent->user_id,
            'term_id' => $term->id,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);

        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $advisedCase,
            $registrar,
            [$section->id],
            $advisedCase->lock_version,
        );
        $this->assertCount(1, $accounting->notifications()->get()->filter(
            fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review',
        ));

        app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        $alertsAfterPlace = $accounting->notifications()->get()
            ->filter(fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review')
            ->values();
        $this->assertCount(2, $alertsAfterPlace);
        $this->assertTrue($alertsAfterPlace->contains(
            fn ($n): bool => data_get($n->data, 'actions.0.url') === route('filament.admin.resources.enrollments.view', [
                'record' => $advisedCase->id,
                'from_tab' => 'assessment_required',
            ]),
        ));

        // 4) Waiting for Registrar (blocking hold stops PlaceRegistrationProposal) -> must NOT notify Accounting.
        $blockedStudent = StudentProfile::factory()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);
        $blockedStudent->user->update(['status' => User::StatusActive]);
        $blockedStudent->user->assignRole('student');
        Hold::factory()->create([
            'student_profile_id' => $blockedStudent->id,
            'hold_type' => Hold::TypeEnrollment,
            'blocking_level' => Hold::BlockingEnrollment,
            'status' => Hold::StatusActive,
        ]);
        $blockedCase = Enrollment::factory()->create([
            'student_profile_id' => $blockedStudent->id,
            'credential_user_id' => $blockedStudent->user_id,
            'term_id' => $term->id,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);

        app(PrepareStandardRegistration::class)->execute($blockedCase, $registrar);
        $this->assertCount(2, $accounting->notifications()->get()->filter(
            fn ($n): bool => data_get($n->data, 'title') === 'Enrollment needs assessment review',
        ));
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    private function enableDigitalChannels(User $accounting): void
    {
        app(SchoolPaymentChannels::class)->update([
            'bank_transfer' => [
                'enabled' => true,
                'accounts' => [[
                    'bank_name' => 'Land Bank of the Philippines',
                    'branch' => 'Main',
                    'account_name' => 'Servitech Institute Asia',
                    'account_number' => '0011-2233-44',
                ]],
            ],
            'e_wallets' => ['enabled' => false, 'accounts' => []],
            'cash' => ['enabled' => true, 'location' => 'Cashier Window 1'],
        ], $accounting);
    }

    private function submittedEvidenceFor(User $learner, Term $term, ?StudentProfile $profile): PaymentEvidenceVersion
    {
        $case = Enrollment::factory()->create([
            'student_profile_id' => $profile?->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'source_proposal_version_id' => null,
            'total' => '5000.00',
            'subtotal' => '5000.00',
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'ENROLLMENT',
            'label' => 'Enrollment downpayment',
            'purpose' => 'Enrollment',
            'amount' => '5000.00',
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);

        return app(SubmitPaymentEvidence::class)->execute(
            $account,
            $learner,
            UploadedFile::fake()->image('receipt-'.Str::random(6).'.png', 20, 20),
            '5000.00',
            'bank_transfer',
            now()->subHour(),
            'REF-'.Str::upper(Str::random(6)),
        );
    }

    /**
     * @return array{term: Term, program: Program, curriculum: CurriculumVersion, section: Section}
     */
    private function registrationSetup(): array
    {
        $academicYear = AcademicYear::factory()->create(['state' => AcademicYear::StateActive]);
        $term = Term::factory()->for($academicYear)->create([
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addDays(14)->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'state' => CurriculumVersion::StateActive,
        ]);
        $spec = CourseSpecification::factory()->create([
            'credit_units' => '3.00',
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec)->create([
            'year_level' => 'First Year',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
            'sequence' => 1,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry)->create([
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'state' => Section::StateOpen,
            'capacity' => 30,
        ]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);
        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
            'section_id' => $section->id,
            'meeting_sequence' => 1,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:30:00',
        ]);

        return [
            'term' => $term,
            'program' => $program,
            'curriculum' => $curriculum,
            'section' => $section,
        ];
    }

    private function readyApplicantCase(Program $program, Term $term, User $registrar): Enrollment
    {
        $cycle = AdmissionCycle::factory()->for($term)->create([
            'state' => AdmissionCycle::StatePublished,
        ]);
        $application = AdmissionApplication::factory()->for($cycle, 'admissionCycle')->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_path' => AdmissionApplication::PathFirstYear,
            'application_state' => AdmissionApplication::StateAdmitted,
        ]);
        $applicant = $application->user;
        $applicant->update(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $applicant->assignRole('applicant');
        $requirementSet = AdmissionRequirementSet::factory()->published()->for($cycle)->create([
            'application_path' => $application->application_path,
        ]);
        $submission = ApplicationSubmissionVersion::factory()
            ->for($application, 'application')
            ->for($requirementSet, 'requirementSet')
            ->create(['submitted_by' => $applicant->id]);
        $application->update(['current_submission_version_id' => $submission->id]);
        AdmissionDecision::factory()->admitted()->for($application, 'application')->create([
            'application_submission_version_id' => $submission->id,
            'decided_by' => $registrar->id,
            'decided_at' => now(),
        ]);
        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($application->fresh())->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $registrar->id,
        ]);

        return Enrollment::factory()->create([
            'credential_user_id' => $applicant->id,
            'admission_application_id' => $application->id,
            'student_profile_id' => null,
            'term_id' => $term->id,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
    }
}
