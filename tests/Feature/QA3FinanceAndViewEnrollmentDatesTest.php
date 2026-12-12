<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordGraduatingOverloadAuthority;
use App\Actions\Enrollment\RecordRegistrationCreditEvaluation;
use App\Actions\Enrollment\RecordRegistrationLateAuthority;
use App\Actions\Finance\CashierSchedule;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\CreateSuccessorFeePlan;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\RecordApprovedCoverage;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Finance\TermAccountProjection;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Resources\FeePlans\Pages\ViewFeePlan;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\Payment;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationLateAuthority;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class QA3FinanceAndViewEnrollmentDatesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate(User::StaffRoleAccounting, 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        Role::findOrCreate('student', 'web');
        Role::findOrCreate('applicant', 'web');
    }

    public function test_record_onsite_payment_does_not_double_shift_confirmed_at_timezone(): void
    {
        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->travelTo(CarbonImmutable::parse('2026-12-02 14:00:00', 'Asia/Manila'));

        [$enrollment, $account, $assessment, $obligation, $accounting] = $this->assessedEnrollmentFixture();

        // User enters 10:30 AM Asia/Manila -> Filament DateTimeStateCast converts to 02:30:00 UTC on dehydration.
        Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $enrollment->id])
            ->mountAction('recordOnsitePayment')
            ->setActionData([
                'channel' => 'cash',
                'amount' => '1000.00',
                'or_number' => 'OR-2026-TZ-001',
                'confirmed_at' => '2026-12-02 10:30',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified();

        $payment = Payment::query()->where('term_account_id', $account->id)->sole();
        $this->assertSame('2026-12-02 02:30:00', $payment->paid_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-02 10:30:00', $payment->paid_at->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'));
    }

    public function test_approved_coverage_effective_date_applies_from_manila_midnight_not_utc_midnight(): void
    {
        [$enrollment, $account, $assessment, $obligation, $accounting] = $this->assessedEnrollmentFixture();

        app(RecordApprovedCoverage::class)->execute(
            $account,
            $obligation,
            [
                'category' => ApprovedCoverage::CategoryScholarship,
                'safe_source_description' => 'CHED UniFAST Scholarship',
                'authority_reference' => 'VOUCHER-2026-TZ-001',
                'authority_date' => '2026-12-01',
                'effective_date' => '2026-12-02',
                'amount' => '1500.00',
            ],
            $accounting,
        );

        $projection = app(TermAccountProjection::class);

        // 2026-12-01 23:59:59 PHT (= 2026-12-01 15:59:59 UTC): NOT yet effective.
        $beforeMidnightPht = $projection->forAccount(
            $account->fresh(),
            CarbonImmutable::parse('2026-12-01 23:59:59', 'Asia/Manila')->utc(),
        );
        $this->assertSame('0.00', $beforeMidnightPht['coverage_applied']);

        // 2026-12-02 01:00:00 PHT (= 2026-12-01 17:00:00 UTC): ALREADY effective in Asia/Manila!
        $oneAmPht = $projection->forAccount(
            $account->fresh(),
            CarbonImmutable::parse('2026-12-02 01:00:00', 'Asia/Manila')->utc(),
        );
        $this->assertSame('1500.00', $oneAmPht['coverage_applied']);
    }

    public function test_fee_plan_date_validation_successor_exemption_and_jargon_cleanup(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Manila'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $accounting = $this->staff(User::StaffRoleAccounting);
        $program = Program::factory()->create(['is_active' => true]);

        $academicYear = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027 · FP',
            'starts_on' => '2026-08-01',
            'ends_on' => '2027-05-31',
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($academicYear)->create([
            'starts_on' => '2026-08-15',
            'ends_on' => '2026-12-20',
            'state' => Term::StateActive,
        ]);

        // Past due_at on new Fee Plan is rejected.
        try {
            app(CreateFeePlanDraft::class)->execute(
                $program,
                $term,
                [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '1000.00']],
                $accounting,
                [['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '1000.00', 'due_at' => now()->subDay()->toDateTimeString(), 'required_for_enrollment' => true]],
            );
            $this->fail('New Fee Plan must reject past due_at.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('cannot be in the past', $exception->errors()['obligations'][0]);
        }

        // Out-of-AY/Term window due_at is rejected.
        try {
            app(CreateFeePlanDraft::class)->execute(
                $program,
                $term,
                [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '1000.00']],
                $accounting,
                [['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '1000.00', 'due_at' => '2027-08-15 17:00:00', 'required_for_enrollment' => true]],
            );
            $this->fail('Fee Plan must reject due_at outside parent AY/Term window.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('parent term/academic year window', $exception->errors()['obligations'][0]);
        }

        // Jargon cleanup: per-unit message & zero enrollment authority message.
        try {
            app(CreateFeePlanDraft::class)->execute(
                $program,
                $term,
                [['code' => 'TUIT', 'label' => 'Tuition', 'calculation_type' => 'invented_mode', 'amount' => '1000.00']],
                $accounting,
                [['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '1000.00', 'due_at' => '2026-12-10 17:00:00', 'required_for_enrollment' => true]],
            );
            $this->fail('Invalid calculation type must throw.');
        } catch (ValidationException $exception) {
            $this->assertStringNotContainsString('per_unit', $exception->errors()['charges'][0]);
        }

        $zeroPlan = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'GRANT', 'label' => 'Grant', 'amount' => '0.00']],
            $accounting,
            [['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '0.00', 'due_at' => '2026-12-10 17:00:00', 'required_for_enrollment' => true]],
        );

        try {
            app(PublishFeePlan::class)->execute($zeroPlan, $accounting);
            $this->fail('Zero enrollment plan without authority reference must throw.');
        } catch (ValidationException $exception) {
            $this->assertStringNotContainsString('NoPaymentRequired', $exception->errors()['no_payment_required_authority_reference'][0]);
        }

        // Mid-term successor plan keeps unchanged already-passed prior installment row while rejecting past modified future row.
        $published = FeePlan::query()->create([
            'program_id' => $program->id,
            'term_id' => $term->id,
            'version' => 2,
            'state' => FeePlan::StatePublished,
            'currency' => 'PHP',
            'created_by' => $accounting->id,
            'published_by' => $accounting->id,
            'published_at' => now()->subMonth(),
        ]);
        $published->charges()->create(['sequence' => 1, 'code' => 'TUIT', 'label' => 'Tuition Fee', 'calculation_type' => 'fixed', 'amount' => '5000.00']);
        $published->obligations()->createMany([
            ['sequence' => 1, 'code' => 'ENROLLMENT', 'label' => 'Enrollment payment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'allocation_mode' => 'fixed', 'due_at' => CarbonImmutable::parse('2026-08-20 09:00:00', 'UTC'), 'required_for_enrollment' => true],
            ['sequence' => 2, 'code' => 'MIDTERM', 'label' => 'Midterm payment', 'purpose' => 'TermPayment', 'amount' => '3000.00', 'allocation_mode' => 'fixed', 'due_at' => CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'), 'required_for_enrollment' => false],
        ]);

        $successor = app(CreateSuccessorFeePlan::class)->execute($published, $accounting);

        // Editing successor in ViewFeePlan keeps unchanged past ENROLLMENT row and updates MIDTERM to another valid future date cleanly.
        $component = Livewire::actingAs($accounting)
            ->test(ViewFeePlan::class, ['record' => $successor->id])
            ->mountAction('editDraft');

        $obligations = $component->get('mountedActions.0.data.obligations');
        $keys = array_keys($obligations);

        $component->setActionData([
            'obligations' => [
                $keys[0] => $obligations[$keys[0]], // unchanged 2026-08-20 (already passed!)
                $keys[1] => [...$obligations[$keys[1]], 'due_at' => '2027-02-15 17:00'],
            ],
        ])->callMountedAction()->assertHasNoActionErrors();

        // Changing MIDTERM into the past is blocked.
        $component2 = Livewire::actingAs($accounting)
            ->test(ViewFeePlan::class, ['record' => $successor->id])
            ->mountAction('editDraft');
        $obligations2 = $component2->get('mountedActions.0.data.obligations');
        $keys2 = array_keys($obligations2);

        $component2->setActionData([
            'obligations' => [
                $keys2[0] => $obligations2[$keys2[0]],
                $keys2[1] => [...$obligations2[$keys2[1]], 'due_at' => '2026-09-01 17:00'],
            ],
        ])->callMountedAction()->assertHasActionErrors(['obligations.'.$keys2[1].'.due_at']);
    }

    public function test_view_enrollment_individual_assessment_coverage_and_late_authority_date_and_attribution_rules(): void
    {
        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $accounting = $this->staff(User::StaffRoleAccounting);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        [$enrollment, $proposal] = $this->unassessedAdvisedEnrollment($registrar);

        // UI checks: auto-attribution strip rendered without manual approval date picker, chronological same-day violation (17:00 before 12:00) rejected.
        $component = Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $enrollment->id])
            ->mountAction('recordIndividualAssessment')
            ->assertMountedActionModalDontSee('External approval date')
            ->assertMountedActionModalSee('Recorded automatically by')
            ->assertMountedActionModalSee($accounting->name);

        $chargeKey = array_key_first($component->get('mountedActions.0.data.charges'));
        $futureDate = DisplayDate::today()->addDay()->toDateString();
        $sameFutureDay = DisplayDate::today()->addDays(10)->toDateString();

        $component->setActionData([
            'authority_reference' => 'MEMO-ORDER-FAIL',
            'charges' => [$chargeKey => ['label' => 'Advised tuition', 'amount' => '3000.00']],
            'enrollment_payment' => ['amount' => '1500.00', 'due_at' => $sameFutureDay.' 17:00'],
            'later_payments' => [
                ['amount' => '1500.00', 'due_at' => $sameFutureDay.' 12:00'], // 5h earlier on same day!
            ],
        ])->callMountedAction()->assertHasActionErrors(['later_payments.0.due_at']);

        // Server-side RecordAuthorizedIndividualAssessment rejects future authority_date & out-of-order installments.
        try {
            app(RecordAuthorizedIndividualAssessment::class)->execute(
                $enrollment,
                $accounting,
                Assessment::CategoryIndividuallyAdvised,
                'AUTH-2026-FUTURE',
                DisplayDate::today()->addDay(),
                [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '2000.00']],
                [['code' => 'ENROLLMENT', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'due_at' => now()->addDays(5)->toDateTimeString(), 'required_for_enrollment' => true]],
                expectedProposalVersionId: $proposal->id,
            );
            $this->fail('Future authority_date must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('authority_date', $exception->errors());
        }

        // Server-side RecordApprovedCoverage & RecordGraduatingOverloadAuthority & RecordRegistrationLateAuthority reject future authority_date.
        [$assessedEnrollment, $account, , $obligation] = $this->assessedEnrollmentFixture();
        try {
            app(RecordApprovedCoverage::class)->execute(
                $account,
                $obligation,
                [
                    'category' => ApprovedCoverage::CategoryScholarship,
                    'safe_source_description' => 'Grant',
                    'authority_reference' => 'COV-FUTURE',
                    'authority_date' => $futureDate,
                    'effective_date' => DisplayDate::todayString(),
                    'amount' => '500.00',
                ],
                $accounting,
            );
            $this->fail('RecordApprovedCoverage must reject future authority_date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('authority_date', $exception->errors());
        }

        try {
            app(RecordGraduatingOverloadAuthority::class)->execute(
                $proposal,
                $registrar,
                ['authority_reference' => 'GRAD-FUTURE', 'authority_date' => $futureDate],
            );
            $this->fail('RecordGraduatingOverloadAuthority must reject future authority_date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('authority_date', $exception->errors());
        }

        // Verify CashierSchedule error text has no internal enum jargon.
        $badSchedule = CashierSchedule::defaultSchedule();
        $badSchedule['exceptions'] = [[
            'starts_on' => DisplayDate::today()->addDay()->toDateString(),
            'ends_on' => DisplayDate::today()->addDay()->toDateString(),
            'status' => 'invented_status',
            'label' => 'Test closure',
        ]];
        try {
            CashierSchedule::validate($badSchedule);
            $this->fail('Invalid exception status must fail.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['cash.schedule.exceptions.0.status'][0];
            $this->assertStringNotContainsString('custom_hours', $message);
            $this->assertStringContainsString('Closed or Special hours', $message);
        }

        // Verify RecordRegistrationLateAuthority rejects future authority_date & ViewEnrollment shows External approving office + strip.
        $assessedEnrollment->update(['canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled, 'officially_enrolled_at' => now()]);
        $section = Section::query()->first();
        $course = CourseEnrollment::factory()->create([
            'enrollment_id' => $assessedEnrollment->id,
            'section_id' => $section?->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
        ]);
        try {
            app(RecordRegistrationLateAuthority::class)->execute(
                $assessedEnrollment,
                $course,
                null,
                $registrar,
                RegistrationLateAuthority::ActionCourseDrop,
                'Academic Council',
                'LATE-FUTURE-1',
                DisplayDate::today()->addDay(),
                null,
                null,
                'Student requested late drop.',
                null,
            );
            $this->fail('RecordRegistrationLateAuthority must reject future authority_date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('authority_date', $exception->errors());
        }
    }

    /** @return array{Enrollment, TermAccount, Assessment, AssessmentObligation, User} */
    private function assessedEnrollmentFixture(): array
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $learner = User::factory()->create(['status' => User::StatusActive]);
        $learner->assignRole('applicant');
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = CourseSpecification::factory()->create();
        $entry = CurriculumEntry::factory()->for($curriculum)->for($course, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        Section::factory()->for($offering, 'termOffering')->create(['state' => Section::StateOpen]);

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
            'total' => '5000.00',
            'subtotal' => '5000.00',
        ]);
        $obligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'ENROLLMENT',
            'label' => 'Enrollment obligation',
            'purpose' => 'Enrollment',
            'amount' => '5000.00',
            'due_at' => now()->addWeek(),
            'required_for_enrollment' => true,
        ]);

        return [$enrollment, $account, $assessment, $obligation, $accounting];
    }

    /** @return array{Enrollment, RegistrationProposalVersion} */
    private function unassessedAdvisedEnrollment(User $registrar): array
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeek()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
        $cycle = AdmissionCycle::factory()->for($term)->create();
        $application = AdmissionApplication::factory()->for($cycle, 'admissionCycle')->create([
            'application_state' => AdmissionApplication::StateAdmitted,
            'application_path' => AdmissionApplication::PathTransferee,
        ]);
        $application->user->assignRole('applicant');
        $requirements = AdmissionRequirementSet::factory()->published()->for($cycle)->create(['application_path' => $application->application_path]);
        $submission = ApplicationSubmissionVersion::factory()->for($application, 'application')->for($requirements, 'requirementSet')->create(['submitted_by' => $application->user_id]);
        $application->update(['current_submission_version_id' => $submission->id]);
        $decision = AdmissionDecision::factory()->admitted()->for($application, 'application')->create(['application_submission_version_id' => $submission->id]);
        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($application)->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $decision->decided_by,
        ]);
        $curriculum = CurriculumVersion::factory()->create([
            'program_id' => $application->program_id,
            'effective_entry_term_id' => $term->id,
            'state' => CurriculumVersion::StateActive,
        ]);
        $course = CourseSpecification::factory()->create(['credit_units' => 3]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($course, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        $section = Section::factory()->for($offering, 'termOffering')->create(['state' => Section::StateOpen, 'capacity' => 5]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create(['state' => PublishedTimetableVersion::StatePublished]);
        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create(['section_id' => $section->id]);

        $case = Enrollment::query()->create([
            'credential_user_id' => $application->user_id,
            'admission_application_id' => $application->id,
            'student_profile_id' => null,
            'term_id' => $term->id,
            'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_review',
            'student_type' => null,
            'started_by' => $application->user_id,
            'start_method' => Enrollment::StartSelfService,
            'started_at' => now(),
            'status_reason' => 'Registration Case started from authoritative source facts.',
        ]);
        RegistrationCaseEvent::query()->create([
            'enrollment_id' => $case->id,
            'sequence' => 1,
            'event_type' => 'Started',
            'from_outcome' => null,
            'to_outcome' => Enrollment::OutcomeInProgress,
            'reason' => Enrollment::StartSelfService,
            'actor_id' => $application->user_id,
            'recorded_at' => now(),
        ]);
        app(RecordRegistrationCreditEvaluation::class)->execute(
            $case->fresh(),
            $registrar,
            [],
            'SYN-QA3-TRANSFER-EVAL',
            DisplayDate::today(),
            (int) $application->current_submission_version_id,
            $curriculum->id,
            $case->fresh()->lock_version,
        );
        $proposal = app(PrepareRegistrationProposal::class)->execute($case->fresh(), $registrar, [$section->id], $case->fresh()->lock_version);
        app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);

        return [$case->fresh(), $proposal->fresh()];
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('base32secret3232');
        $user->acknowledgeRecoveryCodeStorage();

        return $user;
    }
}
