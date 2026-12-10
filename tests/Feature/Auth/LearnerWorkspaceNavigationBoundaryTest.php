<?php

namespace Tests\Feature\Auth;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Clusters\Admissions;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\MyAvailability;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LearnerWorkspaceNavigationBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $rolePermissions = [
            'applicant' => [],
            'student' => [],
            User::StaffRoleRegistrar => [
                'approve-documents',
                'evaluate-transferees',
                'manage-student-profiles',
                'manage-admission-setup',
                'manage-schedules',
                'manage-sections',
            ],
            User::StaffRoleAccounting => [
                'create-assessments',
                'process-payments',
                'post-accounting-adjustments',
            ],
            User::StaffRoleFaculty => [],
            User::StaffRoleAcademicHead => [
                'authorize-overrides',
                'view-global-records',
            ],
            User::StaffRoleSystemSuperAdmin => [
                'manage-faqs',
                'manage-public-notices',
            ],
        ];

        foreach ($rolePermissions as $role => $permissions) {
            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }

            Role::findOrCreate($role, 'web')->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);

        parent::tearDown();
    }

    public function test_applicant_workspace_navigation_contains_only_applicant_surfaces(): void
    {
        $applicant = $this->userWithRole('applicant', User::StatusActive);

        $labels = $this->navigationLabelsForPanel($applicant, 'applicant');

        $this->assertSame(['Application status', 'My application'], $labels);
        $this->assertNoStaffOnlyNavigationLabels($labels);
    }

    public function test_student_hub_navigation_contains_only_student_surfaces_once(): void
    {
        $student = $this->userWithRole('student', User::StatusActive);

        $labels = $this->navigationLabelsForPanel($student, 'student');

        $this->assertSame([
            'Overview',
            'Class schedule',
            'Enrollment',
            'Grades',
            'Fees and payments',
        ], $labels);
        $this->assertSame($labels, array_values(array_unique($labels)));
        $this->assertNoStaffOnlyNavigationLabels($labels);
    }

    #[DataProvider('staffNavigation')]
    public function test_each_staff_context_has_only_its_canonical_top_level_destinations(string $role, array $expected): void
    {
        $user = $this->userWithRole($role, User::StatusActive);
        $this->withSession([WorkspaceContextResolver::SessionKey => $role]);

        $this->assertSame($expected, $this->navigationLabelsForPanel($user, 'admin'));
    }

    public static function staffNavigation(): array
    {
        return [
            'Registrar' => [User::StaffRoleRegistrar, ['Overview', 'Admissions', 'Enrollment', 'Grades & Records', 'Programs & Curricula', 'School Resources', 'Term Planning', 'Admission Cycles']],
            'Accounting' => [User::StaffRoleAccounting, ['Overview', 'Fee plans', 'Student accounts', 'Payment channels']],
            'Faculty' => [User::StaffRoleFaculty, ['Overview', 'My schedule', 'Academic calendar', 'My availability', 'Class list & grades']],
            'Academic Head' => [User::StaffRoleAcademicHead, ['Academic Oversight', 'School Resources']],
            'System Administrator' => [User::StaffRoleSystemSuperAdmin, ['Users & Access', 'Public Content', 'System Health', 'Governance & Audit']],
        ];
    }

    public function test_removed_primary_entries_keep_their_required_contextual_recovery_paths(): void
    {
        $registrar = $this->userWithRole(User::StaffRoleRegistrar, User::StatusActive);
        $this->actingAs($registrar)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(AdmissionApplicationResource::getUrl())
            ->assertOk()
            ->assertSee('Admissions')
            ->assertSee(Admissions::getUrl(), false);

        $academicHead = $this->userWithRole(User::StaffRoleAcademicHead, User::StatusActive);
        $this->actingAs($academicHead)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAcademicHead]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(AcademicApprovals::class)
            ->assertSee('Programs & Curricula')
            ->assertSee('Class rosters')
            ->assertSee('Lifecycle Exceptions')
            ->assertSee('Completion & TOR')
            ->assertSee('Student academic records');

        $faculty = $this->userWithRole(User::StaffRoleFaculty, User::StatusActive);
        $this->actingAs($faculty)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty]);
        $this->get(MyAvailability::getUrl())->assertOk();
    }

    public function test_applicant_dashboard_does_not_render_staff_workspace_surfaces(): void
    {
        $applicant = $this->userWithRole('applicant', User::StatusActive);

        $this->actingAs($applicant)
            ->get('/applicant')
            ->assertOk()
            ->assertSee('Servitech Institute Asia')
            ->assertDontSee('Applicant Workspace')
            ->assertDontSee('Staff Workspace')
            ->assertDontSee('Audit Logs')
            ->assertDontSee('Schedule Drafts')
            ->assertDontSee('Payment Queue')
            ->assertDontSee('Faculty Class Lists')
            ->assertDontSee('Grade Oversight')
            ->assertDontSee('Users')
            ->assertDontSee('Roles & Permissions');
    }

    public function test_student_hub_dashboard_does_not_render_staff_workspace_surfaces(): void
    {
        $student = $this->userWithRole('student', User::StatusActive);

        $this->actingAs($student)
            ->get('/student')
            ->assertOk()
            ->assertSee('Servitech Institute Asia — Student Hub')
            ->assertDontSee('Staff Workspace')
            ->assertDontSee('Audit Logs')
            ->assertDontSee('Schedule Drafts')
            ->assertDontSee('Payment Queue')
            ->assertDontSee('Applicant Review')
            ->assertDontSee('Document Review')
            ->assertDontSee('Faculty Class Lists')
            ->assertDontSee('Grade Oversight')
            ->assertDontSee('Users')
            ->assertDontSee('Roles & Permissions');
    }

    /**
     * @return list<string>
     */
    private function navigationLabelsForPanel(User $user, string $panel): array
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));

        $labels = [];

        foreach (Filament::getPanel($panel)->getNavigation() as $group) {
            foreach ($group->getItems() as $item) {
                $labels[] = $item->getLabel();
            }
        }

        return $labels;
    }

    /**
     * @param  list<string>  $labels
     */
    private function assertNoStaffOnlyNavigationLabels(array $labels): void
    {
        foreach ([
            'Admission Readiness',
            'Applicant Review',
            'Audit Logs',
            'COR Controls',
            'Document Review',
            'Faculty Class Lists',
            'Grade Oversight',
            'Payment Queue',
            'Roles & Permissions',
            'Schedule Drafts',
            'Users',
        ] as $staffOnlyLabel) {
            $this->assertNotContains($staffOnlyLabel, $labels);
        }
    }

    private function userWithRole(string $role, string $status): User
    {
        $user = User::factory()->create([
            'status' => $status,
            'email_verified_at' => now(),
        ]);

        $user->assignRole($role);

        if (in_array($role, User::staffRoleNames(), true)) {
            $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
            $user->saveAppAuthenticationRecoveryCodes(['stored-code']);
        }

        if ($role === 'student') {
            StudentProfile::factory()->create([
                'user_id' => $user->id,
            ]);
        }

        return $user;
    }
}
