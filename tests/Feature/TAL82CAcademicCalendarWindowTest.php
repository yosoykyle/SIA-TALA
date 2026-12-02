<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class TAL82CAcademicCalendarWindowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('test_tala_db', DB::connection()->getDatabaseName());
        $this->assertNotContains(DB::connection()->getDatabaseName(), [
            'tala_db',
            'demo_tala_db',
            'tala_test_codex',
        ]);

        foreach (User::staffRoleNames() as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_registrar_manages_academic_calendar_windows_while_academic_head_views_and_faculty_is_blocked(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $term = Term::factory()->create();
        $window = $this->calendarWindow($term, [
            'process_key' => CalendarEvent::ProcessGradeEncoding,
        ]);

        $this->assertTrue(Gate::forUser($registrar)->allows('viewAcademicCalendarWindow', $window));
        $this->assertTrue(Gate::forUser($registrar)->allows('updateAcademicCalendarWindow', $window));
        $this->assertTrue(Gate::forUser($registrar)->allows('createAcademicCalendarWindow', CalendarEvent::class));

        $this->assertTrue(Gate::forUser($academicHead)->allows('viewAcademicCalendarWindow', $window));
        $this->assertFalse(Gate::forUser($academicHead)->allows('updateAcademicCalendarWindow', $window));
        $this->assertFalse(Gate::forUser($academicHead)->allows('createAcademicCalendarWindow', CalendarEvent::class));

        $this->assertFalse(Gate::forUser($faculty)->allows('viewAcademicCalendarWindow', $window));
        $this->assertFalse(Gate::forUser($faculty)->allows('updateAcademicCalendarWindow', $window));
        $this->assertFalse(Gate::forUser($faculty)->allows('createAcademicCalendarWindow', CalendarEvent::class));
    }

    public function test_calendar_window_process_options_include_grade_and_inc_mvp_windows(): void
    {
        $options = CalendarEvent::academicCalendarWindowProcessOptions();

        foreach ([
            CalendarEvent::ProcessGradeEncoding,
            CalendarEvent::ProcessLateGradeEncodingAuthorization,
            CalendarEvent::ProcessGradeFinalization,
            CalendarEvent::ProcessIncCompletionRemoval,
        ] as $processKey) {
            $this->assertArrayHasKey($processKey, $options);
        }

        $this->assertArrayHasKey(CalendarEvent::ProcessTermPlanning, $options);
        $this->assertArrayHasKey(CalendarEvent::ProcessEnrollment, $options);
    }

    public function test_legacy_academic_calendar_window_routes_are_unmounted(): void
    {
        $this->assertFalse(Route::has('filament.admin.resources.academic-calendar-windows.index'));
        $this->assertFalse(Route::has('filament.admin.resources.academic-calendar-windows.create'));
        $this->assertFalse(Route::has('filament.admin.resources.academic-calendar-windows.edit'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function calendarWindow(Term $term, array $overrides = []): CalendarEvent
    {
        return CalendarEvent::factory()->for($term)->create([
            'event_type' => CalendarEvent::TypeWindow,
            'scope_type' => CalendarEvent::ScopeInstitution,
            'process_key' => CalendarEvent::ProcessTermPlanning,
            'start_at' => '2026-08-01 08:00:00',
            'end_at' => '2026-08-07 17:00:00',
            'day_of_week' => null,
            'starts_at' => null,
            'ends_at' => null,
            'blocks_scheduling' => false,
            'state' => CalendarEvent::StateActive,
            'authority' => 'TAL-82C test',
            ...$overrides,
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }
}
