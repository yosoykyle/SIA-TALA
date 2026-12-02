<?php

namespace Tests\Feature;

use App\Filament\Pages\SchoolResources;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermOverview;
use App\Models\Term;
use App\Models\User;
use App\Support\WorkspaceNavigationSearchProvider;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class WaveC2DeploymentCleanupTest extends TestCase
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
    }

    public function test_retired_clinic_3_crud_resources_are_absent_from_registrar_global_search(): void
    {
        $registrar = $this->registrar();
        $this->actingAs($registrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $search = app(WorkspaceNavigationSearchProvider::class);

        $retiredLabels = [
            'Academic Years',
            'Terms',
            'Term Offerings',
            'Classes',
            'Rooms',
            'Faculty Qualifications',
            'Faculty Term Load Overrides',
            'Schedule Requirements',
            'Academic Calendar Windows',
            'Duplicate resolutions',
        ];

        foreach ($retiredLabels as $query) {
            $titles = $search->getResults($query)?->getCategories()
                ->flatten()
                ->map(fn (GlobalSearchResult $result): string => $result->title)
                ->all() ?? [];

            $this->assertNotContains($query, $titles, "Retired resource '{$query}' must not appear in Registrar Global Search.");
        }

        $termPlanningResults = $search->getResults('Term Planning')?->getCategories()->flatten();
        $this->assertNotNull($termPlanningResults);
        $this->assertSame(
            TermOverview::getUrl(),
            $termPlanningResults->firstWhere('title', 'Term Planning')?->url,
        );

        $schoolResourcesResults = $search->getResults('School Resources')?->getCategories()->flatten();
        $this->assertNotNull($schoolResourcesResults);
        $this->assertSame(
            SchoolResources::getUrl(),
            $schoolResourcesResults->firstWhere('title', 'School Resources')?->url,
        );

        $calendarResults = $search->getResults('Term calendar')?->getCategories()->flatten();
        $this->assertNotNull($calendarResults);
        $this->assertSame(
            TermCalendar::getUrl(),
            $calendarResults->firstWhere('title', 'Term calendar')?->url,
        );

        $term = Term::factory()->create();
        $this->get('/admin?termId='.$term->id);
        $scopedCalendarResults = $search->getResults('Calendar')?->getCategories()->flatten();
        $this->assertNotNull($scopedCalendarResults);
        $this->assertTrue(
            $scopedCalendarResults->contains(fn (GlobalSearchResult $result): bool => $result->title === '1. Calendar'
                && $result->url === TermCalendar::getUrl(['termId' => $term->id])),
        );
    }

    public function test_unmounted_legacy_resource_routes_return_404_and_are_absent_from_panel(): void
    {
        $registrar = $this->registrar();
        $this->actingAs($registrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([
            'filament.admin.resources.academic-calendar-windows.index',
            'filament.admin.resources.academic-calendar-windows.create',
            'filament.admin.resources.academic-calendar-windows.edit',
            'filament.admin.resources.duplicate-profile-resolutions.index',
            'filament.admin.resources.duplicate-profile-resolutions.create',
        ] as $routeName) {
            $this->assertFalse(Route::has($routeName), "Legacy route '{$routeName}' must be unmounted.");
        }

        $registeredResources = array_map(
            class_basename(...),
            Filament::getPanel('admin')->getResources(),
        );
        $this->assertNotContains('AcademicCalendarWindowResource', $registeredResources);
        $this->assertNotContains('DuplicateProfileResolutionResource', $registeredResources);

        foreach ([
            '/admin/academic-calendar-windows',
            '/admin/academic-calendar-windows/create',
            '/admin/duplicate-profile-resolutions',
            '/admin/duplicate-profile-resolutions/create',
        ] as $uri) {
            $this->get($uri)->assertNotFound();
        }
    }

    private function registrar(): User
    {
        $role = Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        $role->syncPermissions([
            Permission::findOrCreate('approve-documents', 'web'),
            Permission::findOrCreate('manage-admission-setup', 'web'),
            Permission::findOrCreate('manage-schedules', 'web'),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['stored-code']);

        return $user;
    }
}
