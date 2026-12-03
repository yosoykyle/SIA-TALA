<?php

namespace Tests\Feature\Auth;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TopbarRoleSwitcherTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', User::StaffRoleRegistrar, User::StaffRoleAccounting] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Role::findOrCreate(User::StaffRoleRegistrar, 'web')
            ->givePermissionTo(Permission::findOrCreate('approve-documents', 'web'));
    }

    public function test_single_role_applicant_renders_static_pill_without_switcher_menu(): void
    {
        $applicant = User::factory()->create([
            'status' => User::StatusActive,
            ...User::staffNamePayload('Clara', null, 'Reyes'),
        ]);
        $applicant->assignRole('applicant');

        $response = $this->actingAs($applicant)->get('/applicant');

        $response->assertOk()
            ->assertSee('<p class="tala-applicant-topbar__person" data-tala-brand-person>', false)
            ->assertSee('Clara Reyes')
            ->assertDontSee('data-tala-workspace-switcher-trigger', false)
            ->assertDontSee('data-tala-workspace-switch-form', false)
            ->assertSee('data-tala-role-switch-bootstrap', false)
            ->assertSee('tala-workspace-switch.css', false)
            ->assertSee('tala-role-switch-veil', false)
            ->assertSee('tala-workspace-switch.js', false);
    }

    public function test_single_role_registrar_renders_static_pill_without_switcher_menu(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);
        $registrar = User::factory()->create([
            'status' => User::StatusActive,
            ...User::staffNamePayload('Marco', null, 'Santos'),
        ]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $response = $this->actingAs($registrar)->get(ListAdmissionApplications::getUrl());

        $response->assertOk()
            ->assertSee('<p class="tala-registrar-topbar__person" data-tala-brand-person>', false)
            ->assertSee('Marco Santos')
            ->assertDontSee('data-tala-workspace-switcher-trigger', false)
            ->assertDontSee('data-tala-workspace-switch-form', false);
    }

    public function test_multi_role_staff_user_renders_interactive_switcher_with_current_and_switch_forms(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);
        $user = User::factory()->create([
            'status' => User::StatusActive,
            ...User::staffNamePayload('Elena', null, 'Cruz'),
        ]);
        $user->assignRole([User::StaffRoleRegistrar, User::StaffRoleAccounting, 'student']);
        StudentProfile::factory()->create(['user_id' => $user->id]);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $response = $this->actingAs($user)->get(ListAdmissionApplications::getUrl());

        $response->assertOk()
            ->assertSee('data-tala-brand-person', false)
            ->assertSee('data-tala-workspace-switcher-trigger', false)
            ->assertSee('aria-haspopup="menu"', false)
            ->assertSee('Elena Cruz')
            ->assertSee('aria-current="true"', false)
            ->assertSee('data-from-context="registrar"', false)
            ->assertSee('data-from-label="Registrar"', false)
            ->assertSee('data-target-context="accounting"', false)
            ->assertSee('data-target-label="Accounting"', false)
            ->assertSee('data-target-context="student"', false)
            ->assertSee('data-target-label="Student"', false)
            ->assertSee('tala-role-switch-field', false)
            ->assertSee('tala-role-switch-brand', false)
            ->assertSee('servitech-crest-outlined-192.webp', false)
            ->assertSee('tala-role-switch-slot', false)
            ->assertSee('data-tala-workspace-switch-form', false)
            ->assertSee('action="'.route('workspace-chooser.select').'"', false)
            ->assertDontSee('data-target-context="registrar"', false);
    }

    public function test_multi_role_student_hub_renders_interactive_switcher_preserving_student_number(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);
        $user = User::factory()->create([
            'status' => User::StatusActive,
            ...User::staffNamePayload('Dante', null, 'Bautista'),
        ]);
        $user->assignRole(['student', User::StaffRoleAccounting]);
        $profile = StudentProfile::factory()->create(['user_id' => $user->id]);
        session()->put(WorkspaceContextResolver::SessionKey, 'student');
        Filament::setCurrentPanel(Filament::getPanel('student'));

        $response = $this->actingAs($user)->get('/student');

        $response->assertOk()
            ->assertSee('data-tala-workspace-switcher-trigger', false)
            ->assertSee('Dante Bautista')
            ->assertSee($profile->student_number)
            ->assertSee('data-tala-student-number', false)
            ->assertSee('aria-current="true"', false)
            ->assertSee('data-target-context="accounting"', false)
            ->assertSee('data-target-label="Accounting"', false)
            ->assertDontSee('data-target-context="student"', false);
    }

    public function test_guest_login_screen_omits_role_switch_overlay_and_assets(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee('data-tala-role-switch-bootstrap', false)
            ->assertDontSee('tala-role-switch-veil', false)
            ->assertDontSee('tala-workspace-switch.js', false);
    }
}
