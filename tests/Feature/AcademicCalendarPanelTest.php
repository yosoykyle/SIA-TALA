<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\FacultyAcademicCalendar;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermOverview;
use App\Filament\Student\Pages\ScheduleView;
use App\Models\AcademicYear;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermDatedException;
use App\Models\User;
use App\Queries\PublicAcademicCalendarQuery;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademicCalendarPanelTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        TermCalendarPackage::query()->update(['state' => TermCalendarPackage::StateClosed]);
        $this->travelTo('2026-09-10 02:00:00 UTC');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('academic-calendar.panel'))->assertRedirect();
    }

    /** @return array<string, array{string}> */
    public static function staffWorkspaces(): array
    {
        return [
            'registrar' => [User::StaffRoleRegistrar],
            'accounting' => [User::StaffRoleAccounting],
            'faculty' => [User::StaffRoleFaculty],
            'academic head' => [User::StaffRoleAcademicHead],
            'system administrator' => [User::StaffRoleSystemSuperAdmin],
        ];
    }

    #[DataProvider('staffWorkspaces')]
    public function test_every_staff_workspace_sees_only_public_dates_and_its_own_destination(string $role): void
    {
        $package = $this->calendar();
        $expected = match ($role) {
            User::StaffRoleFaculty => FacultyAcademicCalendar::getUrl(panel: 'admin'),
            User::StaffRoleRegistrar => TermCalendar::getUrl(['termId' => $package->term_id], panel: 'admin'),
            default => route('home').'#calendar',
        };

        $this->actingAs($this->user($role))->withSession([WorkspaceContextResolver::SessionKey => $role])
            ->get(route('academic-calendar.panel'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('September 2026')
            ->assertSee('Campus &lt;fair&gt;', false)
            ->assertSee('No classes')
            ->assertSee('href="'.e($expected).'"', false)
            ->assertDontSee('Grade Entry')
            ->assertDontSee('PRIVATE-AUTHORITY');
    }

    public function test_student_opens_the_calendar_tab(): void
    {
        $this->calendar();
        $student = $this->user('student');
        StudentProfile::factory()->create(['user_id' => $student->id, 'lifecycle_status' => StudentProfile::LifecycleActive]);

        $home = (string) $this->actingAs($student)->get('/student')->assertOk()->getContent();
        $utilities = strstr($home, 'data-tala-student-topbar-utilities');
        $this->assertIsString($utilities);
        $this->assertLessThan(strpos($utilities, 'data-tala-topbar-notifications'), strpos($utilities, 'data-tala-clock'));

        $this->actingAs($student)->get(route('academic-calendar.panel'))->assertOk()
            ->assertSee('href="'.e(ScheduleView::getUrl(['activeTab' => 'calendar'], panel: 'student')).'"', false);
    }

    public function test_a_multi_role_account_follows_the_selected_workspace(): void
    {
        $this->calendar();
        $user = $this->user(User::StaffRoleFaculty);
        $user->assignRole(Role::findOrCreate(User::StaffRoleAccounting, 'web'));

        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting])
            ->get(route('academic-calendar.panel'))->assertOk()
            ->assertSee('View on the school site')->assertDontSee(FacultyAcademicCalendar::getUrl(panel: 'admin'));
    }

    public function test_concurrent_terms_are_named_and_the_current_month_is_always_reachable(): void
    {
        $this->calendar();
        $this->calendar('Second Semester', '2027-01-11');
        $registrar = $this->user(User::StaffRoleRegistrar);

        $this->actingAs($registrar)->get(route('academic-calendar.panel'))->assertSee('First Semester · 2026-2027')->assertSee('Second Semester · 2026-2027');

        $this->travelTo('2027-11-10 02:00:00 UTC');
        $this->actingAs($registrar)->withSession(['tala.last_activity_at' => now()->timestamp])->get(route('academic-calendar.panel'))->assertSee('November 2027')->assertSee('No dates recorded for November 2027.');
    }

    public function test_an_idle_session_is_signed_out_instead_of_served(): void
    {
        $this->calendar();

        $this->actingAs($this->user(User::StaffRoleRegistrar))->withSession(['tala.last_activity_at' => now()->subDay()->timestamp])
            ->get(route('academic-calendar.panel'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_missing_calendar_and_source_failure_use_the_shared_empty_state(): void
    {
        $registrar = $this->user(User::StaffRoleRegistrar);

        $this->actingAs($registrar)->get(route('academic-calendar.panel'))->assertOk()
            ->assertSee('servitech-empty-state', false)->assertSee('No academic calendar yet')
            ->assertSee('href="'.e(TermOverview::getUrl(panel: 'admin')).'"', false);

        $this->mock(PublicAcademicCalendarQuery::class)->shouldReceive('get')
            ->andThrow(new QueryException('mysql', 'select calendar', [], new RuntimeException('Synthetic source failure')));
        $this->actingAs($registrar)->get(route('academic-calendar.panel'))->assertOk()
            ->assertSee('The calendar is temporarily unavailable')->assertDontSee('No academic calendar yet');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $user->assignRole(Role::findOrCreate($role, 'web'));

        if (! in_array($role, ['student', 'applicant'], true)) {
            $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
            $user->saveAppAuthenticationRecoveryCodes(['calendar-code']);
        }

        return $user;
    }

    private function calendar(string $label = 'First Semester', string $starts = '2026-08-03'): TermCalendarPackage
    {
        $year = AcademicYear::query()->firstWhere('label', '2026-2027') ?? AcademicYear::factory()->create(['label' => '2026-2027']);
        $term = Term::factory()->for($year)->create([
            'label' => $label, 'state' => Term::StateActive, 'starts_on' => $starts,
            'type' => $label === 'First Semester' ? Term::TypeFirstSemester : Term::TypeSecondSemester,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'authority_reference' => 'PRIVATE-AUTHORITY']);
        TermCalendarWindow::factory()->for($package, 'package')->create(['window_type' => TermCalendarWindow::TypeGradeEntry, 'opens_on' => '2026-09-01', 'closes_on' => '2026-09-30']);
        TermDatedException::factory()->for($package, 'package')->create(['label' => 'Campus <fair>', 'starts_on' => '2026-09-18', 'ends_on' => '2026-09-18', 'blocks_teaching' => true]);

        return $package;
    }
}
