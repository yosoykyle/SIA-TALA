<?php

namespace Tests\Feature;

use App\Actions\Academics\AcademicEnrollmentEffect;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Enrollment\RegistrationShortageProjection;
use App\Actions\Enrollment\StudentUnitLoadService;
use App\Actions\Finance\CreateContextualFinanceExport;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\IndividualAssessmentSources;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\StudentTermAccountPresenter;
use App\Actions\Finance\TermAccountProjection;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\Enrollments\Tables\EnrollmentsTable;
use App\Filament\Resources\Enrollments\Tables\StudentAccountsTable;
use App\Filament\Student\Pages\Finance;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\AssessmentObligation;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeeRule;
use App\Models\FinanceExport;
use App\Models\OutputAccessLog;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Program;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WaveC1QueryHotspotsAndStudentFinanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());
        $this->assertNotSame('tala_db', DB::connection()->getDatabaseName());

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleAccounting] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        EnrollmentsTable::clearStageMemo();
        StudentAccountsTable::clearMemo();
    }

    public function test_enrollments_table_stage_is_memoized_and_does_not_serve_stale_state_after_mutation(): void
    {
        $program = Program::factory()->create(['code' => 'BSIT'.fake()->unique()->numerify('###')]);
        $curriculum = CurriculumVersion::factory()->for($program)->create();
        $term = Term::factory()->create();
        $student = $this->studentUser();
        $profile = StudentProfile::factory()->for($student)->for($program)->create();

        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_payment',
        ]);

        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'curriculum_version_id' => $curriculum->id,
            'state' => RegistrationProposalVersion::StateDraft,
            'version' => 1,
        ]);
        $enrollment->update(['current_proposal_version_id' => $proposal->id]);

        $freshEnrollment = $enrollment->fresh();
        $this->assertInstanceOf(Enrollment::class, $freshEnrollment);

        $this->assertSame('Prepare subjects', EnrollmentsTable::stage($freshEnrollment));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame('Prepare subjects', EnrollmentsTable::stage($freshEnrollment));
        $cachedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $cachedQueries);

        $freshEnrollment->update(['canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled]);
        $this->assertSame('Officially enrolled', EnrollmentsTable::stage($freshEnrollment));
        $this->assertSame('Officially enrolled', EnrollmentsTable::stage($enrollment->fresh()));
    }

    public function test_registrar_enrollments_workbench_computes_stage_once_per_case_and_avoids_n_plus_one_queries(): void
    {
        $readinessCalls = 0;
        $this->app->bind(RegistrationReadinessQuery::class, function () use (&$readinessCalls): RegistrationReadinessQuery {
            return new class($this->app->make(EnrollmentPaymentRequirementProjection::class), $this->app->make(ReadyApplicantProjectionQuery::class), $this->app->make(RegistrationAcademicEligibilityQuery::class), $this->app->make(RegistrationPlacementValidator::class), $this->app->make(RegistrationShortageProjection::class), $this->app->make(StudentUnitLoadService::class), $this->app->make(AcademicEnrollmentEffect::class), $readinessCalls) extends RegistrationReadinessQuery
            {
                public function __construct(
                    EnrollmentPaymentRequirementProjection $finance,
                    ReadyApplicantProjectionQuery $readyApplicants,
                    RegistrationAcademicEligibilityQuery $academicEligibility,
                    RegistrationPlacementValidator $placementValidator,
                    RegistrationShortageProjection $shortages,
                    StudentUnitLoadService $unitLoad,
                    AcademicEnrollmentEffect $academicEffect,
                    private int &$calls,
                ) {
                    parent::__construct($finance, $readyApplicants, $academicEligibility, $placementValidator, $shortages, $unitLoad, $academicEffect);
                }

                public function for(Enrollment $enrollment): array
                {
                    $this->calls++;

                    return parent::for($enrollment);
                }
            };
        });

        $registrar = $this->staffUser(User::StaffRoleRegistrar);
        $program = Program::factory()->create(['code' => 'BSED'.fake()->unique()->numerify('###')]);
        $curriculum = CurriculumVersion::factory()->for($program)->create();
        $term = Term::factory()->create(['state' => Term::StateActive]);

        $cases = collect();
        for ($i = 0; $i < 4; $i++) {
            $student = $this->studentUser();
            $profile = StudentProfile::factory()->for($student)->for($program)->create([
                'student_number' => 'SIA-WC1-'.fake()->unique()->numerify('#####'),
            ]);
            $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
                'credential_user_id' => $student->id,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'status' => 'pending_payment',
            ]);
            $proposal = RegistrationProposalVersion::factory()->create([
                'enrollment_id' => $enrollment->id,
                'curriculum_version_id' => $curriculum->id,
                'state' => RegistrationProposalVersion::StateConfirmed,
                'version' => 1,
            ]);
            $enrollment->update(['current_proposal_version_id' => $proposal->id]);
            $cases->push($enrollment);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $component = Livewire::actingAs($registrar)
            ->withQueryParams(['tab' => 'placement_shortages'])
            ->test(ListEnrollments::class)
            ->assertSuccessful();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $component->assertCanSeeTableRecords($cases);

        $this->assertSame(4, $readinessCalls);
        // Includes batch-loaded hold and prior-term balance checks added in #94 without N+1 explosion.
        $this->assertLessThan(100, count($queries));
    }

    public function test_student_accounts_table_memoizes_status_badge_and_balance_summary_per_row(): void
    {
        $projectionCalls = 0;
        $sourcesCalls = 0;

        $this->app->bind(TermAccountProjection::class, function () use (&$projectionCalls): TermAccountProjection {
            return new class($this->app->make(DecimalMoney::class), $projectionCalls) extends TermAccountProjection
            {
                public function __construct(DecimalMoney $money, private int &$calls)
                {
                    parent::__construct($money);
                }

                public function forAccount(TermAccount $account, ?CarbonImmutable $asOf = null, bool $useLoadedRelations = false): array
                {
                    $this->calls++;

                    return parent::forAccount($account, $asOf, $useLoadedRelations);
                }
            };
        });

        $this->app->bind(IndividualAssessmentSources::class, function () use (&$sourcesCalls): IndividualAssessmentSources {
            $placementValidator = $this->app->make(RegistrationPlacementValidator::class);

            return new class($placementValidator, $sourcesCalls) extends IndividualAssessmentSources
            {
                public function __construct(RegistrationPlacementValidator $placementValidator, private int &$calls)
                {
                    parent::__construct($placementValidator);
                }

                public function forEnrollment(Enrollment $enrollment, bool $useLoadedRelations = false): array
                {
                    $this->calls++;

                    return parent::forEnrollment($enrollment, $useLoadedRelations);
                }
            };
        });

        $fixture = $this->createStudentAccountFixture('6500.00', '1500.00');
        $loaded = Enrollment::query()
            ->with([
                'credentialUser',
                'admissionApplication.program',
                'studentProfile.program',
                'term.academicYear',
                'currentProposalVersion.curriculumVersion',
                'currentProposalVersion.items.reservation',
                'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.confirmation',
                'currentCorVersion',
                'termAccount.enrollment',
                'termAccount.assessments.obligations.paymentAllocations.payment',
                'termAccount.assessments.obligations.coverages',
                'termAccount.paymentEvidenceVersions',
            ])
            ->findOrFail($fixture['enrollment']->id);

        DB::flushQueryLog();
        DB::enableQueryLog();

        for ($i = 0; $i < 3; $i++) {
            $badge = StudentAccountsTable::statusBadge($loaded);
            $balance = StudentAccountsTable::balanceSummary($loaded);
            $this->assertSame('Balance due', $badge['label']);
            $this->assertSame('PHP 5,000.00', $balance['amount']);
        }

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(1, $projectionCalls);
        $this->assertSame(1, $sourcesCalls);
        $this->assertCount(0, $queries);

        $fixture['enrollment']->update(['canonical_outcome' => Enrollment::OutcomeCancelledByLearner]);
        $reloaded = $loaded->fresh([
            'termAccount.enrollment',
            'termAccount.assessments.obligations.paymentAllocations.payment',
            'termAccount.assessments.obligations.coverages',
            'termAccount.paymentEvidenceVersions',
            'term',
            'currentProposalVersion.confirmation',
            'currentCorVersion',
        ]);
        $this->assertInstanceOf(Enrollment::class, $reloaded);
        $this->assertSame('Balance due', StudentAccountsTable::statusBadge($reloaded)['label']);
        $this->assertSame(2, $projectionCalls);
    }

    public function test_contextual_finance_export_account_status_preview_avoids_n_plus_one_and_preserves_access_log(): void
    {
        $accounting = $this->staffUser(User::StaffRoleAccounting);
        $enrollments = new EloquentCollection;

        for ($i = 0; $i < 4; $i++) {
            $fixture = $this->createStudentAccountFixture('8000.00', '2000.00');
            $enrollments->push($fixture['enrollment']);
        }

        $exporter = app(CreateContextualFinanceExport::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $preview = $exporter->accountStatusPreview($accounting, $enrollments);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(4, $preview['rows']);
        $this->assertSame('PHP 6,000.00', $preview['rows'][0]['Due now (PHP)'] !== null ? 'PHP '.number_format((float) $preview['rows'][0]['Due now (PHP)'], 2) : null);
        // Eager-loaded batch queries stay well below N+1 threshold (previously ~8+ queries per row = 40+).
        $this->assertLessThan(20, count($queries));

        $export = $exporter->createAccountStatus(
            $accounting,
            CreateContextualFinanceExport::AccountStatusPurpose,
            $enrollments,
            ['active_tab' => 'accounts'],
        );

        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => CreateContextualFinanceExport::OutputTypeAccountStatus,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $export->id,
            'actor_user_id' => $accounting->id,
            'status' => 'generated',
        ]);
        $this->assertSame(1, OutputAccessLog::query()->where('source_record_id', $export->id)->count());
    }

    public function test_student_finance_prefers_active_term_account_over_newer_cancelled_enrollment_and_falls_back_when_none_active(): void
    {
        $student = $this->studentUser();
        $program = Program::factory()->create(['code' => 'BSCS'.fake()->unique()->numerify('###')]);
        $profile = StudentProfile::factory()->for($student)->for($program)->create([
            'student_number' => 'SIA-FIN-'.fake()->unique()->numerify('####'),
        ]);

        $activeTerm = Term::factory()->create(['label' => 'Active Semester 2026-2027']);
        $activeEnrollment = Enrollment::factory()->for($profile)->for($activeTerm)->create([
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'enrolled',
            'officially_enrolled_at' => now()->subDays(5),
        ]);
        $activeAccount = TermAccount::factory()->create([
            'enrollment_id' => $activeEnrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $activeTerm->id,
            'state' => TermAccount::StateOpen,
        ]);
        $this->createAssessmentWithObligation($activeEnrollment, $activeAccount, $program, $activeTerm, '9500.00', 1, Assessment::StateActive);

        $cancelledTerm = Term::factory()->create(['label' => 'Cancelled Semester 2026-2027']);
        $cancelledEnrollment = Enrollment::factory()->for($profile)->for($cancelledTerm)->create([
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeCancelledByLearner,
            'status' => 'cancelled',
            'cancelled_at' => now()->subDay(),
        ]);
        $cancelledAccount = TermAccount::factory()->create([
            'enrollment_id' => $cancelledEnrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $cancelledTerm->id,
            'state' => TermAccount::StateOpen,
        ]);
        $this->createAssessmentWithObligation($cancelledEnrollment, $cancelledAccount, $program, $cancelledTerm, '4200.00', 1, Assessment::StateActive);

        $presented = app(StudentTermAccountPresenter::class)->forUser($student);

        $this->assertTrue($presented['available']);
        $this->assertSame($activeAccount->id, $presented['account']->id);
        $this->assertSame('Active Semester 2026-2027', $presented['state']['term']);
        $this->assertSame('PHP 9,500.00', $presented['state']['current_due']);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        Livewire::actingAs($student)
            ->test(Finance::class)
            ->assertSee('Active Semester 2026-2027')
            ->assertSee('PHP 9,500.00')
            ->assertDontSee('Registration ended for this term')
            ->assertSee('Past statements');

        // When no active accounts exist, fall back to latest('id').
        $activeEnrollment->update([
            'canonical_outcome' => Enrollment::OutcomeCancelledByRegistrar,
            'status' => 'cancelled',
        ]);

        $fallbackPresented = app(StudentTermAccountPresenter::class)->forUser($student);
        $this->assertSame($cancelledAccount->id, $fallbackPresented['account']->id);
        $this->assertSame('Cancelled Semester 2026-2027', $fallbackPresented['state']['term']);
    }

    public function test_student_finance_preserves_retained_effects_and_computes_projection_once_per_render(): void
    {
        $projectionCalls = 0;

        $this->app->bind(TermAccountProjection::class, function () use (&$projectionCalls): TermAccountProjection {
            return new class($this->app->make(DecimalMoney::class), $projectionCalls) extends TermAccountProjection
            {
                public function __construct(DecimalMoney $money, private int &$calls)
                {
                    parent::__construct($money);
                }

                public function forAccount(TermAccount $account, ?CarbonImmutable $asOf = null, bool $useLoadedRelations = false): array
                {
                    $this->calls++;

                    return parent::forAccount($account, $asOf, $useLoadedRelations);
                }
            };
        });

        $accounting = $this->staffUser(User::StaffRoleAccounting);
        app(SchoolPaymentChannels::class)->update([
            'bank_transfer' => [
                'enabled' => true,
                'accounts' => [[
                    'id' => 'bank-wc1-1',
                    'bank_name' => 'Land Bank of the Philippines',
                    'account_name' => 'TALA State College',
                    'account_number' => '0012-3456-78',
                ]],
            ],
            'e_wallets' => ['enabled' => false, 'accounts' => []],
            'cash' => ['enabled' => true, 'location' => 'Campus Cashier Window'],
        ], $accounting, 'Enable bank transfer for Wave C1 student finance test');

        $fixture = $this->createStudentAccountFixture('8500.00', '1000.00');

        // Also add a superseded v1 assessment to verify useLoadedRelations does not skip retainedEffects check.
        $fixture['assessment']->update(['version' => 2]);
        $this->createAssessmentWithObligation(
            $fixture['enrollment'],
            $fixture['account'],
            $fixture['program'],
            $fixture['term'],
            '8000.00',
            1,
            Assessment::StateSuperseded,
        );

        Filament::setCurrentPanel(Filament::getPanel('student'));
        $projectionCalls = 0;

        Livewire::actingAs($fixture['student'])
            ->test(Finance::class)
            ->assertSuccessful()
            ->assertSee('PHP 7,500.00')
            ->assertSee('Pay Online');

        $this->assertSame(1, $projectionCalls);
    }

    /**
     * @return array{student:User,profile:StudentProfile,program:Program,term:Term,enrollment:Enrollment,account:TermAccount,assessment:Assessment}
     */
    private function createStudentAccountFixture(string $chargeTotal, string $paymentAmount): array
    {
        $student = $this->studentUser();
        $program = Program::factory()->create(['code' => 'BS'.fake()->unique()->numerify('####')]);
        $profile = StudentProfile::factory()->for($student)->for($program)->create([
            'student_number' => 'SIA-2026-'.fake()->unique()->numerify('#####'),
        ]);
        $term = Term::factory()->create(['label' => 'Term '.fake()->unique()->numerify('####')]);
        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_payment',
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $term->id,
            'state' => TermAccount::StateOpen,
        ]);
        [$assessment, $obligation] = $this->createAssessmentWithObligation(
            $enrollment,
            $account,
            $program,
            $term,
            $chargeTotal,
            1,
            Assessment::StateActive,
        );

        if ((float) $paymentAmount > 0) {
            $payment = Payment::factory()->for($profile)->for($term)->create([
                'term_account_id' => $account->id,
                'method' => 'bank_transfer',
                'channel' => 'bank_transfer',
                'amount' => $paymentAmount,
                'evidence_status' => 'verified',
                'paid_at' => now()->subMinutes(20),
                'verified_at' => now()->subMinutes(10),
                'state' => Payment::StatePosted,
                'verification_basis' => 'IndependentSourceCheck',
                'provider_reference' => 'WC1-'.fake()->unique()->numerify('######'),
            ]);
            PaymentAllocation::factory()->create([
                'payment_id' => $payment->id,
                'sequence' => 1,
                'assessment_obligation_id' => $obligation->id,
                'assessment_line_id' => null,
                'amount' => $paymentAmount,
            ]);
        }

        return [
            'student' => $student,
            'profile' => $profile,
            'program' => $program,
            'term' => $term,
            'enrollment' => $enrollment,
            'account' => $account,
            'assessment' => $assessment,
        ];
    }

    /**
     * @return array{0: Assessment, 1: AssessmentObligation}
     */
    private function createAssessmentWithObligation(
        Enrollment $enrollment,
        TermAccount $account,
        Program $program,
        Term $term,
        string $total,
        int $version,
        string $state,
    ): array {
        $assessment = Assessment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'version' => $version,
            'state' => $state,
            'currency' => 'PHP',
            'subtotal' => $total,
            'discount_total' => '0.00',
            'total' => $total,
            'required_downpayment' => $total,
            'activated_at' => now()->subDay(),
        ]);

        $obligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'TUITION',
            'label' => 'Tuition obligation',
            'purpose' => 'TermPayment',
            'amount' => $total,
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);

        $feeRule = FeeRule::query()->create([
            'code' => 'TUITION-'.fake()->unique()->numerify('####'),
            'name' => 'Tuition Fee',
            'ledger_category' => FeeRule::LedgerCategoryCharge,
            'display_category' => FeeRule::DisplayCategoryTuition,
            'program_id' => $program->id,
            'term_id' => $term->id,
            'calculation_type' => FeeRule::CalculationFixed,
            'amount' => $total,
            'effective_from' => now()->toDateString(),
            'is_active' => true,
            'authority' => 'Wave C1 fixture',
        ]);

        AssessmentLine::query()->create([
            'assessment_id' => $assessment->id,
            'fee_rule_id' => $feeRule->id,
            'source_line_key' => 'tuition-'.$version,
            'description_snapshot' => 'Tuition Fee',
            'quantity' => '1.0000',
            'rate' => $total,
            'amount' => $total,
            'line_type' => 'tuition',
        ]);

        return [$assessment, $obligation];
    }

    private function studentUser(): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('student');

        return $user;
    }

    private function staffUser(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
