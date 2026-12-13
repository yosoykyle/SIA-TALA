<?php

namespace Tests\Feature\Finance;

use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\PaymentPostedNotificationService;
use App\Actions\Finance\PriorTermBalanceService;
use App\Actions\Finance\PromissoryNoteService;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentLifecycle\HoldEvaluationService;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Student\Pages\Finance as StudentFinance;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\Enrollment;
use App\Models\FinancialAccommodation;
use App\Models\Payment;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Issue94Wave2FinanceHoldAndPromissoryNoteTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'student',
            User::StaffRoleAccounting,
            User::StaffRoleRegistrar,
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    #[Test]
    public function unpaid_prior_term_balance_blocks_next_term_enrollment_until_promissory_note_approved_or_balance_settled(): void
    {
        Mail::fake();
        Storage::fake('local');

        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->create(['user_id' => $studentUser->id]);

        $term1 = Term::factory()->create([
            'label' => 'First Semester',
            'state' => Term::StateClosed,
            'starts_on' => today()->subMonths(5),
            'ends_on' => today()->subDays(10),
        ]);
        $term2 = Term::factory()->create([
            'label' => 'Second Semester',
            'state' => Term::StateActive,
            'starts_on' => today()->subDay(),
            'ends_on' => today()->addMonths(4),
        ]);

        [$account1, $finalsObligation] = $this->createTermAccountWithUnpaidBalance($student, $studentUser, $term1, 1000.00, dueAtFuture: true);

        // 1. Closed-term obligation is treated as due/payable even if due_at was in the future!
        $position1 = app(TermAccountProjection::class)->forAccount($account1);
        $this->assertSame('ActionNeeded', $position1['state']);
        $this->assertSame('1000.00', $position1['current_due']);
        $this->assertSame('1000.00', $position1['remaining_balance']);
        $this->assertTrue($position1['obligations'][0]['is_due']);

        // 2. PriorTermBalanceService & HoldEvaluationService block 2nd Sem enrollment!
        $summary = app(PriorTermBalanceService::class)->forStudent($student, $term2);
        $this->assertTrue($summary['has_unpaid_balance']);
        $this->assertTrue($summary['blocks_enrollment']);
        $this->assertSame('1000.00', $summary['total_unpaid']);

        $blockingMessage = app(HoldEvaluationService::class)->blockingEnrollmentMessage($student, term: $term2);
        $this->assertNotNull($blockingMessage);
        $this->assertStringContainsString('1,000.00', $blockingMessage);

        // StartRegistrationCase rejects starting 2nd Sem enrollment with ValidationException!
        try {
            app(StartRegistrationCase::class)->forContinuingStudent($student, $term2, $studentUser);
            $this->fail('Unpaid prior-term balance must block next-term enrollment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('hold', $exception->errors());
        }

        // RegistrationReadinessQuery also reports Financial or enrollment hold blocker on an in-progress 2nd Sem case
        $enrollment2 = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term2->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $readiness = app(RegistrationReadinessQuery::class)->for($enrollment2);
        $this->assertContains('Financial or enrollment hold', $readiness['blockers']);

        // 3. NavigationBadgeCounts reflects the unpaid closed prior-term balance even after a 2nd Sem account exists!
        TermAccount::query()->create([
            'enrollment_id' => $enrollment2->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term2->id,
            'state' => TermAccount::StateOpen,
        ]);
        $this->assertGreaterThanOrEqual(1, app(NavigationBadgeCounts::class)->studentFinanceActionCount($studentUser));

        // 4. Student requests a Promissory Note -> stays blocked while PENDING -> Accounting approves -> unblocks!
        $pnService = app(PromissoryNoteService::class);
        $pn = $pnService->requestByStudent(
            $student,
            $account1,
            CarbonImmutable::today()->addDays(30),
            $studentUser->name,
            'Will settle remaining 1st Sem Finals balance next month.',
            $studentUser,
        );
        $this->assertSame(FinancialAccommodation::StatusPending, $pn->status);
        $this->assertNotNull(app(HoldEvaluationService::class)->blockingEnrollmentMessage($student, term: $term2));
        $this->assertGreaterThanOrEqual(1, app(NavigationBadgeCounts::class)->accounting()['promissory_notes']);

        // Verify Student Finance (This term & Past statements) render Promissory Note banners cleanly without 500 errors
        $this->actingAs($studentUser);
        Filament::setCurrentPanel('student');
        Livewire::test(StudentFinance::class)
            ->assertOk()
            ->assertSee('Promissory note pending review');
        $this->actingAs($studentUser)
            ->get(StudentFinance::getUrl(['view' => 'history', 'account' => $account1->id], panel: 'student'))
            ->assertOk()
            ->assertSee('Promissory note pending review');

        $approvedPn = $pnService->approveByAccounting($pn, $accounting, 'Approved by Accounting Office per signed PN.');
        $this->assertSame(FinancialAccommodation::StatusActive, $approvedPn->status);
        $this->assertNull(app(HoldEvaluationService::class)->blockingEnrollmentMessage($student, term: $term2));

        // 5. Student submits online payment proof for the CLOSED prior-term account -> Accounting verifies -> PN auto-fulfills!
        $this->enableDigitalPaymentChannel();
        $receiptFile = UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $evidence = app(SubmitPaymentEvidence::class)->execute(
            $account1,
            $studentUser,
            $receiptFile,
            '1000.00',
            'bank_transfer',
            now()->subMinutes(5),
            'REF-CLOSED-001',
            [$finalsObligation->id],
        );
        $payment = app(ReviewPaymentEvidence::class)->verify(
            $evidence,
            $accounting,
            '1000.00',
            'BANK-VERIFY-001',
        );

        $this->assertSame(Payment::StatePosted, $payment->state);
        $this->assertSame(TermAccount::StateCleared, $account1->fresh()->state);
        $this->assertSame(FinancialAccommodation::StatusFulfilled, $approvedPn->fresh()->status);

        // 6. PaymentPostedNotificationService deep-links past-term payments to ?view=history&account=<id>
        app(PaymentPostedNotificationService::class)->record($payment);
        $paymentNotification = $studentUser->notifications()
            ->get()
            ->first(fn ($notification): bool => str_contains((string) data_get($notification->data, 'actions.0.url', ''), 'finance'));
        $actionUrl = (string) data_get($paymentNotification?->data, 'actions.0.url', '');
        $this->assertStringContainsString('view=history', $actionUrl);
        $this->assertStringContainsString('account='.$account1->id, $actionUrl);
    }

    #[Test]
    public function term_account_stays_open_when_downpayment_is_paid_but_future_installments_remain_unpaid(): void
    {
        Storage::fake('local');
        $this->enableDigitalPaymentChannel();

        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->create(['user_id' => $studentUser->id]);
        $term = Term::factory()->create(['state' => Term::StateActive]);

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $account = TermAccount::query()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'state' => TermAccount::StateOpen,
        ]);
        $assessment = Assessment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'version' => 1,
            'state' => Assessment::StateActive,
            'subtotal' => '3000.00',
            'total' => '3000.00',
            'currency' => 'PHP',
            'issued_at' => now(),
        ]);
        $downpayment = AssessmentObligation::query()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'DOWNPAYMENT',
            'label' => 'Downpayment',
            'purpose' => 'downpayment',
            'amount' => '1500.00',
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);
        AssessmentObligation::query()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 2,
            'code' => 'FINALS',
            'label' => 'Finals',
            'purpose' => 'installment',
            'amount' => '1500.00',
            'due_at' => now()->addMonths(2),
            'required_for_enrollment' => false,
        ]);

        $receiptFile = UploadedFile::fake()->createWithContent('dp.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $evidence = app(SubmitPaymentEvidence::class)->execute(
            $account,
            $studentUser,
            $receiptFile,
            '1500.00',
            'bank_transfer',
            now()->subMinutes(5),
            'REF-DP-001',
            [$downpayment->id],
        );
        app(ReviewPaymentEvidence::class)->verify($evidence, $accounting, '1500.00', 'BANK-DP-001');

        // Finals (₱1,500) is still unpaid -> TermAccount MUST stay StateOpen, NOT prematurely StateCleared!
        $this->assertSame(TermAccount::StateOpen, $account->fresh()->state);
    }

    /**
     * @return array{0: TermAccount, 1: AssessmentObligation}
     */
    private function createTermAccountWithUnpaidBalance(
        StudentProfile $student,
        User $studentUser,
        Term $term,
        float $amount,
        bool $dueAtFuture = false,
    ): array {
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now()->subMonths(4),
        ]);
        $account = TermAccount::query()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'state' => TermAccount::StateOpen,
        ]);
        $assessment = Assessment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'version' => 1,
            'state' => Assessment::StateActive,
            'subtotal' => number_format($amount, 2, '.', ''),
            'total' => number_format($amount, 2, '.', ''),
            'currency' => 'PHP',
            'issued_at' => now()->subMonths(4),
        ]);
        $obligation = AssessmentObligation::query()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'FINALS',
            'label' => 'Finals',
            'purpose' => 'installment',
            'amount' => number_format($amount, 2, '.', ''),
            'due_at' => $dueAtFuture ? now()->addDays(15) : now()->subDays(5),
            'required_for_enrollment' => false,
        ]);

        return [$account, $obligation];
    }

    #[Test]
    public function accounting_promissory_note_actions_on_view_enrollment_refresh_workspace_and_notify_success(): void
    {
        Mail::fake();

        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->create(['user_id' => $studentUser->id]);

        $term = Term::factory()->create([
            'label' => 'First Semester',
            'state' => Term::StateClosed,
            'starts_on' => today()->subMonths(5),
            'ends_on' => today()->subDays(10),
        ]);

        [$account] = $this->createTermAccountWithUnpaidBalance($student, $studentUser, $term, 1500.00, dueAtFuture: false);
        $enrollment = $account->enrollment;

        $this->actingAs($accounting);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // 1. Direct recordPromissoryNote -> StatusActive
        Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->callAction('recordPromissoryNote', [
                'promissory_maker' => $studentUser->name,
                'due_date' => today()->addDays(20)->toDateString(),
                'authority_note' => 'Approved onsite promissory note.',
            ])
            ->assertNotified('Promissory Note recorded and activated');

        $recorded = FinancialAccommodation::query()
            ->where('student_profile_id', $student->id)
            ->where('term_id', $term->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(FinancialAccommodation::StatusActive, $recorded->status);

        // 2. markPromissoryNoteDefaulted -> StatusDefaulted
        Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->callAction('markPromissoryNoteDefaulted', [
                'reason' => 'Missed agreed settlement date.',
            ])
            ->assertNotified('Promissory Note marked defaulted');

        $this->assertSame(FinancialAccommodation::StatusDefaulted, $recorded->fresh()->status);

        // 3. Pending request -> declinePromissoryNote -> StatusCancelled
        $pendingDecline = app(PromissoryNoteService::class)->requestByStudent(
            $student,
            $account,
            CarbonImmutable::today()->addDays(15),
            $studentUser->name,
            'Requesting extension.',
            $studentUser,
        );

        Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->callAction('declinePromissoryNote', [
                'reason' => 'Incomplete supporting note.',
            ])
            ->assertNotified('Promissory Note request declined');

        $this->assertSame(FinancialAccommodation::StatusCancelled, $pendingDecline->fresh()->status);

        // 4. Pending request -> approvePromissoryNote -> StatusActive
        $pendingApprove = app(PromissoryNoteService::class)->requestByStudent(
            $student,
            $account,
            CarbonImmutable::today()->addDays(25),
            $studentUser->name,
            'Updated request with parent confirmation.',
            $studentUser,
        );

        Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->callAction('approvePromissoryNote', [
                'approved_due_date' => today()->addDays(25)->toDateString(),
                'authority_note' => 'Verified with parent/guardian.',
            ])
            ->assertNotified('Promissory Note approved');

        $this->assertSame(FinancialAccommodation::StatusActive, $pendingApprove->fresh()->status);
    }

    private function enableDigitalPaymentChannel(): void
    {
        $payload = json_encode([
            'bank_transfer' => [
                'enabled' => true,
                'label' => 'Bank transfer',
                'accounts' => [[
                    'id' => 'bdo-main',
                    'bank_name' => 'BDO Unibank',
                    'branch' => 'Main Branch',
                    'account_name' => 'Servitech Institute Asia Inc.',
                    'account_number' => '1234-5678-9012',
                    'instructions' => 'Include student number in remarks.',
                ]],
            ],
            'e_wallets' => ['enabled' => false, 'label' => 'E-Wallets', 'accounts' => []],
            'cash' => ['enabled' => true],
        ], JSON_THROW_ON_ERROR);

        DB::table('system_settings')->updateOrInsert(
            ['key' => SchoolPaymentChannels::SettingKey, 'version' => 99],
            [
                'scope_type' => 'institution',
                'scope_id' => 0,
                'value' => $payload,
                'value_type' => 'json',
                'status' => 'Active',
                'effective_from' => today()->subDay()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }
}
