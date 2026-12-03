<?php

namespace Tests\Feature\Admissions;

use App\Actions\Admissions\AdmissionReviewGuard;
use App\Actions\Admissions\ChangeAdmissionApplicationLifecycle;
use App\Actions\Admissions\DiscardAdmissionApplication;
use App\Actions\Admissions\ExtendAdmissionDeadline;
use App\Actions\Admissions\RecordAdmissionDecision;
use App\Actions\Admissions\RequestAdmissionCorrection;
use App\Actions\Admissions\SaveAdmissionApplication;
use App\Actions\Admissions\SubmitAdmissionApplication;
use App\Actions\Applicants\ApplicantEntryGate;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\CancelRegistrationCase;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Enrollment\ReopenRegistrationCase;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Filament\Applicant\Pages\Application;
use App\Filament\Applicant\Pages\Dashboard as ApplicantDashboard;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApplicationSubmissionVersion;
use App\Models\DocumentEvidence;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\PreliminaryEvidenceReview;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use App\Support\AdmissionEvidenceViewer;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ApplicantBugHuntRegressionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('applicant', 'web');
        Role::findOrCreate('student', 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web')->givePermissionTo(
            Permission::findOrCreate('approve-documents', 'web'),
        );

        Mail::fake();
    }

    public function test_start_registration_blocks_expired_payment_deadline_and_recovers_after_readmit(): void
    {
        [$application, $applicant, $registrar, $term] = $this->readyApplicantWithOpenEnrollmentWindow([
            'payment_due_at' => now()->subHour(),
            'period_ends_at' => now()->addMonth(),
        ]);

        $starter = app(StartRegistrationCase::class);

        foreach ([
            ['actor' => $applicant, 'method' => Enrollment::StartSelfService, 'authority' => null],
            ['actor' => $registrar, 'method' => Enrollment::StartRegistrarAssisted, 'authority' => null],
            ['actor' => $registrar, 'method' => Enrollment::StartLateAuthority, 'authority' => 'MEMO-LATE-01'],
        ] as $attempt) {
            try {
                $starter->forReadyApplicant($application->fresh(), $term, $attempt['actor'], $attempt['method'], $attempt['authority']);
                $this->fail("Expected {$attempt['method']} start to be blocked when payment deadline has expired.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('application', $exception->errors());
            }
        }

        $this->assertSame(0, Enrollment::query()->where('admission_application_id', $application->id)->count());

        $entryContext = app(RegistrationEntryContext::class)->forUser($applicant);
        $this->assertFalse($entryContext['can_start']);
        $this->assertNotNull($entryContext['reason']);

        app(ExtendAdmissionDeadline::class)->execute(
            $application->fresh(),
            $registrar,
            AdmissionDeadlineStatus::KindPayment,
            now()->addWeek(),
            'Applicant confirmed payment schedule with Admissions.',
        );

        $recoveredContext = app(RegistrationEntryContext::class)->forUser($applicant);
        $this->assertTrue($recoveredContext['can_start']);
        $this->assertNull($recoveredContext['reason']);

        $enrollment = $starter->forReadyApplicant($application->fresh(), $term, $applicant);
        $this->assertModelExists($enrollment);
        $this->assertSame($application->id, $enrollment->admission_application_id);
    }

    public function test_start_registration_blocks_closed_admission_period(): void
    {
        [$application, $applicant, $registrar, $term] = $this->readyApplicantWithOpenEnrollmentWindow([
            'period_ends_at' => now()->subMinute(),
        ]);

        $starter = app(StartRegistrationCase::class);

        foreach ([
            ['actor' => $applicant, 'method' => Enrollment::StartSelfService, 'authority' => null],
            ['actor' => $registrar, 'method' => Enrollment::StartRegistrarAssisted, 'authority' => null],
            ['actor' => $registrar, 'method' => Enrollment::StartLateAuthority, 'authority' => 'MEMO-LATE-02'],
        ] as $attempt) {
            try {
                $starter->forReadyApplicant($application->fresh(), $term, $attempt['actor'], $attempt['method'], $attempt['authority']);
                $this->fail("Expected {$attempt['method']} start to be blocked when admission period is closed.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('application', $exception->errors());
            }
        }

        $this->assertSame(0, Enrollment::query()->where('admission_application_id', $application->id)->count());

        $entryContext = app(RegistrationEntryContext::class)->forUser($applicant);
        $this->assertFalse($entryContext['can_start']);
        $this->assertNotNull($entryContext['reason']);
    }

    public function test_reopen_registration_case_blocks_expired_and_closed_applications(): void
    {
        [$application, $applicant, $registrar, $term] = $this->readyApplicantWithOpenEnrollmentWindow([
            'payment_due_at' => now()->addWeek(),
            'period_ends_at' => now()->addMonth(),
        ]);

        $enrollment = app(StartRegistrationCase::class)->forReadyApplicant($application, $term, $applicant);
        $cancelled = app(CancelRegistrationCase::class)->execute($enrollment, $applicant, 'Cancelled temporarily.');

        $application->admissionCycle->update(['payment_due_at' => now()->subHour()]);

        try {
            app(ReopenRegistrationCase::class)->execute($cancelled->fresh(), $registrar, 'Reopen after expiry.');
            $this->fail('Reopening must be blocked when originating application payment deadline has expired.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('case', $exception->errors());
            $this->assertSame(Enrollment::OutcomeCancelledByLearner, $cancelled->fresh()->canonical_outcome);
        }

        $application->admissionCycle->update([
            'payment_due_at' => null,
            'period_ends_at' => now()->subMinute(),
        ]);

        try {
            app(ReopenRegistrationCase::class)->execute($cancelled->fresh(), $registrar, 'Reopen after close.');
            $this->fail('Reopening must be blocked when originating admission period is closed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('case', $exception->errors());
            $this->assertSame(Enrollment::OutcomeCancelledByLearner, $cancelled->fresh()->canonical_outcome);
        }
    }

    public function test_existing_in_progress_registration_case_remains_accessible_after_payment_deadline_expiry(): void
    {
        [$application, $applicant, , $term] = $this->readyApplicantWithOpenEnrollmentWindow([
            'payment_due_at' => now()->addWeek(),
            'period_ends_at' => now()->addMonth(),
        ]);

        $enrollment = app(StartRegistrationCase::class)->forReadyApplicant($application, $term, $applicant);
        $application->admissionCycle->update(['payment_due_at' => now()->subHour()]);

        $context = app(RegistrationEntryContext::class)->forUser($applicant);
        $this->assertTrue($enrollment->is($context['enrollment']));
        $this->assertFalse($context['can_start']);
        $this->assertNull($context['reason']);

        $retried = app(StartRegistrationCase::class)->forReadyApplicant($application->fresh(), $term, $applicant);
        $this->assertTrue($enrollment->is($retried));
    }

    public function test_preliminary_evidence_required_at_enrollment_readiness_still_gates_preliminary_review_and_admission(): void
    {
        [$application, $requirement, $registrar] = $this->submittedApplicationWithRequirement(
            requiresPreliminaryEvidence: true,
            dueStage: AdmissionRequirement::DueEnrollmentReadiness,
        );

        $this->assertFalse(app(ReadyApplicantProjectionQuery::class)->preliminaryReviewIsComplete($application));

        try {
            app(RecordAdmissionDecision::class)->execute(
                $application->fresh(),
                $registrar,
                AdmissionDecision::DecisionAdmitted,
                'Attempted admit before preliminary copy review.',
                null,
                'Admitted.',
            );
            $this->fail('Admitted must be blocked until every requires_preliminary_evidence copy is accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('preliminary_evidence', $exception->errors());
            $this->assertSame(AdmissionApplication::StateSubmitted, $application->fresh()->application_state);
            $this->assertSame(0, $application->decisions()->count());
        }

        $evidence = DocumentEvidence::factory()->canonical($application, $requirement)->create();
        PreliminaryEvidenceReview::factory()->create([
            'document_evidence_id' => $evidence->id,
            'reviewed_by' => $registrar->id,
            'result' => PreliminaryEvidenceReview::ResultAccepted,
            'reviewed_at' => now(),
        ]);

        $this->assertTrue(app(ReadyApplicantProjectionQuery::class)->preliminaryReviewIsComplete($application->fresh()));

        $decision = app(RecordAdmissionDecision::class)->execute(
            $application->fresh(),
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'Accepted preliminary copy.',
            null,
            'Welcome to Servitech.',
        );
        $this->assertSame(AdmissionDecision::DecisionAdmitted, $decision->decision);
    }

    public function test_non_upload_requirement_at_preliminary_stage_does_not_block_preliminary_review_or_admission(): void
    {
        [$application, , $registrar] = $this->submittedApplicationWithRequirement(
            requiresPreliminaryEvidence: false,
            dueStage: AdmissionRequirement::DuePreliminaryReview,
        );

        $this->assertTrue(app(ReadyApplicantProjectionQuery::class)->preliminaryReviewIsComplete($application));

        $decision = app(RecordAdmissionDecision::class)->execute(
            $application->fresh(),
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'No online upload required.',
            null,
            'Admitted for paper submission.',
        );
        $this->assertSame(AdmissionDecision::DecisionAdmitted, $decision->decision);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function nonBlockingRegistrationOutcomes(): array
    {
        return [
            'cancelled by learner' => [Enrollment::OutcomeCancelledByLearner, true],
            'cancelled by registrar' => [Enrollment::OutcomeCancelledByRegistrar, true],
            'cancelled generic' => [Enrollment::OutcomeCancelled, true],
            'not enrolled' => [Enrollment::OutcomeNotEnrolled, false],
        ];
    }

    #[DataProvider('nonBlockingRegistrationOutcomes')]
    public function test_cancelled_and_not_enrolled_registration_cases_do_not_block_application_withdrawal(string $outcome, bool $hasCancelledAt): void
    {
        [$application, $applicant, $registrar, $term] = $this->readyApplicantWithOpenEnrollmentWindow();

        $case = Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $applicant->id,
            'admission_application_id' => $application->id,
            'term_id' => $term->id,
            'canonical_outcome' => $outcome,
            'status' => $hasCancelledAt ? 'cancelled' : 'not_enrolled',
            'cancelled_at' => $hasCancelledAt ? now() : null,
        ]);

        $this->assertFalse(app(ReadyApplicantProjectionQuery::class)->registrationHasStarted($application));

        $withdrawn = app(ChangeAdmissionApplicationLifecycle::class)->withdrawByApplicant(
            $application->fresh(),
            $applicant,
            'Decided to defer enrollment.',
        );

        $this->assertSame(AdmissionApplication::StateWithdrawn, $withdrawn->application_state);

        try {
            app(ReopenRegistrationCase::class)->execute($case->fresh(), $registrar, 'Attempt reopen after withdrawal.');
            $this->fail('A cancelled case cannot be reopened after its originating application is withdrawn.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('case', $exception->errors());
        }
    }

    /** @return array<string, array{0: string}> */
    public static function blockingRegistrationOutcomes(): array
    {
        return [
            'in progress' => [Enrollment::OutcomeInProgress],
            'officially enrolled' => [Enrollment::OutcomeOfficiallyEnrolled],
        ];
    }

    #[DataProvider('blockingRegistrationOutcomes')]
    public function test_active_and_officially_enrolled_registration_cases_still_block_application_withdrawal(string $outcome): void
    {
        [$application, $applicant, , $term] = $this->readyApplicantWithOpenEnrollmentWindow();

        Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $applicant->id,
            'admission_application_id' => $application->id,
            'term_id' => $term->id,
            'canonical_outcome' => $outcome,
            'status' => $outcome === Enrollment::OutcomeOfficiallyEnrolled ? 'officially_enrolled' : 'pending_review',
            'officially_enrolled_at' => $outcome === Enrollment::OutcomeOfficiallyEnrolled ? now() : null,
            'cancelled_at' => null,
        ]);

        $this->assertTrue(app(ReadyApplicantProjectionQuery::class)->registrationHasStarted($application));

        try {
            app(ChangeAdmissionApplicationLifecycle::class)->withdrawByApplicant($application->fresh(), $applicant, 'Withdraw attempt.');
            $this->fail("Expected {$outcome} registration case to block withdrawal.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('registration', $exception->errors());
            $this->assertSame(AdmissionApplication::StateAdmitted, $application->fresh()->application_state);
        }
    }

    public function test_closed_admission_period_locks_edit_resubmit_and_withdrawal_while_preserving_draft_discard(): void
    {
        [$submitted, , $registrar] = $this->submittedApplicationWithRequirement(
            requiresPreliminaryEvidence: false,
            dueStage: AdmissionRequirement::DueEnrollmentReadiness,
            startReview: false,
        );
        $applicant = $submitted->user;
        $submitted->admissionCycle->update(['period_ends_at' => now()->subMinute()]);

        try {
            app(SaveAdmissionApplication::class)->execute(
                $applicant,
                $submitted->admissionCycle->fresh(),
                ['phone' => '09171234567', 'accuracy_declared' => true],
                $submitted->fresh(),
                expectedSubmissionVersionId: $submitted->current_submission_version_id,
            );
            $this->fail('Editing a Closed Submitted application must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application_state', $exception->errors());
        }

        try {
            app(ChangeAdmissionApplicationLifecycle::class)->withdrawByApplicant($submitted->fresh(), $applicant, 'Too late.');
            $this->fail('Withdrawing a Closed application must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application_state', $exception->errors());
            $this->assertSame(AdmissionApplication::StateSubmitted, $submitted->fresh()->application_state);
        }

        $submitted->admissionCycle->update(['period_ends_at' => now()->addDay()]);
        app(AdmissionReviewGuard::class)->start($submitted->fresh(), $registrar, $submitted->current_submission_version_id);
        app(RequestAdmissionCorrection::class)->execute(
            $submitted->fresh(),
            $registrar,
            [['type' => ApplicationCorrectionItem::ScopeField, 'key' => 'phone', 'admission_requirement_id' => null]],
            'Fix phone number.',
            'Applicant',
            now()->addHour(),
        );
        $submitted->admissionCycle->update(['period_ends_at' => now()->subMinute()]);

        try {
            app(SubmitAdmissionApplication::class)->execute($submitted->fresh(), $applicant);
            $this->fail('Resubmitting a Closed ActionNeeded application must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application_state', $exception->errors());
            $this->assertSame(AdmissionApplication::StateActionNeeded, $submitted->fresh()->application_state);
        }

        $draftOwner = User::factory()->create(['status' => User::StatusActive]);
        $draftOwner->assignRole('applicant');
        $closedCycle = AdmissionCycle::factory()->published()->create([
            'term_id' => Term::factory()->create(['state' => Term::StateActive])->id,
            'opens_at' => now()->subWeeks(2),
            'closes_at' => now()->subWeek(),
            'correction_closes_at' => now()->subDays(3),
            'period_ends_at' => now()->subMinute(),
        ]);
        $draft = AdmissionApplication::factory()->create([
            'user_id' => $draftOwner->id,
            'admission_cycle_id' => $closedCycle->id,
            'term_id' => $closedCycle->term_id,
            'application_state' => AdmissionApplication::StateDraft,
            'current_submission_version_id' => null,
        ]);

        app(DiscardAdmissionApplication::class)->execute($draft, $draftOwner);
        $this->assertModelMissing($draft);
    }

    public function test_transferee_with_not_issued_lrn_can_complete_lrn_only_correction(): void
    {
        [$application, , $registrar] = $this->submittedApplicationWithRequirement(
            requiresPreliminaryEvidence: false,
            dueStage: AdmissionRequirement::DueEnrollmentReadiness,
            path: AdmissionApplication::PathTransferee,
        );
        $application->update([
            'lrn_availability' => 'NotIssued',
            'lrn' => null,
            'credential_basis' => AdmissionApplication::CredentialTransfer,
        ]);
        $applicant = $application->user;

        $request = app(RequestAdmissionCorrection::class)->execute(
            $application->fresh(),
            $registrar,
            [['type' => ApplicationCorrectionItem::ScopeField, 'key' => 'lrn', 'admission_requirement_id' => null]],
            'Provide your 12-digit LRN.',
            'Applicant',
            now()->addDay(),
        );

        $scopeKeys = $request->items->where('scope_type', ApplicationCorrectionItem::ScopeField)->pluck('scope_key')->all();
        $this->assertContains('lrn', $scopeKeys);
        $this->assertContains('lrn_availability', $scopeKeys);

        $saved = app(SaveAdmissionApplication::class)->execute(
            $applicant,
            $application->admissionCycle,
            ['lrn' => '123456789012', 'lrn_availability' => 'Provided'],
            $application->fresh(),
            expectedSubmissionVersionId: $application->current_submission_version_id,
        );

        $this->assertSame('123456789012', $saved->lrn);
        $this->assertSame('Provided', $saved->lrn_availability);

        // Legacy active correction with ONLY lrn in DB items still allows lrn_availability update.
        $request->items()->where('scope_key', 'lrn_availability')->delete();
        $savedLegacy = app(SaveAdmissionApplication::class)->execute(
            $applicant,
            $application->admissionCycle,
            ['lrn' => '987654321098', 'lrn_availability' => 'Provided'],
            $application->fresh(),
            expectedSubmissionVersionId: $application->current_submission_version_id,
        );
        $this->assertSame('987654321098', $savedLegacy->lrn);
        $this->assertSame('Provided', $savedLegacy->lrn_availability);
    }

    public function test_redirect_graduated_applicant_middleware_preserves_dual_role_staff_session_and_redirects_graduated_student(): void
    {
        $dualRole = User::factory()->create(['status' => User::StatusActive]);
        $dualRole->assignRole([User::StaffRoleRegistrar, 'student']);
        StudentProfile::factory()->create(['user_id' => $dualRole->id, 'lifecycle_status' => StudentProfile::LifecycleActive]);

        $response = $this->actingAs($dualRole)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get('/applicant');

        $response->assertForbidden();
        $this->assertSame(User::StaffRoleRegistrar, session(WorkspaceContextResolver::SessionKey));

        $graduated = User::factory()->create(['status' => User::StatusActive]);
        $graduated->assignRole(['applicant', 'student']);
        StudentProfile::factory()->create(['user_id' => $graduated->id, 'lifecycle_status' => StudentProfile::LifecycleActive]);

        $graduatedResponse = $this->actingAs($graduated)
            ->withSession([WorkspaceContextResolver::SessionKey => 'applicant'])
            ->get('/applicant');

        $graduatedResponse->assertRedirect('/student');
        $this->assertSame('student', session(WorkspaceContextResolver::SessionKey));
    }

    public function test_applicant_entry_gate_and_apply_route_allow_second_open_cycle_and_clear_stale_program_session(): void
    {
        $termA = Term::factory()->create(['state' => Term::StateActive]);
        $termB = Term::factory()->create(['state' => Term::StateActive]);
        $programA = Program::factory()->create(['is_active' => true]);
        $programB = Program::factory()->create(['is_active' => true]);

        $cycleA = AdmissionCycle::factory()->published()->create([
            'term_id' => $termA->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addWeek(),
            'correction_closes_at' => now()->addWeeks(2),
        ]);
        $cycleA->programs()->attach($programA->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);
        AdmissionRequirementSet::factory()->published()->create(['admission_cycle_id' => $cycleA->id, 'application_path' => AdmissionCycle::PathFirstYear]);

        $cycleB = AdmissionCycle::factory()->published()->create([
            'term_id' => $termB->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addWeek(),
            'correction_closes_at' => now()->addWeeks(2),
        ]);
        $cycleB->programs()->attach($programB->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);
        AdmissionRequirementSet::factory()->published()->create(['admission_cycle_id' => $cycleB->id, 'application_path' => AdmissionCycle::PathFirstYear]);

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        AdmissionApplication::factory()->submitted()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycleA->id,
            'term_id' => $termA->id,
            'program_id' => $programA->id,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);

        $gate = app(ApplicantEntryGate::class);
        $this->assertSame(ApplicantEntryGate::ModeView, $gate->entryFor($applicant, $programA->id)['mode']);
        $this->assertSame(ApplicantEntryGate::ModeStart, $gate->entryFor($applicant, $programB->id)['mode']);

        $this->actingAs($applicant)
            ->get(route('public.apply', ['program' => $programB->id]))
            ->assertRedirect(Application::getUrl(['program' => $programB->id], panel: 'applicant'));

        auth()->logout();
        $this->flushSession();
        $this->get(route('public.apply', ['program' => $programB->id]))
            ->assertRedirect(route('filament.applicant.auth.register'))
            ->assertSessionHas('public_entry.program_id', $programB->id);

        $this->get(route('public.apply'))
            ->assertRedirect(route('filament.applicant.auth.register'))
            ->assertSessionMissing('public_entry.program_id')
            ->assertSessionMissing('url.intended');
    }

    public function test_admission_evidence_viewer_rejects_unsaved_evidence_and_escapes_aria_label(): void
    {
        $requirement = new AdmissionRequirement(['label' => 'ALS "A&E" Certificate']);
        $missing = new DocumentEvidence;
        $missing->exists = false;
        $missing->id = null;
        $missing->setRelation('admissionRequirement', $requirement);

        $action = AdmissionEvidenceViewer::privateCopyName(
            AdmissionEvidenceViewer::configure(Action::make('viewCopy'), fn (): DocumentEvidence => $missing),
            fn (): DocumentEvidence => $missing,
        );

        $this->assertSame(e('View ALS "A&E" Certificate private copy'), $action->getExtraAttributes()['aria-label']);

        try {
            $action->getModalContent();
            $this->fail('Unsaved DocumentEvidence must abort with 404 instead of throwing a route generation error.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    /**
     * @param  array<string, mixed>  $cycleAttributes
     * @return array{0: AdmissionApplication, 1: User, 2: User, 3: Term}
     */
    private function readyApplicantWithOpenEnrollmentWindow(array $cycleAttributes = []): array
    {
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
        ]);
        $package = TermCalendarPackage::factory()->create([
            'term_id' => $term->id,
            'state' => TermCalendarPackage::StateActive,
            'recorded_by' => $registrar->id,
            'activated_at' => now()->subDay(),
        ]);
        TermCalendarWindow::factory()->create([
            'term_calendar_package_id' => $package->id,
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeek()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'opens_at' => now()->subWeek(),
            'closes_at' => now()->addWeek(),
            'correction_closes_at' => now()->addWeeks(2),
            ...$cycleAttributes,
        ]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);

        $set = AdmissionRequirementSet::factory()->create([
            'admission_cycle_id' => $cycle->id,
            'application_path' => AdmissionApplication::PathFirstYear,
        ]);
        AdmissionRequirement::factory()->create([
            'admission_requirement_set_id' => $set->id,
            'requires_preliminary_evidence' => false,
            'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
        ]);
        $set->update(['state' => AdmissionRequirementSet::StatePublished, 'published_at' => now()->subDay(), 'effective_at' => now()->subDay()]);

        $application = AdmissionApplication::factory()->submitted()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_path' => AdmissionApplication::PathFirstYear,
            'application_state' => AdmissionApplication::StateAdmitted,
        ]);
        $version = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_set_id' => $set->id,
            'submitted_by' => $applicant->id,
            'snapshot' => ['term_id' => $term->id, 'program_id' => $program->id],
        ]);
        $application->update(['current_submission_version_id' => $version->id]);
        AdmissionDecision::factory()->create([
            'admission_application_id' => $application->id,
            'application_submission_version_id' => $version->id,
            'decision' => AdmissionDecision::DecisionAdmitted,
            'decided_by' => $registrar->id,
        ]);
        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($application->fresh())->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $registrar->id,
        ]);
        PublishedTimetableVersion::factory()->for($term)->create([
            'published_by' => $registrar->id,
        ]);
        FeePlan::factory()->create([
            'program_id' => $program->id,
            'term_id' => $term->id,
            'version' => 1,
            'state' => FeePlan::StatePublished,
            'authority_reference' => 'SYN-BUG-HUNT-FEE-PLAN-'.$term->id,
            'published_by' => $registrar->id,
            'published_at' => now(),
            'created_by' => $registrar->id,
        ]);

        return [$application->fresh(), $applicant, $registrar, $term];
    }

    public function test_applicant_dashboard_uses_warning_visual_tone_when_enrollment_setup_is_pending(): void
    {
        [$application, $applicant, , $term] = $this->readyApplicantWithOpenEnrollmentWindow([
            'period_ends_at' => now()->addMonth(),
        ]);

        FeePlan::query()
            ->where('term_id', $term->id)
            ->where('program_id', $application->program_id)
            ->delete();

        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $component = Livewire::actingAs($applicant)->test(ApplicantDashboard::class);
        $instance = $component->instance();

        $prompt = $instance->nextPrompt($application->fresh());
        $visual = $instance->statusVisual($application->fresh());

        $this->assertSame('warning', $prompt['tone']);
        $this->assertSame('Waiting for setup', $prompt['badge']);
        $this->assertSame('warning', $visual['tone']);
        $component->assertSee('Enrollment dates are open')
            ->assertSee('Waiting for setup');
    }

    /** @return array{0: AdmissionApplication, 1: AdmissionRequirement, 2: User} */
    private function submittedApplicationWithRequirement(
        bool $requiresPreliminaryEvidence,
        string $dueStage,
        string $path = AdmissionApplication::PathFirstYear,
        bool $startReview = true,
    ): array {
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addWeek(),
            'correction_closes_at' => now()->addWeeks(2),
        ]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);

        $set = AdmissionRequirementSet::factory()->create([
            'admission_cycle_id' => $cycle->id,
            'application_path' => $path,
        ]);
        $requirement = AdmissionRequirement::factory()->create([
            'admission_requirement_set_id' => $set->id,
            'label' => 'PSA birth certificate',
            'requires_preliminary_evidence' => $requiresPreliminaryEvidence,
            'due_stage' => $dueStage,
        ]);
        $set->update(['state' => AdmissionRequirementSet::StatePublished, 'published_at' => now()->subMinute(), 'effective_at' => now()->subMinute()]);

        $application = AdmissionApplication::factory()->submitted()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_path' => $path,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);
        $version = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_set_id' => $set->id,
            'submitted_by' => $applicant->id,
            'snapshot' => ['term_id' => $term->id, 'program_id' => $program->id],
        ]);
        $application->update(['current_submission_version_id' => $version->id]);

        if ($startReview) {
            app(AdmissionReviewGuard::class)->start($application->fresh(), $registrar, $version->id);
        }

        return [$application->fresh(), $requirement, $registrar];
    }
}
