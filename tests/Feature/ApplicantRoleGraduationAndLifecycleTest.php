<?php

namespace Tests\Feature;

use App\Actions\Applicants\ApplicantEntryGate;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\AutoFinalizationTrigger;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\FinalizeOfficialEnrollment;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Finance\CreateAssessmentFromPublishedFeePlan;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\RecordApprovedCoverage;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Actions\StudentProfiles\OnboardExistingStudent;
use App\Filament\Applicant\Pages\Enrollment as ApplicantEnrollmentPage;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Student\Pages\CorView;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Support\NavigationBadgeCounts;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ApplicantRoleGraduationAndLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'applicant',
            'student',
            User::StaffRoleRegistrar,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
            User::StaffRoleAcademicHead,
            User::StaffRoleSystemSuperAdmin,
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Role::findByName(User::StaffRoleRegistrar, 'web')->givePermissionTo(
            Permission::findOrCreate('approve-documents', 'web'),
        );

        Mail::fake();
        Storage::fake('local');
    }

    public function test_official_enrollment_retires_applicant_role_and_prevents_archived_or_merged_profile_resurrection(): void
    {
        $fixture = $this->confirmedAdvisedReadyCase(amount: '0.00', noPaymentAuthority: 'NO-PAY-GRAD-01', confirmProposal: true);
        $case = $fixture['case']->fresh();
        $learner = $fixture['learner']->fresh();
        $registrar = $fixture['registrar'];

        if ($case->canonical_outcome !== Enrollment::OutcomeOfficiallyEnrolled) {
            $case = app(FinalizeOfficialEnrollment::class)->execute($case, $registrar);
        }

        $learner->refresh();
        $profile = $learner->studentProfile()->firstOrFail();

        $this->assertTrue($learner->hasAssignedRole('student'));
        $this->assertFalse($learner->hasAssignedRole('applicant'));
        $this->assertFalse($learner->hasRole('applicant'));

        $resolver = app(WorkspaceContextResolver::class);
        $this->assertSame(['student'], array_keys($resolver->availableContexts($learner)));

        $profile->forceFill([
            'lifecycle_status' => StudentProfile::LifecycleArchived,
            'archived_at' => now(),
        ])->save();

        $this->assertSame([], array_keys($resolver->availableContexts($learner->fresh())));

        $targetProfile = StudentProfile::factory()->create();
        $profile->forceFill([
            'lifecycle_status' => StudentProfile::LifecycleActive,
            'archived_at' => null,
            'merged_into_id' => $targetProfile->id,
        ])->save();

        $this->assertSame([], array_keys($resolver->availableContexts($learner->fresh())));
    }

    public function test_onboard_existing_student_linking_applicant_retires_applicant_role(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $applicant = User::factory()->create([
            'email' => 'linked.onboarding.grad@example.test',
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $applicant->assignRole('applicant');
        AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateDraft,
        ]);

        $result = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2026-8901',
            'first_name' => 'Elena',
            'last_name' => 'Graduated',
            'email' => $applicant->email,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'link_existing_applicant' => true,
            'send_activation_email' => false,
        ], $registrar);

        $linkedUser = $result['user']->fresh();
        $this->assertTrue($result['linked_existing_applicant']);
        $this->assertTrue($linkedUser->hasAssignedRole('student'));
        $this->assertFalse($linkedUser->hasAssignedRole('applicant'));
        $this->assertSame(['student'], array_keys(app(WorkspaceContextResolver::class)->availableContexts($linkedUser)));
    }

    public function test_registrar_cannot_manually_finalize_own_enrollment_while_self_service_auto_finalization_succeeds(): void
    {
        $fixture = $this->confirmedAdvisedReadyCase(amount: '1000.00', noPaymentAuthority: null, confirmProposal: true);
        $learner = $fixture['learner'];
        $learner->assignRole(User::StaffRoleRegistrar);
        $case = $fixture['case']->fresh();
        $proposal = $case->currentProposalVersion->fresh();
        $obligation = $fixture['assessment']->obligations->firstOrFail();

        // Satisfy the financial obligation directly so the case is 100% ready for manual or automatic finalization.
        ApprovedCoverage::query()->create([
            'term_account_id' => $case->termAccount->id,
            'assessment_obligation_id' => $obligation->id,
            'state' => ApprovedCoverage::StateApplied,
            'category' => ApprovedCoverage::CategoryScholarship,
            'safe_source_description' => 'Scholarship clearance for SoD verification',
            'amount' => '1000.00',
            'authority_reference' => 'SCHOL-SOD-01',
            'authority_date' => now()->toDateString(),
            'effective_date' => now()->toDateString(),
            'approved_by' => $fixture['accounting']->id,
            'approved_at' => now(),
        ]);
        $case->termAccount->update(['state' => TermAccount::StateCleared]);

        $this->assertSame(Enrollment::OutcomeInProgress, $case->fresh()->canonical_outcome);

        $this->actingAs($learner)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        try {
            app(FinalizeOfficialEnrollment::class)->execute($case->fresh(), $learner);
            $this->fail('A dual-role Registrar must not manually finalize their own enrollment.');
        } catch (AuthorizationException) {
            $this->assertSame(Enrollment::OutcomeInProgress, $case->fresh()->canonical_outcome);
        }

        $autoResult = app(FinalizeOfficialEnrollment::class)->executeAutomatic(
            $case->fresh(),
            new AutoFinalizationTrigger(
                triggerType: AutoFinalizationTrigger::TypeProposalConfirmed,
                triggerReference: 'proposal:'.$proposal->id,
                clearedByUserId: $learner->id,
            ),
        );

        $official = $autoResult->fresh();
        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $official->canonical_outcome);
        $this->assertSame(Enrollment::FinalizationModeAutomatic, $official->finalization_mode);
        $this->assertNull($official->finalized_by);
        $this->assertTrue($learner->fresh()->hasAssignedRole('student'));
        $this->assertFalse($learner->fresh()->hasAssignedRole('applicant'));
    }

    public function test_create_assessment_blocks_self_assessment_and_marks_zero_due_term_account_cleared(): void
    {
        $fixture = $this->placedStandardReadyCase(amount: '0.00', noPaymentAuthority: 'NO-PAY-PLAN-01');
        $learner = $fixture['learner'];
        $accounting = $fixture['accounting'];
        $case = $fixture['case'];

        $learner->assignRole(User::StaffRoleAccounting);

        $this->actingAs($learner)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting]);
        try {
            app(CreateAssessmentFromPublishedFeePlan::class)->execute($case->fresh(), $learner);
            $this->fail('A dual-role Accounting user must not assess their own enrollment.');
        } catch (AuthorizationException) {
            $this->assertSame(0, Assessment::query()->where('enrollment_id', $case->id)->count());
        }

        try {
            app(CreateAssessmentFromPublishedFeePlan::class)->create(
                $case->fresh(),
                $learner,
                'AuthorizedIndividualAssessment',
                Assessment::CategoryIndividuallyAdvised,
                'SELF-IND-01',
                CarbonImmutable::now(),
                null,
                [['code' => 'ZERO', 'label' => 'Zero charge', 'amount' => '0.00']],
                [['code' => 'ENROLLMENT', 'label' => 'Enrollment', 'purpose' => 'Enrollment', 'amount' => '0.00', 'due_at' => now()->addDay()->toDateTimeString(), 'required_for_enrollment' => true]],
                noPaymentRequiredAuthorityReference: 'NO-PAY-SELF-01',
            );
            $this->fail('A dual-role Accounting user must not create an individual assessment on their own enrollment.');
        } catch (AuthorizationException) {
            $this->assertSame(0, Assessment::query()->where('enrollment_id', $case->id)->count());
        }

        $this->actingAs($accounting)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting]);
        $assessment = app(CreateAssessmentFromPublishedFeePlan::class)->execute($case->fresh(), $accounting);

        $this->assertSame(TermAccount::StateCleared, $assessment->termAccount->fresh()->state);
    }

    public function test_graduated_student_visiting_applicant_routes_and_livewire_poll_redirect_without_403(): void
    {
        $fixture = $this->confirmedAdvisedReadyCase(amount: '1500.00', noPaymentAuthority: null, confirmProposal: true);
        $applicant = $fixture['learner'];
        $case = $fixture['case']->fresh();
        $accounting = $fixture['accounting'];

        // Render /applicant while still an active applicant and capture a real Livewire component snapshot.
        $this->actingAs($applicant)->withSession([WorkspaceContextResolver::SessionKey => 'applicant']);
        $pageResponse = $this->get('/applicant')->assertOk();
        $snapshot = $this->extractFirstWireSnapshot($pageResponse->getContent());

        // Background official enrollment happens while the applicant's browser tab stays open on /applicant.
        app(SchoolPaymentChannels::class)->update([
            'bank_transfer' => [
                'enabled' => true,
                'accounts' => [[
                    'bank_name' => 'Land Bank',
                    'branch' => 'Main',
                    'account_name' => 'Servitech',
                    'account_number' => '1234-5678-90',
                ]],
            ],
            'e_wallets' => ['enabled' => false, 'accounts' => []],
            'cash' => ['enabled' => true, 'location' => 'Cashier'],
        ], $accounting);
        $evidence = app(SubmitPaymentEvidence::class)->execute(
            $case->termAccount,
            $applicant,
            UploadedFile::fake()->image('receipt.jpg'),
            '1500.00',
            'bank_transfer',
            now()->subMinute(),
            'LIVEWIRE-POLL-PAY-01',
        );
        app(ReviewPaymentEvidence::class)->verify($evidence, $accounting, '1500.00', 'BANK-SETTLE-POLL-01');

        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $case->fresh()->canonical_outcome);
        $this->assertFalse($applicant->fresh()->hasAssignedRole('applicant'));

        // The 8-second LiveDatabaseNotifications poll arrives while session context is still 'applicant'.
        $pollResponse = $this->actingAs($applicant->fresh())
            ->withSession([WorkspaceContextResolver::SessionKey => 'applicant'])
            ->postJson(app('livewire')->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [],
                ]],
            ], ['X-Livewire' => '1']);

        $pollResponse->assertRedirect('/student');
        $this->assertSame('student', session(WorkspaceContextResolver::SessionKey));

        // Visiting /applicant/* when already signed in as 'student' also redirects cleanly instead of returning 403.
        foreach (['/applicant', '/applicant/enrollment', '/applicant/requirements'] as $path) {
            $this->actingAs($applicant->fresh())
                ->withSession([WorkspaceContextResolver::SessionKey => 'student'])
                ->get($path)
                ->assertRedirect('/student');
        }

        // Graduated student who also holds a Staff role with stale 'applicant' session redirects to workspace chooser.
        $applicant->refresh()->assignRole(User::StaffRoleFaculty);
        $this->actingAs($applicant->fresh())
            ->withSession([WorkspaceContextResolver::SessionKey => 'applicant'])
            ->get('/applicant')
            ->assertRedirect(route('workspace-chooser'));

        $this->actingAs($applicant->fresh())
            ->withSession([WorkspaceContextResolver::SessionKey => 'applicant'])
            ->postJson(app('livewire')->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [],
                ]],
            ], ['X-Livewire' => '1'])
            ->assertRedirect(route('workspace-chooser'));
    }

    public function test_self_service_confirmation_on_applicant_enrollment_renders_open_cor_button_immediately(): void
    {
        $fixture = $this->confirmedAdvisedReadyCase(amount: '0.00', noPaymentAuthority: 'NO-PAY-COR-01', confirmProposal: false);
        $learner = $fixture['learner'];

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $this->actingAs($learner)->withSession([WorkspaceContextResolver::SessionKey => 'applicant']);

        Livewire::test(ApplicantEnrollmentPage::class)
            ->mountAction('confirmProposal')
            ->callMountedAction()
            ->assertNotified('Officially enrolled')
            ->assertViewHas('isStudent', true)
            ->assertSee('Open Certificate (COR)')
            ->assertSee(CorView::getUrl(panel: 'student'), false)
            ->assertDontSee('Your official registration and Certificate of Registration are available in your Student account.');

        $this->assertTrue($learner->fresh()->hasAssignedRole('student'));
        $this->assertFalse($learner->fresh()->hasAssignedRole('applicant'));
        $this->assertSame('student', session(WorkspaceContextResolver::SessionKey));
    }

    public function test_workspace_context_resolver_entry_gate_and_multi_role_counts_handle_lifecycle_cleanly(): void
    {
        $sysadmin = $this->staff(User::StaffRoleSystemSuperAdmin);
        $resolver = app(WorkspaceContextResolver::class);

        // Student with leftover 'applicant' role and an abandoned Draft in a closed cycle sees only ['student'].
        $studentWithClosedDraft = User::factory()->create(['status' => User::StatusActive]);
        $studentWithClosedDraft->assignRole(['student', 'applicant']);
        StudentProfile::factory()->for($studentWithClosedDraft)->create(['lifecycle_status' => StudentProfile::LifecycleActive]);
        $closedCycle = AdmissionCycle::factory()->published()->create([
            'opens_at' => now()->subMonths(2),
            'closes_at' => now()->subMonth(),
            'period_ends_at' => now()->subWeek(),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $studentWithClosedDraft->id,
            'admission_cycle_id' => $closedCycle->id,
            'term_id' => $closedCycle->term_id,
            'application_state' => AdmissionApplication::StateDraft,
        ]);

        $this->assertSame(['student'], array_keys($resolver->availableContexts($studentWithClosedDraft)));

        // Active Draft in an open cycle remains available.
        $openCycle = AdmissionCycle::factory()->published()->create([
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addWeek(),
            'period_ends_at' => now()->addMonth(),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $studentWithClosedDraft->id,
            'admission_cycle_id' => $openCycle->id,
            'term_id' => $openCycle->term_id,
            'application_state' => AdmissionApplication::StateDraft,
        ]);

        $this->assertSame(['applicant', 'student'], array_keys($resolver->availableContexts($studentWithClosedDraft->fresh())));

        // ApplicantEntryGate checks assigned roles even when session context is 'applicant'.
        $dualRole = User::factory()->create(['status' => User::StatusActive]);
        $dualRole->assignRole(['applicant', User::StaffRoleRegistrar]);
        $this->actingAs($dualRole)->withSession([WorkspaceContextResolver::SessionKey => 'applicant']);

        $this->assertSame(ApplicantEntryGate::ModeHidden, app(ApplicantEntryGate::class)->entryFor($dualRole)['mode']);

        // Normally graduated student is NOT counted as multi_role; genuine multi-role staff IS counted.
        $graduatedFixture = $this->confirmedAdvisedReadyCase(amount: '0.00', noPaymentAuthority: 'NO-PAY-MULTI-01', confirmProposal: true);
        $graduatedStudent = $graduatedFixture['learner']->fresh();
        $genuineMultiRole = User::factory()->create(['status' => User::StatusActive]);
        $genuineMultiRole->assignRole([User::StaffRoleFaculty, User::StaffRoleRegistrar]);

        $baselineMultiRole = app(NavigationBadgeCounts::class)->systemAdminUsers()['multi_role'];
        $this->assertGreaterThanOrEqual(1, $baselineMultiRole);
        $this->assertFalse($graduatedStudent->hasAssignedRole('applicant'));

        $this->actingAs($sysadmin)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListUsers::class, ['queue' => 'multi-role'])
            ->assertCanSeeTableRecords([$genuineMultiRole])
            ->assertCanNotSeeTableRecords([$graduatedStudent]);
    }

    public function test_admission_deadline_status_does_not_false_expire_cleared_zero_due_or_approved_coverage_applicants(): void
    {
        $deadlines = app(AdmissionDeadlineStatus::class);

        // 1) 100% ApprovedCoverage with zero Payment rows past payment_due_at.
        $coverageFixture = $this->confirmedAdvisedReadyCase(amount: '2500.00', noPaymentAuthority: null, confirmProposal: true);
        $coverageApp = $coverageFixture['application'];
        $coverageApp->admissionCycle->update([
            'payment_due_at' => now()->subHour(),
            'period_ends_at' => now()->addMonth(),
        ]);
        $coverageCase = $coverageFixture['case']->fresh();
        $coverageCase->update([
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'officially_enrolled_at' => null,
            'student_profile_id' => null,
        ]);
        app(RecordApprovedCoverage::class)->execute(
            $coverageCase->termAccount,
            $coverageFixture['assessment']->obligations->firstOrFail(),
            [
                'category' => ApprovedCoverage::CategoryScholarship,
                'safe_source_description' => 'Full tuition scholarship',
                'authority_reference' => 'SCHOL-FULL-01',
                'authority_date' => now()->toDateString(),
                'effective_date' => now()->toDateString(),
                'amount' => '2500.00',
            ],
            $coverageFixture['accounting'],
        );

        $this->assertNull($deadlines->for($coverageApp->fresh())['status']);
        $this->assertNotContains($coverageApp->id, $deadlines->idsWith(AdmissionDeadlineStatus::Expired));

        // 2) NoPaymentRequired (zero-due assessment) with zero Payment rows past payment_due_at while awaiting confirmation.
        $zeroFixture = $this->confirmedAdvisedReadyCase(amount: '0.00', noPaymentAuthority: 'NO-PAY-DEADLINE-01', confirmProposal: false);
        $zeroApp = $zeroFixture['application'];
        $zeroApp->admissionCycle->update([
            'payment_due_at' => now()->subHour(),
            'period_ends_at' => now()->addMonth(),
        ]);

        $this->assertSame(Enrollment::OutcomeInProgress, $zeroFixture['case']->fresh()->canonical_outcome);
        $this->assertNull($deadlines->for($zeroApp->fresh())['status']);
        $this->assertNotContains($zeroApp->id, $deadlines->idsWith(AdmissionDeadlineStatus::Expired));

        // 3) TermAccount::StateCleared directly with zero Payment rows past payment_due_at.
        $clearedFixture = $this->confirmedAdvisedReadyCase(amount: '1200.00', noPaymentAuthority: null, confirmProposal: false);
        $clearedApp = $clearedFixture['application'];
        $clearedApp->admissionCycle->update([
            'payment_due_at' => now()->subHour(),
            'period_ends_at' => now()->addMonth(),
        ]);
        $clearedFixture['case']->termAccount->update(['state' => TermAccount::StateCleared]);

        $this->assertNull($deadlines->for($clearedApp->fresh())['status']);
        $this->assertTrue(app(RegistrationEntryContext::class)->forUser($clearedFixture['learner'])['enrollment'] instanceof Enrollment);

        // 4) Unpaid open account past payment_due_at still expires with KindPayment.
        $unpaidFixture = $this->confirmedAdvisedReadyCase(amount: '1800.00', noPaymentAuthority: null, confirmProposal: false);
        $unpaidApp = $unpaidFixture['application'];
        $unpaidApp->admissionCycle->update([
            'payment_due_at' => now()->subHour(),
            'period_ends_at' => now()->addMonth(),
        ]);
        $unpaidStatus = $deadlines->for($unpaidApp->fresh());
        $this->assertSame(AdmissionDeadlineStatus::Expired, $unpaidStatus['status']);
        $this->assertSame(AdmissionDeadlineStatus::KindPayment, $unpaidStatus['kind']);
    }

    /**
     * @return array{case: Enrollment, assessment: Assessment, learner: User, registrar: User, accounting: User, application: AdmissionApplication}
     */
    private function confirmedAdvisedReadyCase(string $amount, ?string $noPaymentAuthority, bool $confirmProposal): array
    {
        $base = $this->readyApplicantFixture(Enrollment::SelectionIndividuallyAdvised);
        $case = $base['case'];
        $registrar = $base['registrar'];
        $accounting = $base['accounting'];
        $section = $base['section'];
        $learner = $base['learner'];

        $proposal = app(PrepareRegistrationProposal::class)->execute($case, $registrar, [$section->id], $case->lock_version);
        app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $registrar);

        $assessment = app(RecordAuthorizedIndividualAssessment::class)->execute(
            $case->fresh(),
            $accounting,
            Assessment::CategoryIndividuallyAdvised,
            'AUTH-IND-'.strtoupper(fake()->bothify('####')),
            CarbonImmutable::now(config('app.timezone')),
            [['code' => 'ENROLLMENT', 'label' => 'Enrollment fee', 'amount' => $amount]],
            [[
                'code' => 'ENROLLMENT',
                'label' => 'Enrollment fee',
                'purpose' => 'Enrollment',
                'amount' => $amount,
                'due_at' => now()->addDay()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
            noPaymentRequiredAuthorityReference: $noPaymentAuthority,
        );

        app(IssueRegistrationProposal::class)->execute($proposal->fresh(), $registrar);

        if ($confirmProposal) {
            app(ConfirmRegistrationProposal::class)->execute($proposal->fresh(), $learner);
        }

        return [
            'case' => $case->fresh()->load(['termAccount', 'currentProposalVersion']),
            'assessment' => $assessment->fresh()->load('obligations'),
            'learner' => $learner,
            'registrar' => $registrar,
            'accounting' => $accounting,
            'application' => $base['application'],
        ];
    }

    /**
     * @return array{case: Enrollment, learner: User, registrar: User, accounting: User, application: AdmissionApplication}
     */
    private function placedStandardReadyCase(string $amount, ?string $noPaymentAuthority): array
    {
        $base = $this->readyApplicantFixture(Enrollment::SelectionStandardCurriculum, createCase: false);
        $registrar = $base['registrar'];
        $accounting = $base['accounting'];

        $plan = app(CreateFeePlanDraft::class)->execute(
            $base['program'],
            $base['term'],
            [['code' => 'ENROLLMENT', 'label' => 'Enrollment fee', 'amount' => $amount]],
            $accounting,
            obligations: [[
                'code' => 'ENROLLMENT',
                'label' => 'Enrollment fee',
                'purpose' => 'Enrollment',
                'amount' => $amount,
                'due_at' => now()->addDay()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
        );
        app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'AUTH-PLAN-'.strtoupper(fake()->bothify('####')),
            CarbonImmutable::now(config('app.timezone')),
            noPaymentRequiredAuthorityReference: $noPaymentAuthority,
        );

        $case = Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $base['learner']->id,
            'admission_application_id' => $base['application']->id,
            'term_id' => $base['term']->id,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'lock_version' => 1,
        ]);

        $proposal = app(PrepareRegistrationProposal::class)->execute($case, $registrar, [$base['section']->id], $case->lock_version);
        app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $registrar);

        return [
            'case' => $case->fresh(),
            'learner' => $base['learner'],
            'registrar' => $registrar,
            'accounting' => $accounting,
            'application' => $base['application'],
        ];
    }

    /**
     * @return array{case: ?Enrollment, learner: User, registrar: User, accounting: User, section: Section, program: Program, term: Term, application: AdmissionApplication}
     */
    private function readyApplicantFixture(string $selectionBasis, bool $createCase = true): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $program = Program::factory()->create(['code' => fake()->unique()->bothify('GRAD###'), 'is_active' => true]);
        $term = Term::factory()->create([
            'label' => fake()->unique()->bothify('1st Semester 2026-####'),
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'default_max_units' => 24,
        ]);
        $calendarPackage = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'administrative_starts_on' => now()->subMonth()->toDateString(),
            'administrative_ends_on' => now()->addMonths(3)->toDateString(),
            'classes_start_on' => now()->toDateString(),
            'classes_end_on' => now()->addMonths(2)->toDateString(),
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($calendarPackage, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addMonth()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $specification = CourseSpecification::factory()->create(['credit_units' => 3, 'state' => CourseSpecification::StateActive]);
        $entry = CurriculumEntry::factory()->for($curriculum)->create([
            'course_specification_id' => $specification->id,
            'year_level' => 'First Year',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'code' => fake()->unique()->bothify('GRAD-1?'),
            'capacity' => 30,
            'state' => Section::StateOpen,
        ]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
            'version' => 1,
        ]);
        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
            'section_id' => $section->id,
            'faculty_user_id' => $faculty->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:30:00',
        ]);

        $cycle = AdmissionCycle::factory()->published()->for($term)->create([
            'opens_at' => now()->subWeek(),
            'closes_at' => now()->addWeek(),
            'period_ends_at' => now()->addMonth(),
        ]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);

        $application = AdmissionApplication::factory()->for($cycle, 'admissionCycle')->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateAdmitted,
            'application_path' => AdmissionApplication::PathFirstYear,
        ]);
        $learner = $application->user;
        $learner->update(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $learner->assignRole('applicant');

        $requirementSet = AdmissionRequirementSet::factory()->published()->for($cycle)->create([
            'application_path' => $application->application_path,
        ]);
        $submission = ApplicationSubmissionVersion::factory()
            ->for($application, 'application')
            ->for($requirementSet, 'requirementSet')
            ->create(['submitted_by' => $learner->id]);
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

        $case = $createCase ? Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $learner->id,
            'admission_application_id' => $application->id,
            'term_id' => $term->id,
            'selection_basis' => $selectionBasis,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'lock_version' => 1,
        ]) : null;

        return [
            'case' => $case,
            'learner' => $learner,
            'registrar' => $registrar,
            'accounting' => $accounting,
            'section' => $section,
            'program' => $program,
            'term' => $term,
            'application' => $application->fresh(),
        ];
    }

    private function extractFirstWireSnapshot(string $html): string
    {
        $matched = preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
        $this->assertSame(1, $matched, 'Expected a Livewire wire:snapshot attribute on the Applicant page.');

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }
}
