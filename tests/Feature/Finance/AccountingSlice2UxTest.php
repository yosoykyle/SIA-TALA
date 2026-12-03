<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CanonicalFinanceOutputPresenter;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\AssessmentObligation;
use App\Models\CorVersion;
use App\Models\CourseDropRecord;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\RegistrationProposalItem;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AccountingSlice2UxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::query()->firstOrCreate(['name' => User::StaffRoleAccounting, 'guard_name' => 'web']);
        Role::query()->firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    }

    public function test_applicant_initials_fallback_and_header_kpi_layout_render_cleanly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 19:03:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $learner = User::factory()->create(['name' => 'Kandy Tizon', 'status' => User::StatusActive]);
        $program = Program::factory()->create(['code' => 'BSIS', 'name' => 'BS Information Systems']);
        $ay = AcademicYear::factory()->create(['label' => 'AY 2026-2027']);
        $term = Term::factory()->for($ay)->create(['label' => 'First Semester']);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['name' => 'BSIS 2026']);
        $cycle = AdmissionCycle::factory()->for($term)->create();
        $application = AdmissionApplication::factory()->for($learner, 'user')->for($cycle, 'admissionCycle')->for($program)->create([
            'term_id' => $term->id,
            'first_name' => 'Kandy',
            'last_name' => 'Tizon',
        ]);
        $case = Enrollment::factory()->create([
            'student_profile_id' => null,
            'admission_application_id' => $application->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
        ]);

        $this->assertSame('KT', AccountingDisplay::learnerInitials($case));

        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'term_id' => $term->id,
            'credential_user_id' => $learner->id,
        ]);
        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $case->id,
            'curriculum_version_id' => $curriculum->id,
            'state' => RegistrationProposalVersion::StateIssued,
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id]);

        $assessment = Assessment::factory()->create([
            'term_account_id' => $account->id,
            'enrollment_id' => $case->id,
            'source_proposal_version_id' => $proposal->id,
            'state' => Assessment::StateActive,
            'subtotal' => '13000.00',
            'total' => '13000.00',
        ]);
        AssessmentLine::query()->create([
            'assessment_id' => $assessment->id,
            'source_line_key' => 'TUITION',
            'description_snapshot' => 'Tuition Fee',
            'quantity' => '1.0000',
            'rate' => '13000.00',
            'amount' => '13000.00',
            'line_type' => 'fixed',
        ]);
        $dueObligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'ENROLLMENT',
            'label' => 'Enrollment payment',
            'amount' => '3000.00',
            'due_at' => CarbonImmutable::parse('2026-12-03 17:00:00', 'Asia/Manila')->utc(),
            'required_for_enrollment' => true,
        ]);
        $payment = Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => null,
            'state' => Payment::StatePosted,
            'evidence_status' => 'verified',
            'channel' => 'gcash_manual',
            'method' => 'gcash_manual',
            'amount' => '1500.00',
            'verification_basis' => 'ManualConfirmation',
            'provider_reference' => 'PAY-1500',
            'verified_by' => $accounting->id,
            'paid_at' => now(),
            'verified_at' => now(),
        ]);
        PaymentAllocation::factory()->create([
            'payment_id' => $payment->id,
            'assessment_obligation_id' => $dueObligation->id,
            'assessment_line_id' => null,
            'amount' => '1500.00',
        ]);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'assessment_id' => $assessment->id,
            'submitted_by' => $learner->id,
            'state' => PaymentEvidenceVersion::StateRejected,
            'channel' => 'e_wallet',
            'claimed_amount' => '1500.00',
            'review_note' => 'Blurry reference number on receipt.',
            'reviewed_by' => $accounting->id,
            'reviewed_at' => now(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSeeHtml('tala-record-hero accounting-identity-card')
            ->assertDontSeeHtml('tala-record-identity--compact')
            ->assertSeeHtml('accounting-context-strip__grid')
            ->assertSeeHtml('tala-copy-reference')
            ->assertSeeInOrder(['Due now', 'PHP 1,500.00', 'Due Dec 3, 2026', 'Total assessed', 'PHP 13,000.00', 'Paid', 'PHP 1,500.00', 'Status'])
            ->assertSeeHtml('accounting-fee-plan-table-total')
            ->assertSeeHtml('accounting-details-grid')
            ->assertSeeHtml('accounting-review-note')
            ->assertSee('Blurry reference number on receipt.');
    }

    public function test_custom_assessment_uses_post_drop_cor_subjects_sorted_by_code_preserves_per_unit_metadata_and_editable_labels(): void
    {
        $accounting = $this->accountingUser();
        $learner = User::factory()->create(['name' => 'Drop Student', 'status' => User::StatusActive]);
        $learner->assignRole('student');
        $program = Program::factory()->create(['code' => 'BSIT', 'name' => 'BS Information Technology']);
        $ay = AcademicYear::factory()->create();
        $term = Term::factory()->for($ay)->create(['label' => 'First Semester']);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['name' => 'BSIT 2026']);
        $profile = StudentProfile::factory()->for($learner)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'student_number' => '2026-00421',
        ]);
        $case = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'officially_enrolled_at' => now(),
        ]);
        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $case->id,
            'curriculum_version_id' => $curriculum->id,
            'state' => RegistrationProposalVersion::StateConfirmed,
        ]);

        $courseZ = CourseSpecification::factory()->create(['title' => 'Systems Integration', 'credit_units' => 3.0]);
        $courseZ->course->update(['code' => 'IT202']);
        $courseA = CourseSpecification::factory()->create(['title' => 'Computing Fundamentals', 'credit_units' => 3.0]);
        $courseA->course->update(['code' => 'IT101']);
        $courseDropped = CourseSpecification::factory()->create(['title' => 'Dropped Elective', 'credit_units' => 5.0]);
        $courseDropped->course->update(['code' => 'IT999']);
        $entryZ = CurriculumEntry::factory()->for($curriculum, 'curriculumVersion')->for($courseZ)->create();
        $entryA = CurriculumEntry::factory()->for($curriculum, 'curriculumVersion')->for($courseA)->create();
        $entryD = CurriculumEntry::factory()->for($curriculum, 'curriculumVersion')->for($courseDropped)->create();
        $offeringZ = TermOffering::factory()->for($term)->for($entryZ)->create();
        $offeringA = TermOffering::factory()->for($term)->for($entryA)->create();
        $offeringD = TermOffering::factory()->for($term)->for($entryD)->create();
        $section = Section::factory()->for($offeringZ, 'termOffering')->create(['code' => 'BSIT-1A']);

        foreach ([[$offeringZ, $courseZ], [$offeringA, $courseA], [$offeringD, $courseDropped]] as $index => [$off, $spec]) {
            RegistrationProposalItem::factory()->create([
                'registration_proposal_version_id' => $proposal->id,
                'sequence' => $index + 1,
                'term_offering_id' => $off->id,
                'section_id' => $section->id,
                'course_code_snapshot' => $spec->course->code,
                'course_title_snapshot' => $spec->title,
                'units_snapshot' => $spec->credit_units,
            ]);
        }

        $ceZ = CourseEnrollment::factory()->create(['enrollment_id' => $case->id, 'term_offering_id' => $offeringZ->id, 'section_id' => $section->id, 'is_current' => true, 'status' => CourseEnrollment::StatusActive, 'units_snapshot' => 3.0]);
        $ceA = CourseEnrollment::factory()->create(['enrollment_id' => $case->id, 'term_offering_id' => $offeringA->id, 'section_id' => $section->id, 'is_current' => true, 'status' => CourseEnrollment::StatusActive, 'units_snapshot' => 3.0]);
        $ceDropped = CourseEnrollment::factory()->create(['enrollment_id' => $case->id, 'term_offering_id' => $offeringD->id, 'section_id' => $section->id, 'is_current' => false, 'status' => CourseEnrollment::StatusDropped, 'units_snapshot' => 5.0]);

        $drop = CourseDropRecord::query()->create([
            'enrollment_id' => $case->id,
            'course_enrollment_id' => $ceDropped->id,
            'recorded_by' => $accounting->id,
            'recorded_at' => now(),
            'reason' => 'Approved course drop',
            'authority_reference' => 'DROP-2026-01',
        ]);
        $cor = CorVersion::factory()->create([
            'enrollment_id' => $case->id,
            'registration_proposal_version_id' => $proposal->id,
            'snapshot' => [
                'program_id' => $program->id,
                'change' => ['type' => 'CourseDrop', 'record_id' => $drop->id],
                'courses' => [
                    ['course_enrollment_id' => $ceZ->id, 'course_code' => 'IT202', 'course_title' => 'Systems Integration', 'section_code' => 'BSIT-1A', 'units' => 3.0],
                    ['course_enrollment_id' => $ceA->id, 'course_code' => 'IT101', 'course_title' => 'Computing Fundamentals', 'section_code' => 'BSIT-1A', 'units' => 3.0],
                ],
            ],
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id, 'current_cor_version_id' => $cor->id]);

        $plan = FeePlan::factory()->create([
            'program_id' => $program->id,
            'term_id' => $term->id,
            'state' => FeePlan::StatePublished,
        ]);
        FeePlanCharge::query()->create([
            'fee_plan_id' => $plan->id,
            'sequence' => 1,
            'code' => 'TUITION',
            'label' => 'Tuition Fee',
            'calculation_type' => FeePlanCharge::CalculationPerUnit,
            'amount' => '800.00',
        ]);
        FeePlanObligation::query()->create([
            'fee_plan_id' => $plan->id,
            'sequence' => 1,
            'code' => 'ENROLLMENT',
            'label' => 'Enrollment payment',
            'purpose' => 'Enrollment',
            'allocation_mode' => FeePlanObligation::AllocationFixed,
            'amount' => '2000.00',
            'due_at' => now()->addDays(5),
            'required_for_enrollment' => true,
        ]);
        FeePlanObligation::query()->create([
            'fee_plan_id' => $plan->id,
            'sequence' => 2,
            'code' => 'MIDTERM',
            'label' => 'Midterm',
            'purpose' => 'TermPayment',
            'allocation_mode' => FeePlanObligation::AllocationBalance,
            'amount' => '0.00',
            'due_at' => now()->addDays(20),
            'required_for_enrollment' => false,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->mountAction('recordIndividualAssessment');

        $this->assertSame(6.0, (float) $component->get('mountedActions.0.data.tuition_units'));

        $component
            ->assertMountedActionModalSee('accounting-correction-subjects')
            ->assertMountedActionModalDontSee('External approval date')
            ->assertSeeInOrder(['IT101', 'IT202'])
            ->assertMountedActionModalDontSee('IT999');

        $component->callAction(TestAction::make('loadFromPublishedFeePlan')->schemaComponent(schema: 'mountedActionSchema0'));
        $chargeKey = array_key_first($component->get('mountedActions.0.data.charges'));
        $component->setActionData([
            'authority_reference' => null,
            'charges' => [
                $chargeKey => [
                    'label' => 'Tuition Fee (6 units @ PHP 800.00/unit)',
                    'amount' => '4800.00',
                    'quantity' => '6.0000',
                    'rate' => '800.00',
                    'line_type' => 'per_unit',
                ],
            ],
            'enrollment_payment' => ['amount' => '2000.00', 'due_at' => now()->addDays(5)->format('Y-m-d 17:00')],
            'later_payments' => [['label' => 'Midterm', 'amount' => '2800.00', 'due_at' => now()->addDays(20)->format('Y-m-d 17:00')]],
        ])->callMountedAction()->assertHasNoActionErrors();

        $assessment = Assessment::query()->where('enrollment_id', $case->id)->latest('id')->firstOrFail();
        $this->assertNull($assessment->authority_reference);
        $this->assertSame(DisplayDate::today()->toDateString(), $assessment->authority_date?->toDateString());
        $line = $assessment->lines()->sole();
        $this->assertSame('per_unit', $line->line_type);
        $this->assertSame('6.0000', $line->quantity);
        $this->assertSame('800.00', $line->rate);
        $this->assertSame(['Additional payment for this change', 'Midterm'], $assessment->obligations->pluck('label')->all());

        $this->actingAs($accounting)
            ->get(route('finance.statement', $assessment))
            ->assertOk()
            ->assertSeeHtml('finance-table-total');
    }

    public function test_payment_channel_options_remove_gcash_manual_while_preserving_display_and_acknowledgement_outputs(): void
    {
        $this->assertArrayNotHasKey('gcash_manual', Payment::manualConfirmationChannelOptions());
        $this->assertSame('GCash', AccountingDisplay::channelLabel('gcash_manual'));

        $accounting = $this->accountingUser();
        $student = User::factory()->create(['name' => 'Or Student', 'status' => User::StatusActive]);
        $student->assignRole('student');
        $program = Program::factory()->create(['code' => 'BSIT', 'name' => 'BS Information Technology']);
        $ay = AcademicYear::factory()->create();
        $term = Term::factory()->for($ay)->create(['label' => 'First Semester']);
        $curriculum = CurriculumVersion::factory()->for($program)->create();
        $profile = StudentProfile::factory()->for($student)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'student_number' => '2026-99100',
        ]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_id' => $term->id,
            'credential_user_id' => $student->id,
        ]);
        $payment = Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => $profile->id,
            'state' => Payment::StatePosted,
            'evidence_status' => 'verified',
            'method' => 'cash',
            'channel' => 'cash',
            'amount' => '1500.00',
            'or_number' => 'OR-2026-991',
            'verification_basis' => 'OnsiteCashier',
            'provider_reference' => 'PAY-991',
            'verified_by' => $accounting->id,
            'paid_at' => now(),
            'verified_at' => now(),
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $presented = app(CanonicalFinanceOutputPresenter::class)->acknowledgement($payment, $accounting);
        $this->assertSame('OR-2026-991', $presented['or_number']);
        $this->assertSame($enrollment->case_reference, $presented['registration_reference']);
        $this->assertSame('Campus Cashier', $presented['verification_basis_label']);
        $this->assertSame($accounting->getFilamentName(), $presented['verified_by_name']);
        $this->assertFalse($presented['show_verification_basis']);
        $this->assertTrue($payment->relationLoaded('verifier'));

        $this->actingAs($accounting)
            ->get(route('finance.payments.acknowledgement', $payment))
            ->assertOk()
            ->assertSeeHtml('finance-notice-top')
            ->assertSeeHtml('finance-provenance-footer')
            ->assertSee('OR-2026-991')
            ->assertDontSee('Verification basis')
            ->assertSee($enrollment->case_reference)
            ->assertDontSee('TERM-ACCOUNT-'.$account->id);
        DB::disableQueryLog();
    }

    public function test_accounting_workspace_renders_balanced_actions_proof_panes_context_empty_state_and_receipt_cards(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $learner = User::factory()->create(['name' => 'Receipt Reviewer', 'status' => User::StatusActive]);
        $learner->assignRole('student');
        $program = Program::factory()->create(['code' => 'BSIS', 'name' => 'BS Information Systems']);
        $ay = AcademicYear::factory()->create(['label' => 'AY 2026-2027']);
        $term = Term::factory()->for($ay)->create(['label' => 'First Semester']);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['name' => 'BSIS 2026']);
        $profile = StudentProfile::factory()->for($learner)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'student_number' => '2026-77123',
        ]);
        $case = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $learner->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'term_id' => $term->id,
            'credential_user_id' => $learner->id,
        ]);
        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $case->id,
            'curriculum_version_id' => $curriculum->id,
            'state' => RegistrationProposalVersion::StateIssued,
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id]);

        $assessment = Assessment::factory()->create([
            'term_account_id' => $account->id,
            'enrollment_id' => $case->id,
            'source_proposal_version_id' => $proposal->id,
            'state' => Assessment::StateActive,
            'subtotal' => '10000.00',
            'total' => '10000.00',
        ]);
        AssessmentLine::query()->create([
            'assessment_id' => $assessment->id,
            'source_line_key' => 'TUITION',
            'description_snapshot' => 'Tuition Fee',
            'quantity' => '1.0000',
            'rate' => '10000.00',
            'amount' => '10000.00',
            'line_type' => 'fixed',
        ]);
        $downpayment = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'ENROLLMENT',
            'label' => 'Enrollment Downpayment',
            'amount' => '3500.00',
            'due_at' => CarbonImmutable::parse('2026-12-05 17:00:00', 'Asia/Manila')->utc(),
            'required_for_enrollment' => true,
        ]);
        $midterm = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 2,
            'code' => 'MIDTERM',
            'label' => 'Midterm Installment',
            'amount' => '6500.00',
            'due_at' => CarbonImmutable::parse('2027-01-15 17:00:00', 'Asia/Manila')->utc(),
            'required_for_enrollment' => false,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSeeHtml('accounting-balance-bar__actions accounting-balance-bar__actions--balanced')
            ->assertSeeHtml('accounting-activity-empty')
            ->assertSee('No payments or coverage yet')
            ->assertSee('No verified payments or approved coverage recorded yet.');

        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'assessment_id' => $assessment->id,
            'submitted_by' => $learner->id,
            'state' => PaymentEvidenceVersion::StateSubmitted,
            'channel' => 'gcash_manual',
            'payment_reference' => 'GCASH-88912',
            'claimed_amount' => '3500.00',
            'paid_at' => CarbonImmutable::parse('2026-12-01 09:30:00', 'Asia/Manila')->utc(),
            'submitted_at' => CarbonImmutable::parse('2026-12-01 09:45:00', 'Asia/Manila')->utc(),
            'obligation_snapshot' => [
                ['id' => $downpayment->id, 'label' => $downpayment->label],
                ['id' => $midterm->id, 'label' => $midterm->label],
            ],
        ]);

        Livewire::actingAs($accounting)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSeeHtml('accounting-proof-card')
            ->assertSeeHtml('accounting-proof-comparison')
            ->assertSeeHtml('accounting-proof-pane')
            ->assertSeeHtml('accounting-proof-target-list')
            ->assertSeeHtml('accounting-proof-target-item')
            ->assertSeeHtml('tala-card__footer accounting-comparison-actions accounting-proof-actions')
            ->assertSee('No verified payments or coverage yet')
            ->assertSee('Submitted receipts are still pending review above before posting to the account.')
            ->assertDontSee('No payments or coverage yet')
            ->assertSeeHtml('accounting-receipt-list')
            ->assertSeeHtml('accounting-receipt-row')
            ->assertDontSeeHtml('accounting-history-table')
            ->assertSeeInOrder(['Submitted receipt', 'Submitted', 'GCASH-88912', 'PHP 3,500.00', 'claimed', 'View receipt']);
    }

    private function accountingUser(): User
    {
        $user = User::factory()->create(['name' => 'Accounting Officer', 'status' => User::StatusActive]);
        $user->assignRole(User::StaffRoleAccounting);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['slice2-acct-code']);

        return $user;
    }
}
