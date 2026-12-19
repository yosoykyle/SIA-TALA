<?php

namespace Tests\Feature\Finance;

use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Actions\Finance\CreateContextualFinanceExport;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\CreateSuccessorFeePlan;
use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\UpdateFeePlanDraft;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\FeePlans\Pages\ListFeePlans;
use App\Filament\Resources\FeePlans\Pages\ViewFeePlan;
use App\Filament\Resources\FeePlans\Schemas\FeePlanForm;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\FinanceExport;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\User;
use App\Support\DecimalMoney;
use App\Support\SafeUserNotification;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AccountingQaPolishAndComplianceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::query()->firstOrCreate(['name' => User::StaffRoleAccounting, 'guard_name' => 'web']);
        Role::query()->firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    }

    public function test_qa1_copy_payload_from_existing_plan_clones_charges_and_clears_due_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $ay = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-06-01',
            'ends_on' => '2027-05-31',
        ]);
        $term1 = Term::factory()->for($ay)->create([
            'label' => 'First Semester',
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-15',
            'state' => Term::StateActive,
        ]);
        $program = Program::factory()->create(['code' => 'DIT', 'name' => 'Diploma in IT']);

        $source = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term1,
            [
                ['code' => 'TUITION', 'label' => 'Tuition Fee', 'calculation_type' => FeePlanCharge::CalculationPerUnit, 'amount' => '300.00'],
                ['code' => 'MISC', 'label' => 'Miscellaneous', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1500.00'],
            ],
            $accounting,
            [
                ['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '1500.00', 'due_at' => '2026-08-10 17:00:00', 'required_for_enrollment' => true],
                ['code' => 'FINALS', 'label' => 'Finals', 'purpose' => 'TermPayment', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'amount' => '0.00', 'due_at' => '2026-11-15 17:00:00', 'required_for_enrollment' => false],
            ],
        );

        $payload = FeePlanForm::copyPayloadFromPlan($source);

        $this->assertSame('300.00', $payload['tuition_rate_per_unit']);
        $this->assertCount(2, $payload['charges']);
        $this->assertCount(2, $payload['obligations']);

        $copiedCharges = array_values($payload['charges']);
        $this->assertNotSame('TUITION', $copiedCharges[0]['code']);
        $this->assertStringStartsWith('CHG-', $copiedCharges[0]['code']);
        $this->assertSame('Miscellaneous', $copiedCharges[1]['label']);

        foreach ($payload['obligations'] as $row) {
            $this->assertNull($row['due_at']);
            $this->assertStringStartsWith('PAY-', $row['code']);
        }
    }

    public function test_qa2_fixed_installment_after_remaining_balance_is_accepted_and_calculates_accurately(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $ay = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-06-01',
            'ends_on' => '2027-05-31',
        ]);
        $term = Term::factory()->for($ay)->create([
            'label' => 'First Semester',
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-15',
            'state' => Term::StateActive,
        ]);
        $program = Program::factory()->create(['code' => 'DBM', 'name' => 'Diploma in Business Management']);

        $charges = [
            ['code' => 'TUITION', 'label' => 'Tuition Fee', 'calculation_type' => FeePlanCharge::CalculationPerUnit, 'amount' => '250.00'],
            ['code' => 'MISC', 'label' => 'Misc Fee', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1000.00'],
        ];
        $obligations = [
            ['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '1500.00', 'due_at' => '2026-08-10 17:00:00', 'required_for_enrollment' => true],
            ['code' => 'MIDTERM', 'label' => 'Midterm', 'purpose' => 'TermPayment', 'allocation_mode' => FeePlanObligation::AllocationPercentage, 'percentage' => '50', 'amount' => '0.00', 'due_at' => '2026-10-10 17:00:00', 'required_for_enrollment' => false],
            ['code' => 'FINALS', 'label' => 'Finals', 'purpose' => 'TermPayment', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'amount' => '0.00', 'due_at' => '2026-11-10 17:00:00', 'required_for_enrollment' => false],
            ['code' => 'GRAD', 'label' => 'Late fixed fee', 'purpose' => 'TermPayment', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '100.00', 'due_at' => '2026-11-20 17:00:00', 'required_for_enrollment' => false],
        ];

        $plan = app(CreateFeePlanDraft::class)->execute($program, $term, $charges, $accounting, $obligations);
        $this->assertSame(4, $plan->obligations()->count());

        $totals = FeePlanForm::totals($charges, $obligations, $program->id, $term->id);
        $this->assertTrue($totals['scheduleReady']);

        $materialized = app(FeePlanCalculator::class)->materializeObligationsForTotal(
            $plan->obligations()->get(),
            600000, // PHP 6,000.00
        );
        $money = app(DecimalMoney::class);
        $this->assertSame(600000, collect($materialized)->sum(fn (array $row): int => $money->toCents((string) $row['amount'])));
    }

    public function test_qa3_and_qa4_readiness_alerts_show_three_programs_inline_and_surface_draft_review_cta(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-08-05 10:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $ay = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-06-01',
            'ends_on' => '2027-05-31',
            'is_operational' => true,
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($ay)->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'starts_on' => '2026-08-15',
            'ends_on' => '2026-12-15',
            'state' => Term::StateActive,
        ]);
        $pkg = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        TermCalendarWindow::factory()->for($pkg, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => '2026-08-01',
            'closes_on' => '2026-08-20',
        ]);

        $p1 = Program::factory()->create(['code' => 'QA3A', 'name' => 'Diploma A', 'is_active' => true]);
        $p2 = Program::factory()->create(['code' => 'QA3B', 'name' => 'Diploma B', 'is_active' => true]);
        $p3 = Program::factory()->create(['code' => 'QA3C', 'name' => 'Diploma C', 'is_active' => true]);

        $draft = app(CreateFeePlanDraft::class)->execute(
            $p1,
            $term,
            [['code' => 'TUITION', 'label' => 'Tuition', 'amount' => '1000.00']],
            $accounting,
            [['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '1000.00', 'due_at' => '2026-08-10 17:00:00', 'required_for_enrollment' => true]],
        );

        $alerts = app(EnrollmentStartReadinessQuery::class)->accountingReadinessAlerts();
        $termAlert = collect($alerts)->firstWhere('term_id', $term->id);
        $this->assertNotNull($termAlert);

        $p1Alert = collect($termAlert['missing_programs'])->firstWhere('id', $p1->id);
        $this->assertSame($draft->id, $p1Alert['draft_fee_plan_id']);

        $p2Alert = collect($termAlert['missing_programs'])->firstWhere('id', $p2->id);
        $this->assertNull($p2Alert['draft_fee_plan_id']);

        $this->actingAs($accounting);
        Filament::setCurrentPanel('admin');

        $component = Livewire::test(ListFeePlans::class);
        $component->assertSee('Draft saved · Unpublished');
        $component->assertSee('Review & publish');
        $component->assertSee('QA3A');
        $component->assertSee('QA3B');
        $component->assertSee('QA3C');
        $component->assertDontSee('Show 1 more program');
    }

    public function test_qa5_batch_audit_exports_and_student_account_filters_reconcile_channels_in_csv_and_xlsx(): void
    {
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-08-10 10:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $ay = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-06-01',
            'ends_on' => '2027-05-31',
        ]);
        $term = Term::factory()->for($ay)->create([
            'label' => 'First Semester',
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-15',
            'state' => Term::StateActive,
        ]);
        $program = Program::factory()->create(['code' => 'DIT', 'name' => 'Diploma in IT']);
        $cohort1A = TermCohort::factory()->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'reference' => 'DIT-1A',
            'year_level' => 1,
        ]);
        $cohort2A = TermCohort::factory()->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'reference' => 'DIT-2A',
            'year_level' => 2,
        ]);

        $e1 = $this->createAssessedEnrollmentWithPayment($program, $term, $cohort1A, '10000.00', '4000.00', 'cash', '=CMD_INJECT');
        $e2 = $this->createAssessedEnrollmentWithPayment($program, $term, $cohort2A, '8000.00', '8000.00', 'bank_transfer', 'Maria Santos');

        $exporter = app(CreateContextualFinanceExport::class);
        $collection = Enrollment::query()->whereKey([$e1->id, $e2->id])->get();

        // 1. Account Status XLSX with Audit Summary + Student Accounts sheets
        $xlsxAccountExport = $exporter->createAccountStatus(
            $accounting,
            CreateContextualFinanceExport::AccountStatusPurpose,
            $collection,
            ['active_tab' => 'all'],
            format: 'xlsx',
            includeSummary: true,
        );
        $this->assertSame(FinanceExport::OutcomeGenerated, $xlsxAccountExport->outcome);
        $this->assertTrue($xlsxAccountExport->isXlsx());
        $this->assertStringEndsWith('.xlsx', $xlsxAccountExport->downloadFilename());

        $summary = $xlsxAccountExport->normalized_scope['audit_summary'];
        $this->assertSame(2, $summary['total_accounts']);
        $this->assertSame(1, $summary['with_balance_count']);
        $this->assertSame(1, $summary['cleared_count']);
        $this->assertSame(1800000, $summary['expected_assessed_cents']);
        $this->assertSame(400000, $summary['verified_cash_cents']);
        $this->assertSame(800000, $summary['verified_bank_cents']);
        $this->assertSame(1200000, $summary['verified_total_cents']);
        $this->assertSame(600000, $summary['uncollected_balance_cents']);

        // Verify XLSX workbook structure & formula neutralization
        $tempFile = tempnam(sys_get_temp_dir(), 'qa5_').'.xlsx';
        file_put_contents($tempFile, (string) Storage::disk('local')->get((string) $xlsxAccountExport->path));
        $reader = new XlsxReader;
        $reader->open($tempFile);
        $sheetNames = [];
        $allCells = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheetNames[] = $sheet->getName();
            foreach ($sheet->getRowIterator() as $row) {
                $allCells[] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($tempFile);

        $this->assertSame(['Audit Summary', 'Student Accounts'], $sheetNames);
        $flatText = json_encode($allCells);
        $this->assertStringContainsString("'=CMD_INJECT", (string) $flatText);

        // 2. Batch Verified Collections CSV
        $csvCollections = $exporter->createBatchVerifiedCollections(
            $accounting,
            CreateContextualFinanceExport::BatchCollectionsPurpose,
            $collection,
            ['active_tab' => 'all'],
            format: 'csv',
        );
        $this->assertSame(FinanceExport::OutcomeGenerated, $csvCollections->outcome);
        $this->assertFalse($csvCollections->isXlsx());
        $this->assertStringStartsWith('tala-verified-collections-', $csvCollections->downloadFilename());
        $csvBody = (string) Storage::disk('local')->get((string) $csvCollections->path);
        $this->assertStringContainsString('Cash (Campus Cashier)', $csvBody);
        $this->assertStringContainsString('Bank Transfer', $csvBody);

        // 3. Download controller returns proper XLSX MIME type
        $this->actingAs($accounting);
        $response = $this->get(route('finance.exports.download', $xlsxAccountExport));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_qa6_global_column_manager_is_disabled_on_student_accounts_table(): void
    {
        $accounting = $this->accountingUser();
        $this->actingAs($accounting);
        Filament::setCurrentPanel('admin');

        $component = Livewire::test(ListEnrollments::class, ['activeTab' => 'all']);
        $this->assertFalse($component->instance()->getTable()->hasColumnManager());
    }

    public function test_qa7_mid_term_fee_plan_locks_charges_after_term_starts_but_allows_due_date_adjustments(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-08-01 09:00:00', 'Asia/Manila'));
        $accounting = $this->accountingUser();
        $ay = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-06-01',
            'ends_on' => '2027-05-31',
        ]);
        $term = Term::factory()->for($ay)->create([
            'label' => 'First Semester',
            'starts_on' => '2026-08-10',
            'ends_on' => '2026-12-15',
            'state' => Term::StateActive,
        ]);
        $program = Program::factory()->create(['code' => 'DHM', 'name' => 'Diploma in Hospitality Management']);

        $draft = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'TUITION', 'label' => 'Tuition Fee', 'amount' => '5000.00']],
            $accounting,
            [['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '5000.00', 'due_at' => '2026-08-15 17:00:00', 'required_for_enrollment' => true]],
        );
        $published = app(PublishFeePlan::class)->execute($draft, $accounting);
        $this->assertFalse($published->isChargeEditingLocked());

        // Advance past classes start date (2026-08-10)
        $this->travelTo(CarbonImmutable::parse('2026-08-12 09:00:00', 'Asia/Manila'));
        $this->assertTrue($published->fresh()->isChargeEditingLocked());
        $this->assertStringContainsString('Batas Pambansa Blg. 232', (string) $published->chargeLockNotice());
        $this->assertStringContainsString('CMO No. 40, s. 2008', (string) $published->chargeLockNotice());
        $this->assertStringContainsString('CMO No. 3, s. 2012', (string) $published->chargeLockNotice());

        $successor = app(CreateSuccessorFeePlan::class)->execute($published, $accounting);

        // Attempting to raise tuition mid-term MUST fail
        try {
            app(UpdateFeePlanDraft::class)->execute(
                $successor,
                [['code' => 'TUITION', 'label' => 'Tuition Fee', 'amount' => '6500.00']],
                [['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '6500.00', 'due_at' => '2026-08-20 17:00:00', 'required_for_enrollment' => true]],
                $accounting,
            );
            $this->fail('Expected mid-term tuition increase to be blocked by regulatory lock.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('BP Blg. 232', (string) collect($exception->errors())->flatten()->first());
        }

        // Updating ONLY due_at MUST succeed and publish cleanly
        $updated = app(UpdateFeePlanDraft::class)->execute(
            $successor,
            [['code' => 'TUITION', 'label' => 'Tuition Fee', 'amount' => '5000.00']],
            [['code' => 'ENROLL', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '5000.00', 'due_at' => '2026-08-25 17:00:00', 'required_for_enrollment' => true]],
            $accounting,
        );
        $republished = app(PublishFeePlan::class)->execute($updated, $accounting);
        $this->assertSame(FeePlan::StatePublished, $republished->state);

        // UI renders legal lock notice and 'Adjust payment dates' label
        $this->actingAs($accounting);
        Filament::setCurrentPanel('admin');
        Livewire::test(ViewFeePlan::class, ['record' => $republished->id])
            ->assertSee('Adjust payment dates')
            ->assertSee('Batas Pambansa Blg. 232');
    }

    public function test_qa8_validation_exception_dispatches_summary_without_duplicate_toast_when_component_is_active(): void
    {
        $dispatched = [];
        $fakeComponent = new class($dispatched)
        {
            /** @param array<int, string> $dispatched */
            public function __construct(public array &$dispatched) {}

            public function getId(): string
            {
                return 'test-livewire-id';
            }

            public function dispatch(string $event, mixed ...$params): void
            {
                $this->dispatched[] = $event;
            }
        };

        $exception = ValidationException::withMessages([
            'obligations' => 'Keep payment due dates in chronological order, starting with the enrollment payment.',
        ]);

        SafeUserNotification::reportValidationException($exception, $fakeComponent);

        $this->assertSame(['tala-validation-errors'], $fakeComponent->dispatched);
        $this->assertEmpty(session('filament.notifications', []));
    }

    private function accountingUser(): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole(User::StaffRoleAccounting);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['qa-staff-code']);

        return $user;
    }

    private function createAssessedEnrollmentWithPayment(
        Program $program,
        Term $term,
        TermCohort $cohort,
        string $assessedTotal,
        string $paidAmount,
        string $channel,
        string $studentFirstName,
    ): Enrollment {
        $studentUser = User::factory()->create(['name' => $studentFirstName.' Learner', 'status' => User::StatusActive]);
        $profile = StudentProfile::factory()->for($studentUser, 'user')->for($program)->create([
            'first_name' => $studentFirstName,
            'last_name' => 'Learner',
        ]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'student_section_id' => $cohort->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'term_account_id' => $account->id,
            'enrollment_id' => $enrollment->id,
            'state' => Assessment::StateActive,
            'version' => 1,
            'total' => $assessedTotal,
        ]);
        $obligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'label' => 'Enrollment',
            'amount' => $assessedTotal,
            'due_at' => CarbonImmutable::parse('2026-08-15 17:00:00', 'Asia/Manila')->utc(),
            'required_for_enrollment' => true,
        ]);
        $payment = Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'channel' => $channel,
            'amount' => $paidAmount,
            'state' => Payment::StatePosted,
            'paid_at' => CarbonImmutable::parse('2026-08-09 10:00:00', 'Asia/Manila')->utc(),
            'verified_at' => CarbonImmutable::parse('2026-08-09 10:05:00', 'Asia/Manila')->utc(),
        ]);
        PaymentAllocation::query()->create([
            'payment_id' => $payment->id,
            'assessment_obligation_id' => $obligation->id,
            'amount' => $paidAmount,
        ]);

        return $enrollment;
    }

    public function test_fee_plan_publish_and_successor_modals_render_concise_confirmation_without_duplicate_tables(): void
    {
        $reviewed = [
            'program' => 'Diploma in Information Technology',
            'term' => 'Second Semester · AY 2026-2027',
            'published_at' => '2026-12-19 02:37:00',
            'predecessor_version' => null,
            'retained_accounts' => 0,
            'has_per_unit' => true,
            'fixed_total_cents' => 0,
            'per_unit_rate_cents' => 80000,
            'total' => '0.00',
            'enrollment_payment' => '2000.00',
            'payment_count' => 3,
            'charges_locked' => false,
            'charge_lock_notice' => null,
            'authority_reference' => 'MEMO-2026-014',
            'payments' => [
                ['label' => 'Enrollment payment', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '2000.00', 'required_for_enrollment' => true],
                ['label' => 'Midterm', 'allocation_mode' => FeePlanObligation::AllocationPercentage, 'percentage' => 50, 'required_for_enrollment' => false],
                ['label' => 'Finals', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'required_for_enrollment' => false],
            ],
            'charges' => [],
            'year_level_breakdowns' => [
                ['year_label' => 'First Year', 'total_cents' => 1840000],
            ],
        ];

        $publishHtml = view('filament.admin.fee-plans.publish-confirmation', ['reviewed' => $reviewed])->render();
        $this->assertStringContainsString('Plan summary', $publishHtml);
        $this->assertStringContainsString('PHP 800.00 / unit', $publishHtml);
        $this->assertStringNotContainsString('Estimated assessment by year level', $publishHtml);

        $successorHtml = view('filament.admin.fee-plans.successor-confirmation', ['reviewed' => $reviewed])->render();
        $this->assertStringContainsString('Copied plan summary', $successorHtml);
        $this->assertStringContainsString('The new draft copies these charges and payment dates.', $successorHtml);
        $this->assertStringNotContainsString('Estimated assessment by year level', $successorHtml);
    }
}
