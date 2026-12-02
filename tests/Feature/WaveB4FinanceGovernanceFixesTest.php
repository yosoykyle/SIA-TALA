<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Finance\CanonicalFinanceOutputPresenter;
use App\Actions\Finance\CreateContextualFinanceExport;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\CreateSuccessorFeePlan;
use App\Actions\Finance\PaymentAllocationService;
use App\Actions\Finance\PaymentStatusResolver;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\RevalidateAssessmentEffects;
use App\Actions\Finance\ReverseApprovedCoverage;
use App\Actions\Finance\ReversePaymentPosting;
use App\Actions\Finance\UpdateFeePlanDraft;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Actions\StudentLifecycle\LifecycleFinanceAction;
use App\Actions\StudentLifecycle\RecordLifecycleAccountingReview;
use App\Actions\SystemAdministration\GovernanceEvidenceProjection;
use App\Actions\SystemAdministration\SystemHealthPresenter;
use App\Filament\Pages\GovernanceAudit;
use App\Filament\Resources\FeePlans\Pages\ViewFeePlan;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\AssessmentObligation;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\FinanceExport;
use App\Models\GradeRoster;
use App\Models\GradeRosterVersion;
use App\Models\OfficialOutputRestriction;
use App\Models\OutputAccessLog;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEvidenceVersion;
use App\Models\PaymentScheduleRow;
use App\Models\Program;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WaveB4FinanceGovernanceFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());

        Mail::fake();

        foreach ([
            'applicant',
            'student',
            User::StaffRoleAccounting,
            User::StaffRoleRegistrar,
            User::StaffRoleFaculty,
            User::StaffRoleSystemSuperAdmin,
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    #[Test]
    public function payment_status_resolver_status_color_handles_installment_and_fallback_without_fatal_error(): void
    {
        $this->assertSame('success', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusFullPaid));
        $this->assertSame('info', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusInstallment));
        $this->assertSame('warning', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusUnpaid));
        $this->assertSame('warning', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusPaymentUnderReview));
        $this->assertSame('warning', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusPartiallyPaid));
        $this->assertSame('danger', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusPaymentRejected));
        $this->assertSame('gray', PaymentStatusResolver::statusColor(PaymentStatusResolver::StatusNoAssessment));
        $this->assertSame('gray', PaymentStatusResolver::statusColor('UnexpectedStatus'));
    }

    #[Test]
    public function canonical_finance_output_presenter_resolves_applicant_program_and_legacy_null_obligation_allocations(): void
    {
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $applicant = $this->userWithRoles(['applicant']);
        $program = Program::factory()->create(['code' => 'BSIT-PRE']);
        $term = Term::factory()->create();

        $application = AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'program_id' => $program->id,
            'term_id' => $term->id,
        ]);
        $enrollment = Enrollment::factory()->create([
            'credential_user_id' => $applicant->id,
            'student_profile_id' => null,
            'admission_application_id' => $application->id,
            'term_id' => $term->id,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $applicant->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
            'total' => '2500.00',
            'subtotal' => '2500.00',
        ]);
        $line = AssessmentLine::query()->create([
            'assessment_id' => $assessment->id,
            'source_line_key' => 'TUITION-LEGACY',
            'description_snapshot' => 'Legacy Tuition Line',
            'quantity' => '1.0000',
            'rate' => '2500.00',
            'amount' => '2500.00',
            'line_type' => 'fixed',
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'amount' => '2500.00',
            'due_at' => now()->addDays(7),
            'required_for_enrollment' => true,
        ]);

        $payment = Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => null,
            'term_id' => $term->id,
            'amount' => '2500.00',
            'state' => Payment::StatePosted,
            'evidence_status' => 'verified',
        ]);
        $scheduleRow = PaymentScheduleRow::query()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'category' => PaymentScheduleRow::CategoryDownpayment,
            'due_date' => now()->toDateString(),
            'amount' => '1000.00',
            'state' => PaymentScheduleRow::StateDue,
        ]);
        PaymentAllocation::factory()->create([
            'payment_id' => $payment->id,
            'sequence' => 1,
            'assessment_obligation_id' => null,
            'assessment_line_id' => $line->id,
            'amount' => '1500.00',
        ]);
        PaymentAllocation::factory()->create([
            'payment_id' => $payment->id,
            'sequence' => 2,
            'assessment_obligation_id' => null,
            'assessment_line_id' => null,
            'payment_schedule_row_id' => $scheduleRow->id,
            'prior_balance_ledger_entry_id' => null,
            'amount' => '1000.00',
        ]);

        $presenter = app(CanonicalFinanceOutputPresenter::class);
        $statement = $presenter->statement($assessment, $accounting);
        $acknowledgement = $presenter->acknowledgement($payment, $accounting);

        $this->assertSame('BSIT-PRE', $statement['program']);
        $this->assertSame([
            ['target' => 'Legacy Tuition Line', 'amount' => '1500.00'],
            ['target' => 'Downpayment', 'amount' => '1000.00'],
        ], $acknowledgement['allocations']);

        $enrollment->update(['admission_application_id' => null]);
        $this->assertSame('Not assigned', $presenter->statement($assessment->fresh(), $accounting)['program']);
    }

    #[Test]
    public function payment_allocation_service_ignores_superseded_coverages_in_fallback_queries(): void
    {
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $student = $this->userWithRoles(['student']);
        $term = Term::factory()->create();
        $profile = StudentProfile::factory()->for($student)->create();

        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $student->id,
        ]);
        // Attach TermAccount to a separate enrollment so PaymentAllocationService exercises the non-TermAccount AssessmentObligation fallback.
        $separateEnrollment = Enrollment::factory()->for($term)->create();
        $orphanAccount = TermAccount::factory()->create([
            'enrollment_id' => $separateEnrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $orphanAccount->id,
            'state' => Assessment::StateActive,
            'total' => '1000.00',
            'subtotal' => '1000.00',
        ]);
        $obligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'label' => 'Enrollment fee',
            'amount' => '1000.00',
            'required_for_enrollment' => true,
        ]);

        $superseded = ApprovedCoverage::factory()->create([
            'term_account_id' => $orphanAccount->id,
            'assessment_obligation_id' => $obligation->id,
            'state' => ApprovedCoverage::StateSuperseded,
            'amount' => '600.00',
            'approved_by' => $accounting->id,
            'reversed_at' => null,
        ]);
        ApprovedCoverage::factory()->create([
            'term_account_id' => $orphanAccount->id,
            'assessment_obligation_id' => $obligation->id,
            'supersedes_coverage_id' => $superseded->id,
            'state' => ApprovedCoverage::StateApplied,
            'amount' => '400.00',
            'approved_by' => $accounting->id,
            'reversed_at' => null,
        ]);

        $targets = app(PaymentAllocationService::class)->preview($enrollment, '600.00');

        $this->assertCount(1, $targets);
        $this->assertSame($obligation->id, $targets[0]['target_id']);
        $this->assertSame('600.00', $targets[0]['amount']);
    }

    #[Test]
    public function zero_charge_variable_fee_plan_exposes_and_enforces_zero_enrollment_authority_consistently(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $program = Program::factory()->create(['is_active' => true]);
        $term = Term::factory()->create(['state' => Term::StateActive]);

        $plan = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [
                [
                    'code' => 'TUITION',
                    'label' => 'Tuition Fee',
                    'calculation_type' => FeePlanCharge::CalculationPerUnit,
                    'amount' => '0.00',
                ],
                [
                    'code' => 'MISC',
                    'label' => 'Miscellaneous Fee',
                    'calculation_type' => FeePlanCharge::CalculationFixed,
                    'amount' => '0.00',
                ],
            ],
            $accounting,
            [
                [
                    'code' => 'ENROLLMENT',
                    'label' => 'Enrollment installment (100%)',
                    'purpose' => 'Enrollment',
                    'allocation_mode' => FeePlanObligation::AllocationPercentage,
                    'percentage' => '100.00',
                    'due_at' => now()->addDays(7)->toDateTimeString(),
                    'required_for_enrollment' => true,
                ],
            ],
        );

        $this->assertTrue(app(PublishFeePlan::class)->requiresZeroEnrollmentAuthority($plan));

        $component = Livewire::actingAs($accounting)
            ->test(ViewFeePlan::class, ['record' => $plan->id])
            ->mountAction('publish')
            ->assertMountedActionModalSee('Approval memo or reference for zero enrollment payment')
            ->callMountedAction()
            ->assertHasActionErrors(['no_payment_required_authority_reference' => 'required']);

        $this->assertSame(FeePlan::StateDraft, $plan->fresh()->state);

        $component
            ->setActionData(['no_payment_required_authority_reference' => 'MEMO-ZERO-VAR-2026'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $published = $plan->fresh();
        $this->assertSame(FeePlan::StatePublished, $published->state);
        $this->assertSame('MEMO-ZERO-VAR-2026', $published->no_payment_required_authority_reference);
    }

    #[Test]
    public function update_fee_plan_draft_and_publish_fee_plan_enforce_term_window_and_future_due_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Manila'));
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $program = Program::factory()->create(['is_active' => true]);
        $ay = AcademicYear::factory()->create([
            'starts_on' => '2026-08-01',
            'ends_on' => '2027-05-31',
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($ay)->create([
            'starts_on' => '2026-08-15',
            'ends_on' => '2026-12-20',
            'state' => Term::StateActive,
        ]);

        $draft = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '5000.00']],
            $accounting,
            [
                ['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'due_at' => '2026-10-20 09:00:00', 'required_for_enrollment' => true],
                ['code' => 'PAY-2', 'label' => 'Midterm', 'purpose' => 'TermPayment', 'amount' => '3000.00', 'due_at' => '2026-11-20 09:00:00', 'required_for_enrollment' => false],
            ],
        );

        // UpdateFeePlanDraft rejects past due_at on initial draft.
        try {
            app(UpdateFeePlanDraft::class)->execute(
                $draft,
                [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '5000.00']],
                [
                    ['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'due_at' => '2026-10-10 09:00:00', 'required_for_enrollment' => true],
                    ['code' => 'PAY-2', 'label' => 'Midterm', 'purpose' => 'TermPayment', 'amount' => '3000.00', 'due_at' => '2026-11-20 09:00:00', 'required_for_enrollment' => false],
                ],
                $accounting,
            );
            $this->fail('UpdateFeePlanDraft must reject past due_at.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('cannot be in the past', $exception->errors()['obligations'][0]);
        }

        // UpdateFeePlanDraft rejects out-of-window due_at.
        try {
            app(UpdateFeePlanDraft::class)->execute(
                $draft,
                [['code' => 'TUIT', 'label' => 'Tuition', 'amount' => '5000.00']],
                [
                    ['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'due_at' => '2026-10-20 09:00:00', 'required_for_enrollment' => true],
                    ['code' => 'PAY-2', 'label' => 'Midterm', 'purpose' => 'TermPayment', 'amount' => '3000.00', 'due_at' => '2027-07-01 09:00:00', 'required_for_enrollment' => false],
                ],
                $accounting,
            );
            $this->fail('UpdateFeePlanDraft must reject out-of-window due_at.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('parent term/academic year window', $exception->errors()['obligations'][0]);
        }

        // PublishFeePlan rejects a draft whose obligation due_at moved into the past or outside the term window.
        $draft->obligations()->where('code', 'PAY-1')->firstOrFail()->update(['due_at' => '2026-10-10 09:00:00']);
        $this->assertStringContainsString('cannot be in the past', (string) app(PublishFeePlan::class)->readiness($draft->fresh()));
        try {
            app(PublishFeePlan::class)->execute($draft->fresh(), $accounting);
            $this->fail('PublishFeePlan must reject past due_at on non-successor draft.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('cannot be in the past', $exception->errors()['obligations'][0]);
        }

        $draft->obligations()->where('code', 'PAY-1')->firstOrFail()->update(['due_at' => '2026-10-20 09:00:00']);
        $draft->obligations()->where('code', 'PAY-2')->firstOrFail()->update(['due_at' => '2027-07-01 09:00:00']);
        try {
            app(PublishFeePlan::class)->execute($draft->fresh(), $accounting);
            $this->fail('PublishFeePlan must reject out-of-window due_at.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('parent term/academic year window', $exception->errors()['obligations'][0]);
        }

        $draft->obligations()->where('code', 'PAY-2')->firstOrFail()->update(['due_at' => '2026-11-20 09:00:00']);
        $published = app(PublishFeePlan::class)->execute($draft->fresh(), $accounting);

        // Travel forward past PAY-1 due date and create a mid-term successor draft: unchanged past PAY-1 may be saved and published.
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00:00', 'Asia/Manila'));
        $successor = app(CreateSuccessorFeePlan::class)->execute($published, $accounting);
        $updatedSuccessor = app(UpdateFeePlanDraft::class)->execute(
            $successor,
            [['code' => 'TUIT', 'label' => 'Tuition Revised', 'amount' => '5000.00']],
            [
                ['code' => 'PAY-1', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '2000.00', 'due_at' => '2026-10-20 09:00:00', 'required_for_enrollment' => true],
                ['code' => 'PAY-2', 'label' => 'Midterm', 'purpose' => 'TermPayment', 'amount' => '3000.00', 'due_at' => '2026-12-01 09:00:00', 'required_for_enrollment' => false],
            ],
            $accounting,
        );
        $publishedSuccessor = app(PublishFeePlan::class)->execute($updatedSuccessor, $accounting);

        $this->assertSame(FeePlan::StatePublished, $publishedSuccessor->state);
        $this->assertSame(FeePlan::StateSuperseded, $published->fresh()->state);
    }

    #[Test]
    public function governance_evidence_projection_attributes_reviewed_payment_evidence_and_released_rosters_to_staff_actors(): void
    {
        $student = $this->userWithRoles(['student']);
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $faculty = $this->userWithRoles([User::StaffRoleFaculty]);
        $registrar = $this->userWithRoles([User::StaffRoleRegistrar]);

        $account = TermAccount::factory()->create(['credential_user_id' => $student->id]);
        $submittedEvidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'version' => 1,
            'state' => PaymentEvidenceVersion::StateSubmitted,
            'submitted_by' => $student->id,
            'reviewed_by' => null,
        ]);
        $verifiedEvidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'version' => 2,
            'state' => PaymentEvidenceVersion::StateVerified,
            'submitted_by' => $student->id,
            'reviewed_by' => $accounting->id,
            'reviewed_at' => now(),
        ]);
        $rejectedEvidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'version' => 3,
            'state' => PaymentEvidenceVersion::StateRejected,
            'submitted_by' => $student->id,
            'reviewed_by' => $accounting->id,
            'reviewed_at' => now(),
        ]);

        $roster = GradeRoster::factory()->create(['submitted_by' => $faculty->id, 'faculty_user_id' => $faculty->id]);
        $assignment = ClassOfferingTeachingAssignment::query()->create([
            'term_offering_id' => $roster->term_offering_id,
            'section_id' => $roster->section_id,
            'faculty_user_id' => $faculty->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
            'authority_reference' => 'ASSIGN-TEST-01',
            'assigned_by' => $registrar->id,
            'effective_at' => now()->subDay(),
        ]);
        $submittedVersion = GradeRosterVersion::query()->create([
            'grade_roster_id' => $roster->id,
            'version_number' => 1,
            'teaching_assignment_id' => $assignment->id,
            'membership_signature' => str_repeat('a', 64),
            'state' => GradeRosterVersion::StateSubmitted,
            'submitted_by' => $faculty->id,
            'submitted_at' => now()->subMinute(),
        ]);
        $releasedVersion = GradeRosterVersion::query()->create([
            'grade_roster_id' => $roster->id,
            'version_number' => 2,
            'teaching_assignment_id' => $assignment->id,
            'membership_signature' => str_repeat('b', 64),
            'state' => GradeRosterVersion::StateReleased,
            'submitted_by' => $faculty->id,
            'submitted_at' => now()->subMinute(),
            'reviewed_by' => $registrar->id,
            'reviewed_at' => now(),
            'released_by' => $registrar->id,
            'released_at' => now(),
        ]);

        $projection = app(GovernanceEvidenceProjection::class);

        $submittedEvRow = $projection->find(GovernanceEvidenceProjection::InstitutionalChanges, "payment_evidence:{$submittedEvidence->id}");
        $verifiedEvRow = $projection->find(GovernanceEvidenceProjection::InstitutionalChanges, "payment_evidence:{$verifiedEvidence->id}");
        $rejectedEvRow = $projection->find(GovernanceEvidenceProjection::InstitutionalChanges, "payment_evidence:{$rejectedEvidence->id}");

        $this->assertSame($student->id, $submittedEvRow['actor_id']);
        $this->assertSame($accounting->id, $verifiedEvRow['actor_id']);
        $this->assertSame('Accounting', $verifiedEvRow['actor_role_display']);
        $this->assertSame($accounting->id, $rejectedEvRow['actor_id']);
        $this->assertSame('Accounting', $rejectedEvRow['actor_role_display']);

        $submittedRosterRow = $projection->find(GovernanceEvidenceProjection::InstitutionalChanges, "grade_roster:{$submittedVersion->id}");
        $releasedRosterRow = $projection->find(GovernanceEvidenceProjection::InstitutionalChanges, "grade_roster:{$releasedVersion->id}");

        $this->assertSame($faculty->id, $submittedRosterRow['actor_id']);
        $this->assertSame($registrar->id, $releasedRosterRow['actor_id']);
        $this->assertSame('Registrar', $releasedRosterRow['actor_role_display']);
    }

    #[Test]
    public function governance_audit_csv_export_includes_utf8_bom_and_crlf_endings(): void
    {
        $admin = $this->userWithRoles([User::StaffRoleSystemSuperAdmin]);
        DB::table('activity_log')->insert([
            'log_name' => 'default',
            'description' => 'audit csv format check',
            'event' => 'updated',
            'subject_type' => User::class,
            'subject_id' => $admin->id,
            'causer_type' => User::class,
            'causer_id' => $admin->id,
            'properties' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $response = Livewire::test(GovernanceAudit::class)->instance()->exportCsv();
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("\r\n", $csv);
        $withoutCrLf = str_replace("\r\n", '', $csv);
        $this->assertStringNotContainsString("\n", $withoutCrLf);
        $this->assertStringNotContainsString("\r", $withoutCrLf);
    }

    #[Test]
    public function contextual_finance_exports_and_downloads_record_output_access_logs_visible_in_governance_audit(): void
    {
        Storage::fake('local');
        $accounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $otherAccounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $student = $this->userWithRoles(['student']);
        $profile = StudentProfile::factory()->for($student)->create(['student_number' => 'SIA-2026-9901']);
        $term = Term::factory()->create();
        $enrollment = Enrollment::factory()->for($profile)->for($term)->create(['credential_user_id' => $student->id]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
            'total' => '5000.00',
            'subtotal' => '5000.00',
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'amount' => '5000.00',
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);
        Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'amount' => '5000.00',
            'state' => Payment::StatePosted,
            'evidence_status' => 'verified',
            'verified_at' => now(),
        ]);

        $exporter = app(CreateContextualFinanceExport::class);
        $statusExport = $exporter->createAccountStatus(
            $accounting,
            CreateContextualFinanceExport::AccountStatusPurpose,
            new Collection([$enrollment]),
            ['active_tab' => 'accounts'],
        );
        $noRowsExport = $exporter->createAccountStatus(
            $accounting,
            CreateContextualFinanceExport::AccountStatusPurpose,
            new Collection,
            ['active_tab' => 'accounts'],
        );
        $paymentsExport = $exporter->createVerifiedPayments(
            $accounting,
            $account,
            CreateContextualFinanceExport::VerifiedPaymentsPurpose,
            [],
        );

        $this->actingAs($accounting)
            ->get(route('finance.exports.download', $paymentsExport))
            ->assertOk();

        $this->actingAs($otherAccounting)
            ->get(route('finance.exports.download', $paymentsExport))
            ->assertForbidden();

        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => CreateContextualFinanceExport::OutputTypeAccountStatus,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $statusExport->id,
            'actor_user_id' => $accounting->id,
            'action' => 'generate',
            'status' => 'generated',
            'row_count' => 1,
        ]);
        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => CreateContextualFinanceExport::OutputTypeAccountStatus,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $noRowsExport->id,
            'actor_user_id' => $accounting->id,
            'action' => 'generate',
            'status' => 'no_rows',
            'row_count' => 0,
        ]);
        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => CreateContextualFinanceExport::OutputTypeVerifiedPayments,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $paymentsExport->id,
            'student_profile_id' => $profile->id,
            'actor_user_id' => $accounting->id,
            'action' => 'download',
            'status' => 'generated',
        ]);
        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => CreateContextualFinanceExport::OutputTypeVerifiedPayments,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $paymentsExport->id,
            'actor_user_id' => $otherAccounting->id,
            'action' => 'download',
            'status' => 'denied',
        ]);

        $downloadLog = OutputAccessLog::query()
            ->where('source_record_type', FinanceExport::class)
            ->where('source_record_id', $paymentsExport->id)
            ->where('action', 'download')
            ->where('status', 'generated')
            ->sole();

        $projected = app(GovernanceEvidenceProjection::class)->find(
            GovernanceEvidenceProjection::OutputAccess,
            "output:{$downloadLog->id}",
        );
        $this->assertNotNull($projected);
        $this->assertSame('Output access', $projected['source']);
        $this->assertSame('Recorded', $projected['status']);
    }

    #[Test]
    public function system_health_presenter_redacts_database_name_and_storage_root_path(): void
    {
        $capture = app(SystemHealthPresenter::class)->capture();
        $technicalDetails = (string) ($capture['local_rows']['app_database']['technical_details'] ?? '');
        $databaseName = (string) DB::connection()->getDatabaseName();
        $storageRoot = Storage::disk('local')->path('');

        $this->assertStringContainsString('DB driver:', $technicalDetails);
        $this->assertStringContainsString('DB connection:', $technicalDetails);
        $this->assertStringContainsString('Private storage disk: local', $technicalDetails);
        $this->assertStringNotContainsString('Private storage root:', $technicalDetails);
        $this->assertStringNotContainsString($storageRoot, $technicalDetails);
        if ($databaseName !== '') {
            $this->assertStringNotContainsString($databaseName, $technicalDetails);
        }
    }

    #[Test]
    public function separation_of_duties_blocks_self_dealing_across_remaining_clinic_6_actions(): void
    {
        $dualAccounting = $this->userWithRoles(['student', User::StaffRoleAccounting]);
        $independentAccounting = $this->userWithRoles([User::StaffRoleAccounting]);
        $registrar = $this->userWithRoles([User::StaffRoleRegistrar]);

        $program = Program::factory()->create();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $profile = StudentProfile::factory()->for($dualAccounting)->for($program)->create();
        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $dualAccounting->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $dualAccounting->id,
            'term_id' => $term->id,
        ]);

        // Assessment v1 with payment + coverage, superseded by v2 for revalidation test.
        $oldAssessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'version' => 1,
            'state' => Assessment::StateSuperseded,
            'total' => '2000.00',
            'subtotal' => '2000.00',
        ]);
        $oldObligation = AssessmentObligation::factory()->create([
            'assessment_id' => $oldAssessment->id,
            'sequence' => 1,
            'amount' => '2000.00',
            'due_at' => now()->subDays(2),
            'required_for_enrollment' => true,
        ]);
        $activeAssessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'version' => 2,
            'state' => Assessment::StateActive,
            'total' => '2000.00',
            'subtotal' => '2000.00',
        ]);
        $activeObligation = AssessmentObligation::factory()->create([
            'assessment_id' => $activeAssessment->id,
            'sequence' => 1,
            'amount' => '2000.00',
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);

        $payment = Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'amount' => '500.00',
            'state' => Payment::StatePosted,
            'evidence_status' => 'verified',
            'paid_at' => now()->subDays(2),
            'verified_by' => $independentAccounting->id,
            'verified_at' => now()->subDays(2),
        ]);
        PaymentAllocation::factory()->create([
            'payment_id' => $payment->id,
            'assessment_obligation_id' => $oldObligation->id,
            'sequence' => 1,
            'amount' => '500.00',
        ]);
        $coverage = ApprovedCoverage::factory()->create([
            'term_account_id' => $account->id,
            'assessment_obligation_id' => $oldObligation->id,
            'state' => ApprovedCoverage::StateApplied,
            'amount' => '500.00',
            'approved_by' => $independentAccounting->id,
        ]);

        $restriction = OfficialOutputRestriction::factory()->create([
            'student_profile_id' => $profile->id,
            'output_type' => OfficialOutputRestriction::OutputTor,
            'recorded_by' => $independentAccounting->id,
        ]);

        $lifecycleChange = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'type' => StudentLifecycleChange::TypeSubjectDrop,
            'state' => StudentLifecycleChange::StateApplied,
            'recorded_by' => $registrar->id,
        ]);
        $reviewRoot = app(LifecycleFinanceAction::class)->execute($lifecycleChange, $registrar);
        $this->assertNotNull($reviewRoot);
        $reviews = app(LifecycleAccountingReview::class);
        $reviewedSnapshot = $reviews->snapshot($enrollment, $reviewRoot->id);

        // Dual-role Accounting+Student is blocked across all 5 Clinic 6 actions on own records.
        $this->assertBlocksSelf(fn () => app(ReversePaymentPosting::class)->execute(
            $payment,
            $dualAccounting,
            'AUTH-REV-SELF',
            'Self reversal attempt',
            'EXT-REV-SELF',
            '500.00',
            now()->subMinute(),
        ));
        $this->assertBlocksSelf(fn () => app(ReverseApprovedCoverage::class)->execute(
            $coverage,
            $dualAccounting,
            'AUTH-COV-SELF',
            'Self coverage reversal attempt',
        ));
        $this->assertBlocksSelf(fn () => app(RevalidateAssessmentEffects::class)->execute(
            $activeAssessment,
            $dualAccounting,
            [$oldObligation->id => $activeObligation->id],
            'AUTH-REVAL-SELF',
        ));
        $this->assertBlocksSelf(fn () => app(OfficialOutputRestrictionService::class)->record(
            $profile,
            $dualAccounting,
            'Self TOR hold attempt',
        ));
        $this->assertBlocksSelf(fn () => app(OfficialOutputRestrictionService::class)->resolve(
            $restriction,
            $dualAccounting,
            'Self TOR hold lift attempt',
        ));
        $this->assertBlocksSelf(fn () => app(RecordLifecycleAccountingReview::class)->execute(
            $enrollment,
            $dualAccounting,
            $reviewedSnapshot,
            ['outcome' => LifecycleAccountingReview::NoAccountChange, 'reason' => 'Self lifecycle review attempt'],
        ));

        // Independent Accounting staff succeeds across all 5 Clinic 6 actions.
        $revalidated = app(RevalidateAssessmentEffects::class)->execute(
            $activeAssessment,
            $independentAccounting,
            [$oldObligation->id => $activeObligation->id],
            'AUTH-REVAL-IND',
        );
        $this->assertSame($independentAccounting->id, $revalidated->recorded_by);

        $reversedCoverage = app(ReverseApprovedCoverage::class)->execute(
            $coverage->fresh(),
            $independentAccounting,
            'AUTH-COV-IND',
            'Independent reversal',
        );
        $this->assertSame(ApprovedCoverage::StateReversed, $reversedCoverage->state);

        $reversedPayment = app(ReversePaymentPosting::class)->execute(
            $payment->fresh(),
            $independentAccounting,
            'AUTH-REV-IND',
            'Independent payment reversal',
            'EXT-REV-IND',
            '500.00',
            now()->subMinute(),
        );
        $this->assertSame(Payment::StateReversal, $reversedPayment->state);

        $resolvedRestriction = app(OfficialOutputRestrictionService::class)->resolve(
            $restriction->fresh(),
            $independentAccounting,
            'Cleared by independent accountant',
        );
        $this->assertNotNull($resolvedRestriction->resolved_at);

        $newRestriction = app(OfficialOutputRestrictionService::class)->record(
            $profile,
            $independentAccounting,
            'Unpaid balance hold',
        );
        $this->assertSame($independentAccounting->id, $newRestriction->recorded_by);

        $reviewResult = app(RecordLifecycleAccountingReview::class)->execute(
            $enrollment,
            $independentAccounting,
            $reviewedSnapshot,
            ['outcome' => LifecycleAccountingReview::NoAccountChange, 'reason' => 'Reviewed independently'],
        );
        $this->assertSame($independentAccounting->id, $reviewResult->user_id);
    }

    private function assertBlocksSelf(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected SeparationOfDuties AuthorizationException to block self-dealing.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(SeparationOfDuties::SelfActionMessage, $exception->getMessage());
        }
    }

    /** @param list<string> $roles */
    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($roles);

        if (array_intersect($roles, User::staffRoleNames()) !== []) {
            $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
            $user->saveAppAuthenticationRecoveryCodes(['wave-b4-recovery-code']);
        }

        return $user;
    }
}
