<?php

namespace Tests\Feature\Auth;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\SystemAdministration\AllocateStaffIdentifier;
use App\Actions\SystemAdministration\StaffInvitationService;
use App\Actions\SystemAdministration\UserAccessService;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\StaffInvitation;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MultiRoleAndPerRoleSuspensionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', ...User::staffRoleNames()] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public function test_allocate_staff_identifier_generates_sequential_canonical_ids_and_preserves_explicit_overrides(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $year = (int) now()->format('Y');

        $firstId = app(AllocateStaffIdentifier::class)->execute($year);
        $this->assertMatchesRegularExpression('/^STF-'.$year.'-\d{4}$/', $firstId);

        $inviteService = app(StaffInvitationService::class);
        $autoInvite = $inviteService->invite($actor, [
            'email' => 'auto.staff@example.test',
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
            'roles' => [User::StaffRoleFaculty],
        ]);
        $autoUser = $autoInvite->invitation->user->refresh();
        $this->assertSame($firstId, $autoUser->staffAccessProfile?->staff_identifier);

        $secondAuto = $inviteService->invite($actor, [
            'email' => 'auto.staff2@example.test',
            'first_name' => 'Mateo',
            'last_name' => 'Reyes',
            'roles' => [User::StaffRoleRegistrar],
        ]);
        $secondId = $secondAuto->invitation->user->refresh()->staffAccessProfile?->staff_identifier;
        $this->assertMatchesRegularExpression('/^STF-'.$year.'-\d{4}$/', (string) $secondId);
        $this->assertNotSame($firstId, $secondId);

        $explicitInvite = $inviteService->invite($actor, [
            'email' => 'legacy.staff@example.test',
            'first_name' => 'Legacy',
            'last_name' => 'Account',
            'staff_identifier' => 'FAC-LEGACY-99',
            'roles' => [User::StaffRoleAccounting],
        ]);
        $this->assertSame('FAC-LEGACY-99', $explicitInvite->invitation->user->refresh()->staffAccessProfile?->staff_identifier);

        // Activation backfills Staff ID if an invitation row had no profile identifier yet.
        $noProfileUser = User::factory()->create([
            'status' => User::StatusInvitationPending,
            'password' => null,
            'email_verified_at' => null,
        ]);
        $plainToken = Str::random(64);
        $rawInvitation = StaffInvitation::query()->create([
            'user_id' => $noProfileUser->id,
            'invited_by' => $actor->id,
            'email' => $noProfileUser->email,
            'staff_roles' => [User::StaffRoleFaculty],
            'token_digest' => hash('sha256', $plainToken),
            'reason' => 'Direct invitation test',
            'authority' => '',
            'expires_at' => now()->addHour(),
            'sent_at' => now(),
        ]);

        $activated = $inviteService->activate($rawInvitation, $plainToken, 'a very secure passphrase 2026', now());
        $this->assertMatchesRegularExpression('/^STF-'.$year.'-\d{4}$/', (string) $activated->staffAccessProfile?->staff_identifier);
    }

    public function test_grant_staff_roles_to_existing_student_preserves_student_role_allocates_staff_id_and_enforces_mfa(): void
    {
        Notification::fake();
        $actor = $this->administrator();

        $student = User::factory()->create([
            ...User::staffNamePayload('Bianca', null, 'Villanueva'),
            'email' => 'bianca.student@example.test',
            'status' => User::StatusActive,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes_acknowledged_at' => null,
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->for($student)->create([
            'student_number' => 'SIA-2026-0881',
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $updated = app(UserAccessService::class)->grantStaffRolesToExistingUser(
            $student,
            [User::StaffRoleFaculty],
            $actor,
            'Appointed as student teaching assistant for the current term.',
        );

        $this->assertTrue($updated->hasAssignedRole('student'));
        $this->assertTrue($updated->hasAssignedRole(User::StaffRoleFaculty));
        $this->assertMatchesRegularExpression('/^STF-\d{4}-\d{4}$/', (string) $updated->staffAccessProfile?->staff_identifier);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => User::class,
            'subject_id' => $updated->id,
            'event' => 'staff_access_changed',
        ]);

        // Existing Staff user keeps their existing Staff ID when granted an additional role.
        $existingStaff = User::factory()->create(['status' => User::StatusActive]);
        $existingStaff->assignRole(User::StaffRoleRegistrar);
        $existingStaff->staffAccessProfile()->create([
            'staff_identifier' => 'STF-2026-0555',
            'first_name' => 'Existing',
            'last_name' => 'Registrar',
        ]);
        app(UserAccessService::class)->grantStaffRolesToExistingUser(
            $existingStaff,
            [User::StaffRoleAccounting],
            $actor,
        );
        $existingStaff->refresh();
        $this->assertTrue($existingStaff->hasAssignedRole(User::StaffRoleRegistrar));
        $this->assertTrue($existingStaff->hasAssignedRole(User::StaffRoleAccounting));
        $this->assertSame('STF-2026-0555', $existingStaff->staffAccessProfile?->staff_identifier);

        // Next Staff sign-in enforces MFA setup; once enrolled, both Student Hub and Staff Workspace open cleanly.
        $this->actingAs($updated)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty])
            ->get('/admin')
            ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));

        $updated->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $updated->saveAppAuthenticationRecoveryCodes(['student-staff-code']);

        $this->actingAs($updated->fresh())
            ->withSession([WorkspaceContextResolver::SessionKey => 'student'])
            ->get('/student')
            ->assertOk();

        $this->actingAs($updated->fresh())
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty])
            ->get(FacultyOverview::getUrl(panel: 'admin', isAbsolute: false))
            ->assertOk();
    }

    public function test_grant_staff_roles_blocks_disabled_unverified_and_active_application_accounts(): void
    {
        $actor = $this->administrator();
        $service = app(UserAccessService::class);

        $disabled = User::factory()->create(['status' => User::StatusDisabled]);
        $disabled->assignRole('student');

        try {
            $service->grantStaffRolesToExistingUser($disabled, [User::StaffRoleFaculty], $actor);
            $this->fail('Disabled account must be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target', $exception->errors());
        }

        $unverified = User::factory()->unverified()->create(['status' => User::StatusVerificationRequired]);
        $unverified->assignRole('student');

        try {
            $service->grantStaffRolesToExistingUser($unverified, [User::StaffRoleFaculty], $actor);
            $this->fail('Unverified account must be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target', $exception->errors());
        }

        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $cycle = AdmissionCycle::factory()->create([
            'state' => AdmissionCycle::StatePublished,
            'opens_at' => now()->subDays(5),
            'closes_at' => now()->addDays(15),
            'period_ends_at' => now()->addDays(30),
        ]);
        AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);

        try {
            $service->grantStaffRolesToExistingUser($applicant, [User::StaffRoleFaculty], $actor);
            $this->fail('Account with active non-closed admission application must be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target', $exception->errors());
        }
    }

    public function test_assign_role_toolbar_manage_roles_row_and_clean_invitation_modals_work_in_users_table(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $actor->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $actor->saveAppAuthenticationRecoveryCodes(['admin-code']);

        $student = User::factory()->create([
            ...User::staffNamePayload('Marco', null, 'Bautista'),
            'email' => 'marco.student@example.test',
            'status' => User::StatusActive,
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->for($student)->create([
            'student_number' => 'SIA-2026-0777',
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $pendingInvite = User::factory()->create([
            'name' => 'Pending Staff',
            'status' => User::StatusInvitationPending,
            'email_verified_at' => null,
            'password' => null,
        ]);
        $pendingInvite->assignRole(User::StaffRoleFaculty);

        $this->actingAs($actor)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListUsers::class, ['queue' => 'all'])
            ->assertActionVisible(TestAction::make('assignRole')->table())
            ->assertTableActionVisible('editRoleAndDetails', $student)
            ->mountAction(TestAction::make('inviteStaff')->table())
            ->assertMountedActionModalDontSee('Staff ID')
            ->assertMountedActionModalDontSee('Invited automatically by')
            ->assertMountedActionModalDontSee('Recorded automatically by');

        Livewire::test(ListUsers::class, ['queue' => 'multi-role'])
            ->assertActionVisible(TestAction::make('assignRole')->table());

        Livewire::test(ListUsers::class, ['queue' => 'staff'])
            ->assertActionHidden(TestAction::make('assignRole')->table());

        Livewire::test(ListUsers::class, ['queue' => 'learners'])
            ->assertActionHidden(TestAction::make('assignRole')->table());

        Livewire::test(ListUsers::class, ['queue' => 'all'])
            ->mountAction(TestAction::make('correctPendingEmail')->table($pendingInvite))
            ->assertMountedActionModalDontSee('Recorded automatically by');

        Livewire::test(ListUsers::class, ['queue' => 'all'])
            ->mountAction(TestAction::make('cancelInvitation')->table($pendingInvite))
            ->assertMountedActionModalDontSee('Recorded automatically by');

        // Assign role toolbar action grants Staff role directly to Student.
        Livewire::test(ListUsers::class, ['queue' => 'all'])
            ->callAction(TestAction::make('assignRole')->table(), [
                'user_id' => $student->id,
                'roles' => [User::StaffRoleRegistrar],
                'reason' => 'Approved registrar student assistant assignment.',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Staff role assigned');

        $student->refresh();
        $this->assertTrue($student->hasAssignedRole('student'));
        $this->assertTrue($student->hasAssignedRole(User::StaffRoleRegistrar));
        $this->assertMatchesRegularExpression('/^STF-\d{4}-\d{4}$/', (string) $student->staffAccessProfile?->staff_identifier);
    }

    public function test_per_role_suspension_blocks_suspended_workspace_while_preserving_other_roles_and_restores_cleanly(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $actor->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $actor->saveAppAuthenticationRecoveryCodes(['admin-code']);

        $multiUser = User::factory()->create([
            ...User::staffNamePayload('Clara', null, 'Mendoza'),
            'status' => User::StatusActive,
        ]);
        $multiUser->assignRole([User::StaffRoleFaculty, User::StaffRoleRegistrar, 'student']);
        $multiUser->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $multiUser->saveAppAuthenticationRecoveryCodes(['multi-code']);
        $multiUser->staffAccessProfile()->create([
            'staff_identifier' => 'STF-2026-0404',
            'first_name' => 'Clara',
            'last_name' => 'Mendoza',
        ]);
        StudentProfile::factory()->for($multiUser)->create([
            'student_number' => 'SIA-2026-0404',
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $service = app(UserAccessService::class);
        $resolver = app(WorkspaceContextResolver::class);

        $service->suspendRole(
            $multiUser,
            User::StaffRoleFaculty,
            'Faculty teaching load paused for administrative leave.',
            $actor,
        );

        $multiUser = $multiUser->fresh(['roles', 'activeRoleSuspensions']);

        // Raw Spatie assignment stays intact for admin inspection, while active contexts exclude Faculty.
        $this->assertTrue($multiUser->hasAssignedRole(User::StaffRoleFaculty));
        $this->assertTrue($multiUser->isRoleSuspended(User::StaffRoleFaculty));
        $this->assertFalse($multiUser->hasRole(User::StaffRoleFaculty));
        $this->assertTrue($multiUser->hasRole(User::StaffRoleRegistrar));
        $this->assertTrue($multiUser->hasRole('student'));
        $this->assertEqualsCanonicalizing(
            [User::StaffRoleRegistrar, 'student'],
            $multiUser->activeAssignedRoleNames(),
        );

        $contexts = $resolver->availableContexts($multiUser);
        $this->assertArrayNotHasKey(User::StaffRoleFaculty, $contexts);
        $this->assertArrayHasKey(User::StaffRoleRegistrar, $contexts);
        $this->assertArrayHasKey('student', $contexts);

        // Stale Faculty session is rejected, while Student and Registrar remain accessible.
        $this->actingAs($multiUser);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $this->assertFalse($multiUser->canAccessPanel(Filament::getPanel('admin')));

        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertTrue($multiUser->canAccessPanel(Filament::getPanel('admin')));

        session([WorkspaceContextResolver::SessionKey => 'student']);
        $this->assertTrue($multiUser->canAccessPanel(Filament::getPanel('student')));

        // Also suspend Registrar so only Student remains active -> admin panel is completely blocked while Student stays 100% active.
        $service->suspendRole(
            $multiUser,
            User::StaffRoleRegistrar,
            'Temporary suspension of registrar duties pending review.',
            $actor,
        );
        $multiUser = $multiUser->fresh(['roles', 'activeRoleSuspensions']);
        session([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $this->assertFalse($multiUser->canAccessPanel(Filament::getPanel('admin')));
        $this->assertArrayHasKey('student', $resolver->availableContexts($multiUser));
        session([WorkspaceContextResolver::SessionKey => 'student']);
        $this->assertTrue($multiUser->canAccessPanel(Filament::getPanel('student')));

        // ViewUser shows Suspended badge alongside suspended roles and exposes Restore/Suspend role actions.
        $this->actingAs($actor)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->get(route('filament.admin.resources.users.view', ['record' => $multiUser]))
            ->assertOk()
            ->assertSee('STF-2026-0404')
            ->assertSee('SIA-2026-0404')
            ->assertSee('Suspended');

        Livewire::test(ViewUser::class, ['record' => $multiUser->getRouteKey()])
            ->assertActionVisible('restoreRole')
            ->assertActionVisible('suspendRole')
            ->callAction('restoreRole', data: [
                'role' => User::StaffRoleFaculty,
                'reason' => 'Administrative leave ended and teaching access restored.',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Role restored');

        $multiUser = $multiUser->fresh(['roles', 'activeRoleSuspensions']);
        $this->assertFalse($multiUser->isRoleSuspended(User::StaffRoleFaculty));
        $this->assertArrayHasKey(User::StaffRoleFaculty, $resolver->availableContexts($multiUser));
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => User::class,
            'subject_id' => $multiUser->id,
            'event' => 'role_suspended',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => User::class,
            'subject_id' => $multiUser->id,
            'event' => 'role_restored',
        ]);
    }

    public function test_cannot_suspend_own_or_final_active_system_super_admin_role(): void
    {
        $soleAdmin = $this->administrator();
        $service = app(UserAccessService::class);

        try {
            $service->suspendRole($soleAdmin, User::StaffRoleSystemSuperAdmin, 'Attempt to self-suspend administrator role.', $soleAdmin);
            $this->fail('Self-suspension of system-super-admin must fail.');
        } catch (AuthorizationException) {
            $this->assertFalse($soleAdmin->fresh()->isRoleSuspended(User::StaffRoleSystemSuperAdmin));
        }

        $secondAdmin = $this->administrator();

        try {
            $service->suspendRole($soleAdmin, User::StaffRoleSystemSuperAdmin, 'Suspending first administrator while second remains active.', $secondAdmin);
            $this->assertTrue($soleAdmin->fresh()->isRoleSuspended(User::StaffRoleSystemSuperAdmin));

            $service->suspendRole($secondAdmin, User::StaffRoleSystemSuperAdmin, 'Attempt to suspend the final active administrator.', $soleAdmin);
            $this->fail('Final active system-super-admin cannot be suspended.');
        } catch (ValidationException|AuthorizationException) {
            $this->assertFalse($secondAdmin->fresh()->isRoleSuspended(User::StaffRoleSystemSuperAdmin));
        }
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole(User::StaffRoleSystemSuperAdmin);

        return $user;
    }
}
