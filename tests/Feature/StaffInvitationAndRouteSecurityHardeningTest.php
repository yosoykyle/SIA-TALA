<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\SystemAdministration\StaffInvitationService;
use App\Actions\SystemAdministration\UserAccessService;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Pages\Auth\StaffActivation;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\Assessment;
use App\Models\CorVersion;
use App\Models\CourseEnrollment;
use App\Models\DocumentEvidence;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffInvitationAndRouteSecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', ...User::staffRoleNames()] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public function test_invite_blocks_unverified_self_registered_applicant_account_to_prevent_squatter_password_hijack(): void
    {
        Notification::fake();
        $actor = $this->administrator();

        $squatter = User::factory()->unverified()->create([
            'email' => 'incoming.registrar@example.test',
            'password' => Hash::make('squatter attacker passphrase 2026'),
            'status' => User::StatusActive,
            'name' => null,
            'first_name' => null,
            'last_name' => null,
        ]);
        $squatter->assignRole('applicant');

        try {
            app(StaffInvitationService::class)->invite($actor, [
                'email' => 'incoming.registrar@example.test',
                'first_name' => 'Incoming',
                'last_name' => 'Registrar',
                'roles' => [User::StaffRoleRegistrar],
            ]);
            $this->fail('Unverified applicant accounts must never be invited or hijacked as Staff.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
            $this->assertStringContainsString('unverified', $exception->errors()['email'][0]);
        }

        Notification::assertNothingSent();
        $this->assertSame(0, $squatter->staffInvitations()->count());
        $this->assertFalse($squatter->fresh()->isStaffCapable());
        $this->assertNull($squatter->fresh()->email_verified_at);
    }

    public function test_invite_blocks_disabled_account_and_activation_blocks_disabled_account(): void
    {
        Notification::fake();
        $actor = $this->administrator();

        $disabled = User::factory()->create([
            'email' => 'disabled.staff@example.test',
            'status' => User::StatusDisabled,
        ]);
        $disabled->assignRole('student');

        try {
            app(StaffInvitationService::class)->invite($actor, [
                'email' => 'disabled.staff@example.test',
                'first_name' => 'Disabled',
                'last_name' => 'User',
                'roles' => [User::StaffRoleFaculty],
            ]);
            $this->fail('Disabled accounts must not be invited without reactivation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
            $this->assertStringContainsString('disabled', $exception->errors()['email'][0]);
        }

        $activeUser = User::factory()->create([
            'email' => 'later.disabled@example.test',
            'status' => User::StatusActive,
        ]);
        $activeUser->assignRole('student');

        $result = app(StaffInvitationService::class)->invite($actor, [
            'email' => 'later.disabled@example.test',
            'first_name' => 'Later',
            'last_name' => 'Disabled',
            'roles' => [User::StaffRoleFaculty],
        ]);

        app(UserAccessService::class)->disable(
            $actor,
            $activeUser,
            'Account suspended before staff activation completed.',
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::withQueryParams(['token' => $result->plainTextToken])
            ->test(StaffActivation::class, ['invitation' => $result->invitation])
            ->assertSet('isUsable', false);

        try {
            app(StaffInvitationService::class)->activate($result->invitation, $result->plainTextToken, null, now());
            $this->fail('Disabled account must not activate a pending staff invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }

        $this->assertSame(User::StatusDisabled, $activeUser->fresh()->status);
        $this->assertFalse($activeUser->fresh()->isStaffCapable());
        $this->assertNull($result->invitation->fresh()->accepted_at);
    }

    #[DataProvider('blockingApplicationStates')]
    public function test_invite_blocks_verified_account_with_active_in_progress_application(string $state): void
    {
        Notification::fake();
        $actor = $this->administrator();

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $cycle = AdmissionCycle::factory()->published()->create([
            'opens_at' => now()->subDays(5),
            'closes_at' => now()->addDays(10),
            'period_ends_at' => now()->addDays(20),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $cycle->term_id,
            'application_state' => $state,
        ]);

        try {
            app(StaffInvitationService::class)->invite($actor, [
                'email' => $applicant->email,
                'first_name' => 'Active',
                'last_name' => 'Applicant',
                'roles' => [User::StaffRoleRegistrar],
            ]);
            $this->fail("Active {$state} application must block Staff invitation.");
        } catch (ValidationException $exception) {
            $this->assertSame(
                'This account has an active admission application. Complete enrollment or withdraw the application before granting Staff access.',
                $exception->errors()['email'][0] ?? null,
            );
        }

        Notification::assertNothingSent();
        $this->assertSame(0, $applicant->staffInvitations()->count());
    }

    /** @return array<string, array{string}> */
    public static function blockingApplicationStates(): array
    {
        return [
            'Draft' => [AdmissionApplication::StateDraft],
            'Submitted' => [AdmissionApplication::StateSubmitted],
            'ActionNeeded' => [AdmissionApplication::StateActionNeeded],
            'Admitted' => [AdmissionApplication::StateAdmitted],
        ];
    }

    public function test_invite_permits_verified_former_applicants_with_terminal_or_enrolled_applications(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $service = app(StaffInvitationService::class);

        // 1. NotAdmitted
        $notAdmitted = User::factory()->create(['status' => User::StatusActive]);
        $notAdmitted->assignRole('applicant');
        $openCycle = AdmissionCycle::factory()->published()->create([
            'opens_at' => now()->subDays(5),
            'closes_at' => now()->addDays(5),
            'period_ends_at' => now()->addDays(20),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $notAdmitted->id,
            'admission_cycle_id' => $openCycle->id,
            'term_id' => $openCycle->term_id,
            'application_state' => AdmissionApplication::StateNotAdmitted,
        ]);
        $this->assertNotNull($service->invite($actor, $this->invitePayload($notAdmitted->email)));

        // 2. Withdrawn
        $withdrawn = User::factory()->create(['status' => User::StatusActive]);
        $withdrawn->assignRole('applicant');
        AdmissionApplication::factory()->create([
            'user_id' => $withdrawn->id,
            'admission_cycle_id' => $openCycle->id,
            'term_id' => $openCycle->term_id,
            'application_state' => AdmissionApplication::StateWithdrawn,
        ]);
        $this->assertNotNull($service->invite($actor, $this->invitePayload($withdrawn->email)));

        // 3. Closed (period_ends_at in past)
        $closed = User::factory()->create(['status' => User::StatusActive]);
        $closed->assignRole('applicant');
        $closedCycle = AdmissionCycle::factory()->published()->create([
            'opens_at' => now()->subDays(30),
            'closes_at' => now()->subDays(10),
            'period_ends_at' => now()->subDay(),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $closed->id,
            'admission_cycle_id' => $closedCycle->id,
            'term_id' => $closedCycle->term_id,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);
        $this->assertNotNull($service->invite($actor, $this->invitePayload($closed->email)));

        // 4. Expired (Admitted with requirements_due_at in the past)
        $expired = User::factory()->create(['status' => User::StatusActive]);
        $expired->assignRole('applicant');
        AdmissionApplication::factory()->create([
            'user_id' => $expired->id,
            'admission_cycle_id' => $openCycle->id,
            'term_id' => $openCycle->term_id,
            'application_state' => AdmissionApplication::StateAdmitted,
            'requirements_due_at' => now()->subDay(),
        ]);
        $this->assertNotNull($service->invite($actor, $this->invitePayload($expired->email)));

        // 5. Officially enrolled student whose Admitted application was finalized
        $enrolled = User::factory()->create(['status' => User::StatusActive]);
        $enrolled->assignRole(['student']);
        $studentProfile = StudentProfile::factory()->for($enrolled)->create();
        $admittedApp = AdmissionApplication::factory()->create([
            'user_id' => $enrolled->id,
            'admission_cycle_id' => $openCycle->id,
            'term_id' => $openCycle->term_id,
            'application_state' => AdmissionApplication::StateAdmitted,
        ]);
        Enrollment::factory()->create([
            'student_profile_id' => $studentProfile->id,
            'credential_user_id' => $enrolled->id,
            'admission_application_id' => $admittedApp->id,
            'term_id' => $openCycle->term_id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
            'officially_enrolled_at' => now()->subDay(),
        ]);
        $this->assertNotNull($service->invite($actor, $this->invitePayload($enrolled->email)));
    }

    public function test_invite_supersedes_prior_pending_invitations_and_backfills_blank_user_name(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $service = app(StaffInvitationService::class);

        $unnamedApplicant = User::factory()->create([
            'name' => '',
            'first_name' => null,
            'middle_name' => null,
            'last_name' => null,
            'email' => 'unnamed.learner@example.test',
        ]);
        $unnamedApplicant->assignRole('applicant');

        $first = $service->invite($actor, [
            'email' => 'unnamed.learner@example.test',
            'first_name' => 'Elena',
            'last_name' => 'Navarro',
            'roles' => [User::StaffRoleFaculty],
        ]);

        $unnamedApplicant->refresh();
        $this->assertSame('Elena', $unnamedApplicant->first_name);
        $this->assertSame('Navarro', $unnamedApplicant->last_name);
        $this->assertSame('Elena Navarro', $unnamedApplicant->name);
        $this->assertSame('Elena Navarro', UsersTable::displayName($unnamedApplicant));

        $second = $service->invite($actor, [
            'email' => 'unnamed.learner@example.test',
            'first_name' => 'Elena',
            'last_name' => 'Navarro',
            'roles' => [User::StaffRoleRegistrar],
        ]);

        $this->assertSame($second->invitation->id, $first->invitation->fresh()->superseded_by_id);
        $this->assertFalse($service->isUsable($first->invitation->fresh(), $first->plainTextToken, now()));
        $this->assertTrue($service->isUsable($second->invitation->fresh(), $second->plainTextToken, now()));

        // Re-inviting a brand-new StatusInvitationPending account (unverified, null password) is also permitted and supersedes prior link.
        $pendingFirst = $service->invite($actor, $this->invitePayload('brand.new.staff@example.test'));
        $pendingSecond = $service->invite($actor, $this->invitePayload('brand.new.staff@example.test'));
        $this->assertSame($pendingSecond->invitation->id, $pendingFirst->invitation->fresh()->superseded_by_id);
    }

    public function test_staff_activation_skips_password_inputs_and_preserves_existing_password(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $service = app(StaffInvitationService::class);

        $existingPassword = 'existing student passphrase 2026';
        $student = User::factory()->create([
            ...User::staffNamePayload('Clara', null, 'Reyes'),
            'email' => 'clara.student@example.test',
            'password' => Hash::make($existingPassword),
            'status' => User::StatusActive,
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->for($student)->create();

        $result = $service->invite($actor, [
            'email' => 'clara.student@example.test',
            'first_name' => 'Clara',
            'last_name' => 'Reyes',
            'roles' => [User::StaffRoleFaculty],
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        RateLimiter::clear('livewire-rate-limiter:'.sha1(StaffActivation::class.'|activate|127.0.0.1'));

        Livewire::withQueryParams(['token' => $result->plainTextToken])
            ->test(StaffActivation::class, ['invitation' => $result->invitation])
            ->assertSet('isUsable', true)
            ->assertSet('requiresPassword', false)
            ->assertSee('Your existing Servitech password stays unchanged. Confirm below to activate Staff access and set up your authenticator app.')
            ->assertSee('Confirm and activate account')
            ->assertDontSee('autocomplete="new-password"', false)
            ->assertDontSee('Confirm password')
            ->call('activate')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));

        $student->refresh();
        $this->assertTrue(Hash::check($existingPassword, (string) $student->password));
        $this->assertTrue($student->hasAssignedRole(User::StaffRoleFaculty));
        $this->assertTrue($student->hasAssignedRole('student'));
        $this->assertSame(User::StatusActive, $student->status);
        $this->assertNotNull($result->invitation->fresh()->accepted_at);
    }

    public function test_change_staff_roles_allows_revoking_final_staff_role_for_dual_role_learners_only(): void
    {
        $admin = $this->administrator();
        $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $admin->saveAppAuthenticationRecoveryCodes(['admin-code']);
        $service = app(UserAccessService::class);

        $dualStudent = User::factory()->create(['status' => User::StatusVerificationRequired]);
        $dualStudent->assignRole(['student', User::StaffRoleRegistrar]);
        StudentProfile::factory()->for($dualStudent)->create();

        $service->changeStaffRoles(
            $admin,
            $dualStudent,
            [],
            'Student assistant term ended; returning account to student-only access.',
        );

        $dualStudent->refresh();
        $this->assertFalse($dualStudent->isStaffCapable());
        $this->assertTrue($dualStudent->hasAssignedRole('student'));
        $this->assertSame(User::StatusActive, $dualStudent->status);

        // Dual-role applicant via ViewUser editRoleAndDetails modal.
        $dualApplicant = User::factory()->create(['status' => User::StatusActive]);
        $dualApplicant->assignRole(['applicant', User::StaffRoleFaculty]);

        $this->actingAs($admin)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewUser::class, ['record' => $dualApplicant->getRouteKey()])
            ->callAction('editRoleAndDetails', data: [
                'roles' => [],
                'reason' => 'Returning account to applicant-only workspace access.',
            ])
            ->assertHasNoActionErrors();

        $this->assertFalse($dualApplicant->fresh()->isStaffCapable());
        $this->assertTrue($dualApplicant->fresh()->hasAssignedRole('applicant'));

        // Staff-only accounts must never be reduced to zero roles.
        $staffOnly = User::factory()->create(['status' => User::StatusActive]);
        $staffOnly->assignRole(User::StaffRoleFaculty);

        try {
            $service->changeStaffRoles(
                $admin,
                $staffOnly,
                [],
                'Invalid attempt to leave staff-only account without any role.',
            );
            $this->fail('Staff-only account must retain at least one Staff role.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('roles', $exception->errors());
        }

        $this->assertTrue($staffOnly->fresh()->hasAssignedRole(User::StaffRoleFaculty));
    }

    public function test_reactivate_restores_accurate_lifecycle_status(): void
    {
        Notification::fake();
        $admin = $this->administrator();
        $accessService = app(UserAccessService::class);
        $inviteService = app(StaffInvitationService::class);

        // 1. Pending invitation (password === null && active invitation) -> StatusInvitationPending
        $inviteResult = $inviteService->invite($admin, $this->invitePayload('pending.disabled@example.test'));
        $pendingUser = $inviteResult->invitation->user;
        $accessService->disable($admin, $pendingUser, 'Temporarily pausing pending staff onboarding.');
        $reactivatedPending = $accessService->reactivate($admin, $pendingUser->fresh(), 'Resuming pending staff onboarding.');
        $this->assertSame(User::StatusInvitationPending, $reactivatedPending->status);

        // 2. Verified Staff without confirmed MFA -> StatusActive (MFA remains gated by EnsureStaffMfaIsEnabled)
        $noMfaStaff = User::factory()->create(['status' => User::StatusActive]);
        $noMfaStaff->assignRole(User::StaffRoleFaculty);
        $accessService->disable($admin, $noMfaStaff, 'Temporarily disabling before MFA enrollment.');
        $reactivatedNoMfa = $accessService->reactivate($admin, $noMfaStaff->fresh(), 'Restoring access for MFA enrollment.');
        $this->assertSame(User::StatusActive, $reactivatedNoMfa->status);

        // 2b. Unverified email account -> StatusVerificationRequired
        $unverifiedApplicant = User::factory()->unverified()->create(['status' => User::StatusVerificationRequired]);
        $unverifiedApplicant->assignRole('applicant');
        $accessService->disable($admin, $unverifiedApplicant, 'Temporarily disabling unverified applicant account.');
        $reactivatedUnverified = $accessService->reactivate($admin, $unverifiedApplicant->fresh(), 'Restoring unverified applicant account.');
        $this->assertSame(User::StatusVerificationRequired, $reactivatedUnverified->status);

        // 3. MFA-enrolled staff -> StatusActive
        $mfaStaff = User::factory()->create(['status' => User::StatusActive]);
        $mfaStaff->assignRole(User::StaffRoleFaculty);
        $mfaStaff->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $mfaStaff->saveAppAuthenticationRecoveryCodes(['staff-code']);
        $accessService->disable($admin, $mfaStaff, 'Temporary administrative leave suspension.');
        $reactivatedMfaStaff = $accessService->reactivate($admin, $mfaStaff->fresh(), 'Returning from administrative leave.');
        $this->assertSame(User::StatusActive, $reactivatedMfaStaff->status);
    }

    public function test_users_table_send_recovery_link_is_hidden_for_disabled_accounts_and_dispatches_via_broker(): void
    {
        Notification::fake();
        $admin = $this->administrator();
        $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $admin->saveAppAuthenticationRecoveryCodes(['admin-code']);

        $disabledUser = User::factory()->create([
            'email' => 'disabled.recovery@example.test',
            'status' => User::StatusDisabled,
            'password' => Hash::make('existing passphrase 2026'),
        ]);
        $disabledUser->assignRole('applicant');

        $activeApplicant = User::factory()->create([
            'email' => 'active.recovery@example.test',
            'status' => User::StatusActive,
            'password' => Hash::make('existing passphrase 2026'),
        ]);
        $activeApplicant->assignRole('applicant');

        $this->actingAs($admin)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewUser::class, ['record' => $disabledUser->getRouteKey()])
            ->assertActionHidden('sendRecoveryLink');

        Livewire::test(ListUsers::class)
            ->assertTableActionHidden('sendRecoveryLink', $disabledUser)
            ->assertTableActionVisible('sendRecoveryLink', $activeApplicant)
            ->callAction(TestAction::make('sendRecoveryLink')->table($activeApplicant))
            ->assertHasNoActionErrors()
            ->assertNotified('Password reset link sent');

        Notification::assertSentToTimes($activeApplicant, ResetPasswordNotification::class, 1);
        Notification::assertNothingSentTo($disabledUser);
    }

    public function test_contextual_filament_login_does_not_set_workspace_context_before_email_verification(): void
    {
        $applicant = User::factory()->unverified()->create([
            'password' => Hash::make('valid applicant passphrase 2026'),
            'status' => User::StatusActive,
        ]);
        $applicant->assignRole('applicant');

        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        Livewire::test(ContextualLogin::class)
            ->set('data.email', $applicant->email)
            ->set('data.password', 'valid applicant passphrase 2026')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(route('filament.applicant.auth.email-verification.prompt'));

        $this->assertAuthenticatedAs($applicant);
        $this->assertFalse(session()->has(WorkspaceContextResolver::SessionKey));

        auth()->logout();
        session()->flush();

        $student = User::factory()->unverified()->create([
            'password' => Hash::make('valid student passphrase 2026'),
            'status' => User::StatusActive,
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->for($student)->create();

        Filament::setCurrentPanel(Filament::getPanel('student'));

        Livewire::test(ContextualLogin::class)
            ->set('data.email', $student->email)
            ->set('data.password', 'valid student passphrase 2026')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(route('filament.student.auth.email-verification.prompt'));

        $this->assertAuthenticatedAs($student);
        $this->assertFalse(session()->has(WorkspaceContextResolver::SessionKey));
    }

    public function test_private_web_routes_block_unenrolled_staff_mfa_and_unverified_users_while_allowing_verified_learners_and_mfa_staff(): void
    {
        Storage::fake('local');

        $unenrolledStaff = User::factory()->create(['status' => User::StatusVerificationRequired]);
        $unenrolledStaff->assignRole([User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleFaculty]);

        $mfaStaff = User::factory()->create(['status' => User::StatusActive]);
        $mfaStaff->assignRole([User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleFaculty]);
        $mfaStaff->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $mfaStaff->saveAppAuthenticationRecoveryCodes(['staff-code']);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole(['student', 'applicant']);
        $studentProfile = StudentProfile::factory()->for($studentUser)->create();
        $photoPath = 'profile-photos/'.$studentUser->id.'/student.png';
        Storage::disk('local')->put($photoPath, UploadedFile::fake()->image('student.png', 100, 100)->get());
        $studentUser->forceFill(['avatar_path' => $photoPath])->save();

        $unverifiedApplicant = User::factory()->unverified()->create(['status' => User::StatusActive]);
        $unverifiedApplicant->assignRole('applicant');

        $year = AcademicYear::factory()->create();
        $term = Term::factory()->for($year)->create(['state' => Term::StateActive]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle = AdmissionCycle::factory()->for($term)->published()->create();
        $application = AdmissionApplication::factory()->create([
            'user_id' => $studentUser->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateAdmitted,
        ]);
        $evidence = DocumentEvidence::factory()->create([
            'admission_application_id' => $application->id,
        ]);
        $enrollment = Enrollment::factory()->for($studentProfile)->for($term)->create([
            'credential_user_id' => $studentUser->id,
            'admission_application_id' => $application->id,
            'status' => 'officially_enrolled',
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $cor = CorVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 1,
        ]);
        $enrollment->update(['current_cor_version_id' => $cor->id]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
        ]);
        $paymentEvidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
        ]);
        $offering = TermOffering::factory()->for($term)->create();
        $section = Section::factory()->for($offering, 'termOffering')->create();
        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'faculty_user_id' => $mfaStaff->id,
        ]);
        $courseEnrollment = CourseEnrollment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
        ]);
        $row = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
        ]);

        $mfaSetupUrl = route('filament.admin.auth.multi-factor-authentication.set-up-required');

        // 1. Unenrolled MFA staff is blocked from every private web route and redirected to mandatory MFA setup.
        $protectedRoutes = [
            route('workspace-chooser'),
            route('academic-calendar.panel'),
            route('cor.print', $enrollment),
            route('finance.statement', $assessment),
            route('admissions.evidence.download', $evidence),
            route('finance.payment-evidence.download', $paymentEvidence),
            route('grade-rosters.print', $roster),
            route('grade-rosters.csv', $roster),
            route('admin.student-profiles.photo', $studentProfile),
            route('grade-rosters.student-photo', ['roster' => $roster, 'row' => $row->id]),
        ];

        foreach ($protectedRoutes as $url) {
            $this->actingAs($unenrolledStaff)
                ->get($url)
                ->assertRedirect($mfaSetupUrl);
        }

        $this->actingAs($unenrolledStaff)
            ->post(route('workspace-chooser.select'), ['context' => User::StaffRoleRegistrar])
            ->assertRedirect($mfaSetupUrl);

        // Sign-out remains accessible before MFA enrollment.
        $this->actingAs($unenrolledStaff)
            ->post(route('auth.sign-out'))
            ->assertRedirectToRoute('public.sign-in');

        // 2. Unverified users cannot access private web routes (redirected cleanly to their panel prompt, or 403 JSON).
        $this->actingAs($unverifiedApplicant)
            ->get(route('academic-calendar.panel'))
            ->assertRedirect(route('filament.applicant.auth.email-verification.prompt'));

        $this->actingAs($unverifiedApplicant)
            ->getJson(route('academic-calendar.panel'))
            ->assertForbidden();

        // 3. Idle-expired MFA staff session is signed out cleanly.
        $this->actingAs($mfaStaff)
            ->withSession([
                WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar,
                'tala.last_activity_at' => now()->subHours(2)->timestamp,
            ])
            ->get(route('cor.print', $enrollment))
            ->assertRedirect();
        $this->assertGuest();

        // 4. Legitimate verified student and MFA-enrolled staff retain normal access.
        $this->actingAs($studentUser)
            ->withSession([WorkspaceContextResolver::SessionKey => 'student'])
            ->get(route('academic-calendar.panel'))
            ->assertOk();

        $this->actingAs($mfaStaff)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(route('workspace-chooser'))
            ->assertOk();

        $this->actingAs($mfaStaff)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(route('admin.student-profiles.photo', $studentProfile))
            ->assertOk();
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole(User::StaffRoleSystemSuperAdmin);

        return $user;
    }

    /** @return array<string, mixed> */
    private function invitePayload(string $email): array
    {
        return [
            'email' => $email,
            'first_name' => 'Staff',
            'last_name' => 'Member',
            'roles' => [User::StaffRoleFaculty],
        ];
    }
}
