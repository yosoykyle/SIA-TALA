<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Admissions\AdmissionEvidenceService;
use App\Actions\Admissions\AdmissionReviewGuard;
use App\Actions\Admissions\ChangeAdmissionApplicationLifecycle;
use App\Actions\Admissions\RecordAdmissionDecision;
use App\Actions\Admissions\RecordOfficialCredentialResult;
use App\Actions\Admissions\RecordRegistrarEnrollmentClearance;
use App\Actions\Admissions\RequestAdmissionCorrection;
use App\Actions\Admissions\ReviewPreliminaryEvidence;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\RecordAcademicException;
use App\Actions\Enrollment\RecordCourseDrop;
use App\Actions\Finance\AccountingAdjustmentService;
use App\Actions\Finance\FinancialAccommodationLifecycleService;
use App\Actions\Finance\PaymentConfirmationService;
use App\Actions\Finance\RecordApprovedCoverage;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\RecordApprovedGradeCorrection;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Models\AccountingAdjustment;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApplicationSubmissionVersion;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\CorVersion;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\DocumentEvidence;
use App\Models\Enrollment;
use App\Models\EnrollmentException;
use App\Models\FinancialAccommodation;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\IdentityMatchReview;
use App\Models\LedgerEntry;
use App\Models\OfficialCredentialResult;
use App\Models\PaymentEvidenceVersion;
use App\Models\PreliminaryEvidenceReview;
use App\Models\Program;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Policies\AdmissionApplicationPolicy;
use App\Policies\EnrollmentPolicy;
use App\Policies\FinancialAccommodationPolicy;
use App\Policies\GradeRosterRowPolicy;
use App\Support\SeparationOfDuties;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class ObjectLevelSeparationOfDutiesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');
        Mail::fake();

        foreach ([
            'applicant',
            'student',
            User::StaffRoleRegistrar,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
            User::StaffRoleAcademicHead,
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $registrar = Role::findByName(User::StaffRoleRegistrar, 'web');
        $registrar->givePermissionTo([
            Permission::findOrCreate('approve-documents', 'web'),
            Permission::findOrCreate('evaluate-transferees', 'web'),
        ]);

        $accounting = Role::findByName(User::StaffRoleAccounting, 'web');
        $accounting->givePermissionTo([
            Permission::findOrCreate('create-assessments', 'web'),
            Permission::findOrCreate('process-payments', 'web'),
            Permission::findOrCreate('post-accounting-adjustments', 'web'),
        ]);
    }

    #[Test]
    public function dual_role_applicant_registrar_is_blocked_from_all_own_admissions_actions_while_independent_registrar_succeeds(): void
    {
        $dualUser = $this->verifiedUser(['applicant', User::StaffRoleRegistrar]);
        $independentRegistrar = $this->verifiedUser([User::StaffRoleRegistrar]);

        [$application, $preDecisionReq, $postDecisionReq, $evidence] = $this->submittedApplicationFixture($dualUser);
        $identityReview = IdentityMatchReview::factory()->for($application, 'application')->create([
            'outcome' => IdentityMatchReview::OutcomePending,
        ]);

        // Self-service in applicant context remains allowed.
        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => 'applicant']);
        $policy = app(AdmissionApplicationPolicy::class);
        $this->assertTrue($policy->view($dualUser, $application));
        $this->assertTrue($policy->downloadEvidence($dualUser, $application));
        $this->assertTrue($policy->withdraw($dualUser, $application));
        $this->assertNotSame('', app(AdmissionEvidenceService::class)->contents($evidence, $dualUser));

        // Switch to registrar context: policy blocks every institutional staff ability on self-owned application.
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertTrue($policy->view($dualUser, $application));
        $this->assertFalse($policy->review($dualUser, $application));
        $this->assertFalse($policy->decide($dualUser, $application));
        $this->assertFalse($policy->resolveIdentity($dualUser, $application));
        $this->assertFalse($policy->withdraw($dualUser, $application));

        // All admissions staff actions throw AuthorizationException for self-dealing.
        $this->assertBlocksSelf(fn () => app(AdmissionReviewGuard::class)->start(
            $application,
            $dualUser,
            $application->current_submission_version_id,
        ));

        $this->assertBlocksSelf(fn () => app(ReviewPreliminaryEvidence::class)->execute(
            $evidence,
            $dualUser,
            PreliminaryEvidenceReview::ResultAccepted,
            null,
        ));

        $this->assertBlocksSelf(fn () => app(RequestAdmissionCorrection::class)->execute(
            $application,
            $dualUser,
            [['type' => ApplicationCorrectionItem::ScopeField, 'key' => 'phone', 'admission_requirement_id' => null]],
            'Self-correction attempt.',
            'Applicant',
            now()->addDay(),
            $application->current_submission_version_id,
        ));

        $this->assertBlocksSelf(fn () => app(RecordAdmissionDecision::class)->execute(
            $application,
            $dualUser,
            AdmissionDecision::DecisionAdmitted,
            'Self-approval attempt.',
            null,
            'Self-admitted explanation.',
            null,
            $application->current_submission_version_id,
        ));

        $this->assertBlocksSelf(fn () => app(ChangeAdmissionApplicationLifecycle::class)->withdrawByRegistrar(
            $application,
            $dualUser,
            'Self-registrar withdrawal.',
            'AUTH-SELF-WD',
        ));

        // Independent Registrar succeeds in starting review, reviewing evidence, deciding, and clearing.
        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $started = app(AdmissionReviewGuard::class)->start(
            $application,
            $independentRegistrar,
            $application->current_submission_version_id,
        );
        $this->assertTrue($started->reviewHasStarted());

        app(ReviewPreliminaryEvidence::class)->execute(
            $evidence,
            $independentRegistrar,
            PreliminaryEvidenceReview::ResultAccepted,
            null,
        );

        $identityReview->update(['outcome' => IdentityMatchReview::OutcomeDifferentPerson, 'resolved_at' => now(), 'resolved_by' => $independentRegistrar->id]);

        $decision = app(RecordAdmissionDecision::class)->execute(
            $started->fresh(),
            $independentRegistrar,
            AdmissionDecision::DecisionAdmitted,
            'Independent Registrar verified documents.',
            null,
            'Congratulations, you are admitted.',
            null,
            $started->current_submission_version_id,
        );

        // Dual user in registrar context is still blocked on credential results & clearance after admission.
        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        $this->assertBlocksSelf(fn () => app(RecordOfficialCredentialResult::class)->execute(
            $started->fresh(),
            $postDecisionReq,
            $dualUser,
            OfficialCredentialResult::ResultVerified,
            'CRED-SELF-001',
            'Self-verified credential.',
            'AUTH-CRED-SELF',
        ));

        $this->assertBlocksSelf(fn () => app(RecordRegistrarEnrollmentClearance::class)->execute(
            $started->fresh(),
            $dualUser,
            'Cleared',
            true,
            null,
            null,
            null,
            null,
            $decision->id,
            $started->current_submission_version_id,
        ));

        // Filament ViewAdmissionApplication hides review actions when the dual user views their own application.
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($dualUser)
            ->test(ViewAdmissionApplication::class, ['record' => $started->id])
            ->assertActionHidden('reviewApplication')
            ->assertActionHidden('admitApplication')
            ->assertActionHidden('recordEnrollmentClearance')
            ->assertActionHidden('withdraw');

        // Independent Registrar succeeds on credentials and clearance.
        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $credential = app(RecordOfficialCredentialResult::class)->execute(
            $started->fresh(),
            $postDecisionReq,
            $independentRegistrar,
            OfficialCredentialResult::ResultVerified,
            'CRED-IND-001',
            'Verified original document.',
            'AUTH-CRED-IND',
        );
        $this->assertSame(OfficialCredentialResult::ResultVerified, $credential->result);

        $clearance = app(RecordRegistrarEnrollmentClearance::class)->execute(
            $started->fresh(),
            $independentRegistrar,
            'Cleared',
            true,
            null,
            null,
            null,
            null,
            $decision->id,
            $started->current_submission_version_id,
        );
        $this->assertSame('Cleared', $clearance->result);
    }

    #[Test]
    public function admission_evidence_service_enforces_scope_for_staff_context_dual_role_users_and_preserves_applicant_self_service(): void
    {
        $dualUser = $this->verifiedUser(['applicant', User::StaffRoleRegistrar]);
        $otherApplicant = $this->verifiedUser(['applicant']);
        $evidenceService = app(AdmissionEvidenceService::class);

        [$ownDraft, $ownReq] = $this->draftApplicationFixture($dualUser);
        [$otherApp, $otherReq] = $this->submittedApplicationFixture($otherApplicant);

        // Dual user in registrar context MUST NOT upload/discard their own Draft via staff-context bypass.
        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        $this->assertBlocksSelf(fn () => $evidenceService->store(
            $ownDraft,
            $ownReq,
            $dualUser,
            UploadedFile::fake()->createWithContent('own.pdf', "%PDF-1.4\nown-staff-ctx\n%%EOF"),
        ));

        // Dual user in applicant context CAN upload & discard their own Draft evidence.
        session([WorkspaceContextResolver::SessionKey => 'applicant']);
        $stored = $evidenceService->store(
            $ownDraft,
            $ownReq,
            $dualUser,
            UploadedFile::fake()->createWithContent('own-applicant.pdf', "%PDF-1.4\nown-applicant-ctx\n%%EOF"),
        );
        $this->assertModelExists($stored);

        // Dual user in registrar context CAN assist ANOTHER applicant's unsubmitted Draft,
        // but is blocked from uploading to ANOTHER applicant's Submitted/ActionNeeded application.
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $otherApp->forceFill(['application_state' => AdmissionApplication::StateActionNeeded])->save();

        try {
            $evidenceService->store(
                $otherApp,
                $otherReq,
                $dualUser,
                UploadedFile::fake()->createWithContent('other-action.pdf', "%PDF-1.4\nother-action\n%%EOF"),
                $otherApp->currentSubmissionVersion,
            );
            $this->fail('Registrar assistance must not upload to another applicant\'s non-Draft application.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('evidence', $exception->errors());
        }
    }

    #[Test]
    public function withdrawn_application_cannot_be_reopened_after_admission_period_closes_and_dual_role_cannot_self_reopen(): void
    {
        $dualUser = $this->verifiedUser(['applicant', User::StaffRoleRegistrar]);
        $independentRegistrar = $this->verifiedUser([User::StaffRoleRegistrar]);
        [$application] = $this->submittedApplicationFixture($dualUser);

        $application->admissionCycle->forceFill([
            'period_ends_at' => now()->addDays(2),
        ])->save();

        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        app(AdmissionReviewGuard::class)->start(
            $application,
            $independentRegistrar,
            $application->current_submission_version_id,
        );

        // Applicant withdraws their own application in applicant context.
        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => 'applicant']);
        $withdrawn = app(ChangeAdmissionApplicationLifecycle::class)->withdrawByApplicant(
            $application->fresh(),
            $dualUser,
            'Applicant withdrew temporarily.',
        );
        $this->assertSame(AdmissionApplication::StateWithdrawn, $withdrawn->application_state);

        // Dual user in registrar context cannot reopen their own withdrawn application even while period is open.
        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertBlocksSelf(fn () => app(ChangeAdmissionApplicationLifecycle::class)->reopen(
            $withdrawn,
            $dualUser,
            'Self-reopen attempt.',
            'AUTH-REOPEN-SELF',
        ));

        // While period is open, independent Registrar sees the reopen button and can reopen (we test UI visibility first).
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($independentRegistrar)
            ->test(ViewAdmissionApplication::class, ['record' => $withdrawn->id])
            ->assertActionVisible('reopen');

        // Once period_ends_at has passed (Closed), ViewAdmissionApplication hides reopen and ChangeAdmissionApplicationLifecycle::reopen() rejects it.
        $application->admissionCycle->forceFill(['period_ends_at' => now()->subMinute()])->save();

        Livewire::actingAs($independentRegistrar)
            ->test(ViewAdmissionApplication::class, ['record' => $withdrawn->fresh()->id])
            ->assertActionHidden('reopen');

        try {
            app(ChangeAdmissionApplicationLifecycle::class)->reopen(
                $withdrawn->fresh(),
                $independentRegistrar,
                'Reopening after admission period ended.',
                'AUTH-REOPEN-CLOSED',
            );
            $this->fail('Withdrawn applications from a closed admission period must not be reopened.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('admission_cycle_id', $exception->errors());
        }

        $this->assertSame(AdmissionApplication::StateWithdrawn, $withdrawn->fresh()->application_state);
    }

    #[Test]
    public function dual_role_student_accounting_is_blocked_from_all_own_finance_actions_while_independent_accounting_succeeds(): void
    {
        $dualUser = $this->verifiedUser(['student', User::StaffRoleAccounting]);
        $independentAccounting = $this->verifiedUser([User::StaffRoleAccounting]);
        $fixture = $this->financeFixture($dualUser);

        $this->actingAs($dualUser);
        session([WorkspaceContextResolver::SessionKey => 'student']);
        $enrollmentPolicy = app(EnrollmentPolicy::class);
        $this->assertTrue($enrollmentPolicy->viewStatement($dualUser, $fixture['enrollment']));

        session([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting]);
        $this->assertFalse($enrollmentPolicy->assess($dualUser, $fixture['enrollment']));
        $this->assertFalse($enrollmentPolicy->confirmPayment($dualUser, $fixture['enrollment']));

        $accommodationPolicy = app(FinancialAccommodationPolicy::class);
        $this->assertFalse($accommodationPolicy->transition($dualUser, $fixture['accommodation']));

        // Self-payment confirmation, receipt verify/reject, coverage, adjustment, accommodation transition all blocked.
        $this->assertBlocksSelf(fn () => app(PaymentConfirmationService::class)->confirmManualPayment(
            enrollmentId: $fixture['enrollment']->id,
            amount: '500.00',
            channel: 'cash',
            paymentReference: 'SELF-PAY-001',
            actor: $dualUser,
            confirmedAt: CarbonImmutable::now(),
            orNumber: 'OR-SELF-001',
        ));

        $this->assertBlocksSelf(fn () => app(ReviewPaymentEvidence::class)->verify(
            $fixture['evidence'],
            $dualUser,
            '1000.00',
            'EXT-SELF-001',
        ));

        $this->assertBlocksSelf(fn () => app(ReviewPaymentEvidence::class)->reject(
            $fixture['evidence'],
            $dualUser,
            'Self-reject receipt.',
        ));

        $this->assertBlocksSelf(fn () => app(RecordApprovedCoverage::class)->execute(
            $fixture['termAccount'],
            $fixture['obligation'],
            [
                'category' => ApprovedCoverage::CategoryScholarship,
                'safe_source_description' => 'Self-granted scholarship',
                'authority_reference' => 'COV-SELF-001',
                'authority_date' => now()->toDateString(),
                'effective_date' => now()->toDateString(),
                'amount' => '500.00',
            ],
            $dualUser,
        ));

        $this->assertBlocksSelf(fn () => app(AccountingAdjustmentService::class)->post([
            'student_profile_id' => $fixture['profile']->id,
            'term_id' => $fixture['term']->id,
            'enrollment_id' => $fixture['enrollment']->id,
            'adjustment_type' => AccountingAdjustment::TypeStudentAccountCredit,
            'amount' => '500.00',
            'reason' => 'Self-applied credit adjustment attempt.',
            'evidence_reference' => 'ADJ-SELF-001',
        ], $dualUser));

        $this->assertBlocksSelf(fn () => app(FinancialAccommodationLifecycleService::class)->transition(
            $fixture['accommodation'],
            FinancialAccommodation::StatusActive,
            'Self-activation of financial accommodation.',
            $dualUser,
        ));

        // Second independent Accounting staff member succeeds across every Finance operation.
        $this->actingAs($independentAccounting);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting]);
        $this->assertTrue($enrollmentPolicy->assess($independentAccounting, $fixture['enrollment']));
        $this->assertTrue($enrollmentPolicy->confirmPayment($independentAccounting, $fixture['enrollment']));
        $this->assertTrue($accommodationPolicy->transition($independentAccounting, $fixture['accommodation']));

        $coverage = app(RecordApprovedCoverage::class)->execute(
            $fixture['termAccount'],
            $fixture['obligation'],
            [
                'category' => ApprovedCoverage::CategoryScholarship,
                'safe_source_description' => 'Independent scholarship',
                'authority_reference' => 'COV-IND-001',
                'authority_date' => now()->toDateString(),
                'effective_date' => now()->toDateString(),
                'amount' => '500.00',
            ],
            $independentAccounting,
        );
        $this->assertSame('500.00', (string) $coverage->amount);

        $payment = app(ReviewPaymentEvidence::class)->verify(
            $fixture['evidence'],
            $independentAccounting,
            '500.00',
            'EXT-IND-001',
        );
        $this->assertSame('500.00', (string) $payment->amount);

        $manual = app(PaymentConfirmationService::class)->confirmManualPayment(
            enrollmentId: $fixture['enrollment']->id,
            amount: '500.00',
            channel: 'cash',
            paymentReference: 'IND-PAY-001',
            actor: $independentAccounting,
            confirmedAt: CarbonImmutable::now(),
            orNumber: 'OR-IND-001',
        );
        $this->assertArrayHasKey('payment_id', $manual);

        $adjustment = app(AccountingAdjustmentService::class)->post([
            'student_profile_id' => $fixture['profile']->id,
            'term_id' => $fixture['term']->id,
            'enrollment_id' => $fixture['enrollment']->id,
            'adjustment_type' => AccountingAdjustment::TypeStudentAccountCredit,
            'amount' => '100.00',
            'reason' => 'Independent approved credit adjustment.',
            'evidence_reference' => 'ADJ-IND-001',
        ], $independentAccounting);
        $this->assertArrayHasKey('adjustment_id', $adjustment);

        $transitioned = app(FinancialAccommodationLifecycleService::class)->transition(
            $fixture['accommodation'],
            FinancialAccommodation::StatusActive,
            'Independent Accounting approved accommodation.',
            $independentAccounting,
        );
        $this->assertSame(FinancialAccommodation::StatusActive, $transitioned->status);
    }

    #[Test]
    public function dual_role_student_faculty_and_student_registrar_are_blocked_from_self_grading_exceptions_and_drops(): void
    {
        $dualFacultyStudent = $this->verifiedUser(['student', User::StaffRoleFaculty]);
        $dualRegistrarStudent = $this->verifiedUser(['student', User::StaffRoleRegistrar]);
        $independentFaculty = $this->verifiedUser([User::StaffRoleFaculty]);
        $independentRegistrar = $this->verifiedUser([User::StaffRoleRegistrar]);

        // Test Faculty+Student on a shared roster containing BOTH the dual user AND another student.
        $facultyFixture = $this->gradesAndEnrollmentFixture(
            studentUser: $dualFacultyStudent,
            designatedFaculty: $dualFacultyStudent,
            registrar: $independentRegistrar,
            withExtraPeerStudent: true,
        );

        $this->actingAs($dualFacultyStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $rowPolicy = app(GradeRosterRowPolicy::class);
        $this->assertFalse($rowPolicy->update($dualFacultyStudent, $facultyFixture['ownRow']));
        $this->assertTrue($rowPolicy->update($dualFacultyStudent, $facultyFixture['peerRow']));

        $this->assertBlocksSelf(fn () => app(SaveGradeRosterDraft::class)->execute(
            $facultyFixture['roster'],
            [
                ['id' => $facultyFixture['ownRow']->id, 'final_result' => '1.00', 'inc_completion_note' => null],
                ['id' => $facultyFixture['peerRow']->id, 'final_result' => '1.50', 'inc_completion_note' => null],
            ],
            $facultyFixture['roster']->lock_version,
            $facultyFixture['roster']->membership_signature,
            $dualFacultyStudent,
        ));

        $this->assertBlocksSelf(fn () => app(SubmitGradeRoster::class)->execute(
            $facultyFixture['roster']->fresh(),
            $dualFacultyStudent,
        ));

        // Reassign the section to independent Faculty: independent Faculty can save & submit the roster.
        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        app(ManageTeachingAssignment::class)->designate(
            $facultyFixture['section'],
            $independentFaculty,
            $independentRegistrar,
            'REASSIGN-SOD-001',
        );
        $reassignedRoster = app(SynchronizeOfficialGradeRoster::class)->execute($facultyFixture['section'], $independentRegistrar);

        $this->actingAs($independentFaculty);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $saved = app(SaveGradeRosterDraft::class)->execute(
            $reassignedRoster,
            [
                ['id' => $facultyFixture['ownRow']->id, 'final_result' => '1.50', 'inc_completion_note' => null],
                ['id' => $facultyFixture['peerRow']->id, 'final_result' => '1.75', 'inc_completion_note' => null],
            ],
            $reassignedRoster->lock_version,
            $reassignedRoster->membership_signature,
            $independentFaculty,
        );
        $submitted = app(SubmitGradeRoster::class)->execute($saved, $independentFaculty);
        $this->assertSame(GradeRoster::StateSubmitted, $submitted->state);

        // Now test Registrar+Student on their own enrollment, course drop, academic exception, roster release, and grade correction!
        $regFixture = $this->gradesAndEnrollmentFixture(
            studentUser: $dualRegistrarStudent,
            designatedFaculty: $independentFaculty,
            registrar: $independentRegistrar,
            withExtraPeerStudent: true,
        );
        $this->actingAs($independentFaculty);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $regSaved = app(SaveGradeRosterDraft::class)->execute(
            $regFixture['roster'],
            [
                ['id' => $regFixture['ownRow']->id, 'final_result' => '1.75', 'inc_completion_note' => null],
                ['id' => $regFixture['peerRow']->id, 'final_result' => '2.00', 'inc_completion_note' => null],
            ],
            $regFixture['roster']->lock_version,
            $regFixture['roster']->membership_signature,
            $independentFaculty,
        );
        $regSubmitted = app(SubmitGradeRoster::class)->execute($regSaved, $independentFaculty);

        $this->actingAs($dualRegistrarStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        $enrollmentPolicy = app(EnrollmentPolicy::class);
        $this->assertFalse($enrollmentPolicy->markHardCopyReceived($dualRegistrarStudent, $regFixture['enrollment']));
        $this->assertFalse($enrollmentPolicy->confirmPlacement($dualRegistrarStudent, $regFixture['enrollment']));
        $this->assertFalse($enrollmentPolicy->refreshGates($dualRegistrarStudent, $regFixture['enrollment']));
        $this->assertFalse($enrollmentPolicy->officiallyEnroll($dualRegistrarStudent, $regFixture['enrollment']));

        $this->assertBlocksSelf(fn () => app(RecordAcademicException::class)->record(
            $regFixture['enrollment'],
            [
                'exception_type' => EnrollmentException::TypePrerequisite,
                'target_term_offering_id' => $regFixture['offering']->id,
                'original_rule' => 'IT101 prerequisite',
                'authority' => 'REG-SELF-EXC',
                'reason' => 'Self-approved prerequisite waiver.',
                'evidence_reference' => 'MEMO-SELF-EXC',
                'expires_at' => now()->addDays(10)->toDateTimeString(),
            ],
            $dualRegistrarStudent,
        ));

        $this->assertBlocksSelf(fn () => app(RecordCourseDrop::class)->execute(
            $regFixture['enrollment'],
            $regFixture['dropCourse'],
            $dualRegistrarStudent,
            'Self-approved course drop.',
        ));

        $this->assertBlocksSelf(fn () => app(PostAndReleaseGradeRoster::class)->execute(
            $regSubmitted->fresh(),
            $dualRegistrarStudent,
        ));

        // Independent Registrar releases the roster, then dual Registrar+Student is STILL blocked from grade correction & INC resolution on their own row.
        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $released = app(PostAndReleaseGradeRoster::class)->execute($regSubmitted->fresh(), $independentRegistrar);
        $this->assertSame(GradeRoster::StateReleased, $released->state);

        $ownReleasedRow = $regFixture['ownRow']->fresh();
        $this->actingAs($dualRegistrarStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertFalse($rowPolicy->recordCorrection($dualRegistrarStudent, $ownReleasedRow));

        $this->assertBlocksSelf(fn () => app(RecordApprovedGradeCorrection::class)->execute(
            $ownReleasedRow,
            '1.00',
            'Self-grade correction attempt.',
            $dualRegistrarStudent,
        ));

        // Independent Registrar succeeds on grade correction, academic exception, and course drop.
        $this->actingAs($independentRegistrar);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        $corrected = app(RecordApprovedGradeCorrection::class)->execute(
            $ownReleasedRow,
            '1.25',
            'Independent approved correction.',
            $independentRegistrar,
        );
        $this->assertSame('1.25', $corrected->current_outcome_code);

        $exceptionRecord = app(RecordAcademicException::class)->record(
            $regFixture['enrollment'],
            [
                'exception_type' => EnrollmentException::TypePrerequisite,
                'target_term_offering_id' => $regFixture['offering']->id,
                'original_rule' => 'IT101 prerequisite',
                'authority' => 'REG-IND-EXC',
                'reason' => 'Independent approved prerequisite waiver.',
                'evidence_reference' => 'MEMO-IND-EXC',
                'expires_at' => now()->addDays(10)->toDateTimeString(),
            ],
            $independentRegistrar,
        );
        $this->assertSame(EnrollmentException::StateActive, $exceptionRecord->state);

        // Add a fresh unreleased course enrollment so RecordCourseDrop can drop one while leaving another active.
        $dropRecord = app(RecordCourseDrop::class)->execute(
            $regFixture['enrollment'],
            $regFixture['dropCourse'],
            $independentRegistrar,
            'Independent Registrar approved course drop.',
        );
        $this->assertSame('AccountingReviewPending', $dropRecord->finance_state);

        // Policy resolveInc blocks self-owned INC row while permitting independent Registrar.
        $ownReleasedRow->update(['current_outcome_code' => 'INC', 'current_outcome_category' => GradeRosterRow::CategoryIncomplete]);
        $this->actingAs($dualRegistrarStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertFalse($rowPolicy->resolveInc($dualRegistrarStudent, $ownReleasedRow->fresh()));
        $this->actingAs($independentRegistrar);
        $this->assertTrue($rowPolicy->resolveInc($independentRegistrar, $ownReleasedRow->fresh()));

        // Inactive/dropped membership row (`is_current_membership = false`) belonging to the Faculty/Registrar does NOT block grading peers.
        $inactiveSection = Section::factory()->for($regFixture['offering'], 'termOffering')->create(['state' => Section::StateOpen]);
        $peerUser2 = $this->verifiedUser(['student']);
        $peerProfile2 = StudentProfile::factory()->for($peerUser2)->for($regFixture['enrollment']->studentProfile->program)->for($regFixture['enrollment']->studentProfile->curriculumVersion)->create();
        $peerEnrollment2 = Enrollment::factory()->for($peerProfile2)->for($regFixture['term'])->create([
            'credential_user_id' => $peerUser2->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $peerCourse2 = CourseEnrollment::query()->create([
            'enrollment_id' => $peerEnrollment2->id,
            'term_offering_id' => $regFixture['offering']->id,
            'section_id' => $inactiveSection->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);
        $droppedFacultySelfCourse = CourseEnrollment::query()->create([
            'enrollment_id' => $facultyFixture['enrollment']->id,
            'term_offering_id' => $regFixture['offering']->id,
            'section_id' => $inactiveSection->id,
            'status' => CourseEnrollment::StatusDropped,
            'is_current' => false,
            'units_snapshot' => '3.00',
            'added_at' => now()->subDays(5),
            'dropped_at' => now()->subDay(),
        ]);
        $droppedRegistrarSelfCourse = CourseEnrollment::query()->create([
            'enrollment_id' => $regFixture['enrollment']->id,
            'term_offering_id' => $regFixture['offering']->id,
            'section_id' => $inactiveSection->id,
            'status' => CourseEnrollment::StatusDropped,
            'is_current' => false,
            'units_snapshot' => '3.00',
            'added_at' => now()->subDays(5),
            'dropped_at' => now()->subDay(),
        ]);
        app(ManageTeachingAssignment::class)->designate($inactiveSection, $dualFacultyStudent, $independentRegistrar, 'ASSIGN-INACTIVE-SOD');
        $inactiveRoster = app(SynchronizeOfficialGradeRoster::class)->execute($inactiveSection, $independentRegistrar);
        GradeRosterRow::query()->create([
            'grade_roster_id' => $inactiveRoster->id,
            'course_enrollment_id' => $droppedFacultySelfCourse->id,
            'is_current_membership' => false,
            'row_revision' => 0,
        ]);
        GradeRosterRow::query()->create([
            'grade_roster_id' => $inactiveRoster->id,
            'course_enrollment_id' => $droppedRegistrarSelfCourse->id,
            'is_current_membership' => false,
            'row_revision' => 0,
        ]);
        $activePeerRow = $inactiveRoster->rows()->where('course_enrollment_id', $peerCourse2->id)->firstOrFail();

        $this->actingAs($dualFacultyStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $savedInactiveRoster = app(SaveGradeRosterDraft::class)->execute(
            $inactiveRoster->fresh(),
            [['id' => $activePeerRow->id, 'final_result' => '1.75', 'inc_completion_note' => null]],
            $inactiveRoster->fresh()->lock_version,
            $inactiveRoster->fresh()->membership_signature,
            $dualFacultyStudent,
        );
        $submittedInactiveRoster = app(SubmitGradeRoster::class)->execute($savedInactiveRoster, $dualFacultyStudent);
        $this->assertSame(GradeRoster::StateSubmitted, $submittedInactiveRoster->state);

        $this->actingAs($dualRegistrarStudent);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $releasedInactiveRoster = app(PostAndReleaseGradeRoster::class)->execute($submittedInactiveRoster->fresh(), $dualRegistrarStudent);
        $this->assertSame(GradeRoster::StateReleased, $releasedInactiveRoster->state);
    }

    /** @param list<string> $roles */
    private function verifiedUser(array $roles): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($roles);

        return $user;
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

    /** @return array{AdmissionApplication, AdmissionRequirement} */
    private function draftApplicationFixture(User $applicant): array
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(14),
            'correction_closes_at' => now()->addDays(21),
            'period_ends_at' => now()->addDays(30),
        ]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true]);
        $set = AdmissionRequirementSet::factory()->for($cycle)->create([
            'application_path' => AdmissionApplication::PathFirstYear,
        ]);
        $req = AdmissionRequirement::factory()->for($set, 'requirementSet')->create([
            'requires_preliminary_evidence' => true,
            'due_stage' => AdmissionRequirement::DuePreliminaryReview,
        ]);
        $set->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'effective_at' => now()->subMinute(),
            'published_at' => now()->subMinute(),
        ]);
        $application = AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateDraft,
            'current_submission_version_id' => null,
            'privacy_notice_reference' => $cycle->privacy_notice_reference,
            'privacy_acknowledged_at' => now(),
        ]);

        return [$application, $req];
    }

    /** @return array{AdmissionApplication, AdmissionRequirement, AdmissionRequirement, DocumentEvidence} */
    private function submittedApplicationFixture(User $applicant): array
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(14),
            'correction_closes_at' => now()->addDays(21),
            'period_ends_at' => now()->addDays(30),
        ]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true]);
        $set = AdmissionRequirementSet::factory()->for($cycle)->create([
            'application_path' => AdmissionApplication::PathFirstYear,
        ]);
        $preReq = AdmissionRequirement::factory()->for($set, 'requirementSet')->create([
            'requires_preliminary_evidence' => true,
            'due_stage' => AdmissionRequirement::DuePreliminaryReview,
        ]);
        $postReq = AdmissionRequirement::factory()->for($set, 'requirementSet')->create([
            'requires_preliminary_evidence' => false,
            'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
            'official_submission_method' => AdmissionRequirement::SubmissionInPerson,
        ]);
        $set->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'effective_at' => now()->subMinute(),
            'published_at' => now()->subMinute(),
        ]);
        $application = AdmissionApplication::factory()->submitted()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'privacy_notice_reference' => $cycle->privacy_notice_reference,
            'privacy_acknowledged_at' => now(),
        ]);
        $version = ApplicationSubmissionVersion::factory()
            ->for($application, 'application')
            ->for($set, 'requirementSet')
            ->create(['submitted_by' => $applicant->id]);
        $application->forceFill(['current_submission_version_id' => $version->id])->save();

        $path = "admission-applications/{$application->id}/requirements/{$preReq->id}/copy.pdf";
        Storage::disk('local')->put($path, "%PDF-1.4\nsynthetic\n%%EOF");
        $evidence = DocumentEvidence::factory()->canonical($application, $preReq, $version)->create([
            'disk' => 'local',
            'path' => $path,
            'uploaded_by' => $applicant->id,
        ]);

        return [$application->fresh(), $preReq, $postReq, $evidence];
    }

    /**
     * @return array{
     *     profile: StudentProfile,
     *     term: Term,
     *     enrollment: Enrollment,
     *     termAccount: TermAccount,
     *     obligation: AssessmentObligation,
     *     evidence: PaymentEvidenceVersion,
     *     accommodation: FinancialAccommodation
     * }
     */
    private function financeFixture(User $studentUser): array
    {
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $profile = StudentProfile::factory()->for($studentUser)->for($program)->for($curriculum)->create();
        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $studentUser->id,
            'status' => 'pending_payment',
        ]);
        $termAccount = TermAccount::query()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'state' => TermAccount::StateOpen,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $termAccount->id,
            'total' => '2000.00',
            'subtotal' => '2000.00',
            'required_downpayment' => '1000.00',
        ]);
        $obligation = AssessmentObligation::query()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'DOWNPAYMENT',
            'label' => 'Enrollment downpayment',
            'purpose' => 'Enrollment',
            'amount' => '2000.00',
            'due_at' => now()->addDays(7),
            'required_for_enrollment' => true,
        ]);
        LedgerEntry::query()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'direction' => LedgerEntry::DirectionCharge,
            'category' => 'assessment',
            'amount' => '2000.00',
            'source_type' => Assessment::class,
            'source_id' => $assessment->id,
            'description' => 'Active assessment charge',
            'posted_at' => now()->subHour(),
            'state' => 'posted',
        ]);
        $evidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $termAccount->id,
            'assessment_id' => $assessment->id,
            'obligation_snapshot' => [['id' => $obligation->id]],
            'claimed_amount' => '500.00',
            'channel' => 'gcash_manual',
            'paid_at' => now()->subMinutes(15),
            'payment_reference' => 'RCPT-SOD-'.fake()->unique()->numerify('######'),
            'submitted_by' => $studentUser->id,
            'submitted_at' => now()->subMinutes(10),
        ]);
        $accommodation = FinancialAccommodation::query()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'balance_snapshot' => '2000.00',
            'covered_amount' => '1000.00',
            'basis' => FinancialAccommodation::BasisInstitutionalAccommodation,
            'certification_reference' => 'CERT-SOD-001',
            'authority' => 'ACC-SOD-001',
            'recorded_by' => $studentUser->id,
            'status' => FinancialAccommodation::StatusPending,
            'effective_from' => now()->toDateString(),
            'expires_on' => now()->addMonth()->toDateString(),
        ]);

        return [
            'profile' => $profile,
            'term' => $term,
            'enrollment' => $enrollment,
            'termAccount' => $termAccount,
            'obligation' => $obligation,
            'evidence' => $evidence,
            'accommodation' => $accommodation,
        ];
    }

    /**
     * @return array{
     *     term: Term,
     *     offering: TermOffering,
     *     section: Section,
     *     enrollment: Enrollment,
     *     dropCourse: CourseEnrollment,
     *     roster: GradeRoster,
     *     ownRow: GradeRosterRow,
     *     peerRow: ?GradeRosterRow
     * }
     */
    private function gradesAndEnrollmentFixture(
        User $studentUser,
        User $designatedFaculty,
        User $registrar,
        bool $withExtraPeerStudent = false,
    ): array {
        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(2)->toDateString(),
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        foreach ([
            TermCalendarWindow::TypeEnrollment,
            TermCalendarWindow::TypeCourseDrop,
            TermCalendarWindow::TypeGradeEntry,
        ] as $windowType) {
            TermCalendarWindow::factory()->for($package, 'package')->create([
                'window_type' => $windowType,
                'opens_on' => now()->subDay()->toDateString(),
                'closes_on' => now()->addDays(10)->toDateString(),
                'cutoff_at' => '23:59:59',
            ]);
        }

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course1 = Course::factory()->create();
        $spec1 = CourseSpecification::factory()->for($course1)->create(['state' => CourseSpecification::StateActive]);
        $entry1 = CurriculumEntry::factory()->for($curriculum)->for($spec1, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry1, 'curriculumEntry')->create();
        $section = Section::factory()->for($offering, 'termOffering')->create(['state' => Section::StateOpen]);

        $course2 = Course::factory()->create();
        $spec2 = CourseSpecification::factory()->for($course2)->create(['state' => CourseSpecification::StateActive]);
        $entry2 = CurriculumEntry::factory()->for($curriculum)->for($spec2, 'courseSpecification')->create();
        $dropOffering = TermOffering::factory()->for($term)->for($entry2, 'curriculumEntry')->create();
        $dropSection = Section::factory()->for($dropOffering, 'termOffering')->create(['state' => Section::StateOpen]);

        $profile = StudentProfile::factory()->for($studentUser)->for($program)->for($curriculum)->create();
        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $studentUser->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
            'lock_version' => 1,
        ]);
        $termAccount = TermAccount::query()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'state' => TermAccount::StateCleared,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $termAccount->id,
        ]);

        $gradedCourse = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);
        $dropCourse = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $dropOffering->id,
            'section_id' => $dropSection->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);

        $cor = CorVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'assessment_id' => $assessment->id,
            'snapshot' => [
                'courses' => [
                    ['course_enrollment_id' => $gradedCourse->id],
                    ['course_enrollment_id' => $dropCourse->id],
                ],
            ],
        ]);
        $enrollment->update(['current_cor_version_id' => $cor->id]);

        $peerRow = null;
        $peerCourse = null;
        if ($withExtraPeerStudent) {
            $peerUser = $this->verifiedUser(['student']);
            $peerProfile = StudentProfile::factory()->for($peerUser)->for($program)->for($curriculum)->create();
            $peerEnrollment = Enrollment::factory()->for($peerProfile)->for($term)->create([
                'credential_user_id' => $peerUser->id,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'officially_enrolled_at' => now(),
            ]);
            $peerCourse = CourseEnrollment::query()->create([
                'enrollment_id' => $peerEnrollment->id,
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'status' => CourseEnrollment::StatusActive,
                'is_current' => true,
                'units_snapshot' => '3.00',
                'added_at' => now(),
            ]);
        }

        app(ManageTeachingAssignment::class)->designate($section, $designatedFaculty, $registrar, 'ASSIGN-SOD-'.fake()->unique()->numerify('####'));
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);

        $ownRow = $roster->rows()->where('course_enrollment_id', $gradedCourse->id)->firstOrFail();
        if ($peerCourse !== null) {
            $peerRow = $roster->rows()->where('course_enrollment_id', $peerCourse->id)->firstOrFail();
        }

        return [
            'term' => $term,
            'offering' => $offering,
            'section' => $section,
            'enrollment' => $enrollment->fresh(),
            'dropCourse' => $dropCourse->fresh(),
            'roster' => $roster->fresh(),
            'ownRow' => $ownRow,
            'peerRow' => $peerRow,
        ];
    }
}
