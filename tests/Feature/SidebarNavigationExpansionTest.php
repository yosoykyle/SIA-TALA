<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Resources\AcademicYears\AcademicYearResource;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Queries\Admissions\AdmissionQueueCounts;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SidebarNavigationExpansionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);

        parent::tearDown();
    }

    public function test_registrar_clicking_students_and_enrollment_immediately_expands_all_sub_options(): void
    {
        $registrar = $this->makeVerifiedStaff(User::StaffRoleRegistrar);

        $response = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(EnrollmentResource::getUrl('index'))
            ->assertOk();

        $xpath = $this->sidebarXPath((string) $response->getContent());

        $this->assertGreaterThan(
            0,
            $xpath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."/a[contains(@class, 'fi-sidebar-item-btn')]//span[normalize-space()='Enrollment']",
            )->length,
        );

        $expectedLabels = [
            'Ready applicants',
            'Prepare subjects',
            'Issues & exceptions',
            'All enrollments',
        ];

        $childLabels = [];
        $nodes = $xpath->query(
            "//nav//li[.//span[normalize-space()='Enrollment']]"
            ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]//span[contains(@class, 'fi-sidebar-item-label')]",
        );

        foreach ($nodes as $node) {
            $childLabels[] = trim($node->textContent);
        }

        $this->assertSame($expectedLabels, $childLabels);
        $this->assertSame(
            0,
            $xpath->query(
                "//nav//ul[contains(@class, 'fi-sidebar-sub-group-items')]"
                ."/li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]",
            )->length,
        );
    }

    public function test_registrar_visiting_placement_shortages_and_detail_route_keeps_students_and_enrollment_expanded(): void
    {
        $registrar = $this->makeVerifiedStaff(User::StaffRoleRegistrar);
        $enrollment = Enrollment::factory()->create(['canonical_outcome' => Enrollment::OutcomeInProgress]);

        $queueResponse = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(EnrollmentResource::getUrl('index', ['tab' => 'placement_shortages']))
            ->assertOk();

        $queueXPath = $this->sidebarXPath((string) $queueResponse->getContent());

        $this->assertGreaterThan(
            0,
            $queueXPath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-sidebar-item-has-active-child-items ')]"
                ."[./a//span[normalize-space()='Enrollment']]",
            )->length,
        );
        $this->assertGreaterThan(
            0,
            $queueXPath->query(
                "//nav//li[./a//span[normalize-space()='Enrollment']]"
                ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]"
                ."/li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."//a[@aria-current='page']//span[normalize-space()='Issues & exceptions']",
            )->length,
        );

        $detailResponse = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(EnrollmentResource::getUrl('view', ['record' => $enrollment, 'queue' => 'placement_shortages']))
            ->assertOk();

        $detailXPath = $this->sidebarXPath((string) $detailResponse->getContent());

        $this->assertGreaterThan(
            0,
            $detailXPath->query(
                "//nav//li[./a//span[normalize-space()='Enrollment']]"
                ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]"
                ."/li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."//span[normalize-space()='Issues & exceptions']",
            )->length,
        );
    }

    public function test_registrar_profile_directory_activates_students_and_enrollment_without_students_record(): void
    {
        $registrar = $this->makeVerifiedStaff(User::StaffRoleRegistrar);

        $response = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(StudentProfileResource::getUrl('index', ['viewTab' => 'directory']))
            ->assertOk();

        $xpath = $this->sidebarXPath((string) $response->getContent());

        $this->assertGreaterThan(
            0,
            $xpath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."/a//span[normalize-space()='Enrollment']",
            )->length,
        );
        $this->assertSame(
            0,
            $xpath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."/a//span[normalize-space()='Grades & Records']",
            )->length,
        );
        $this->assertSame(
            0,
            $xpath->query(
                "//nav//li[./a//span[normalize-space()='Grades & Records']]"
                ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]",
            )->length,
        );
    }

    public function test_registrar_admissions_uses_original_request_on_dashboard_assisted_entry_and_application_detail(): void
    {
        $registrar = $this->makeVerifiedStaff(User::StaffRoleRegistrar);
        $permission = Permission::query()->where('name', 'approve-documents')->first()
            ?? Permission::findOrCreate('approve-documents', 'web');
        $registrar->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $application = AdmissionApplication::factory()->submitted()->create();

        $dashboardResponse = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::NeedsReview], panel: 'admin'))
            ->assertOk();

        $dashboardXPath = $this->sidebarXPath((string) $dashboardResponse->getContent());
        $this->assertGreaterThan(
            0,
            $dashboardXPath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-sidebar-item-has-active-child-items ')]"
                ."/a//span[normalize-space()='Admissions']",
            )->length,
        );
        $this->assertGreaterThan(
            0,
            $dashboardXPath->query(
                "//nav//li[./a//span[normalize-space()='Admissions']]"
                ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]"
                ."/li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."//span[normalize-space()='Needs review']",
            )->length,
        );

        $detailResponse = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(ViewAdmissionApplication::getUrl([
                'record' => $application,
                'queue' => AdmissionQueueCounts::RegistrarClearance,
            ]))
            ->assertOk();

        $detailXPath = $this->sidebarXPath((string) $detailResponse->getContent());
        $this->assertGreaterThan(
            0,
            $detailXPath->query(
                "//nav//li[./a//span[normalize-space()='Admissions']]"
                ."/ul[contains(@class, 'fi-sidebar-sub-group-items')]"
                ."/li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."//span[normalize-space()='Registrar clearance']",
            )->length,
        );

        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->resolveCurrentAdminPage(ListAdmissionApplications::getRouteName(), ['tab' => AdmissionQueueCounts::NeedsReview]);
        $dashboardItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($dashboardItems['Admissions']->isActive());
        $this->assertTrue($dashboardItems['Needs review']->isActive());
        $this->assertArrayNotHasKey('Closed applications', $dashboardItems);
        $this->assertArrayNotHasKey('Expired applications', $dashboardItems);

        $this->resolveCurrentAdminPage(ViewAdmissionApplication::getRouteName(), ['queue' => AdmissionQueueCounts::RegistrarClearance]);
        $viewItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($viewItems['Admissions']->isActive());
        $this->assertTrue($viewItems['Registrar clearance']->isActive());
        $this->assertFalse($viewItems['Needs review']->isActive());

        $this->resolveCurrentAdminPage(AssistedAdmissionApplication::getRouteName());
        $assistedItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($assistedItems['Admissions']->isActive());
        $this->assertFalse($assistedItems['Needs review']->isActive());
    }

    public function test_registrar_academic_years_keeps_term_planning_active(): void
    {
        $registrar = $this->makeVerifiedStaff(User::StaffRoleRegistrar);

        $response = $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(AcademicYearResource::getUrl('index'))
            ->assertOk();

        $xpath = $this->sidebarXPath((string) $response->getContent());

        $this->assertGreaterThan(
            0,
            $xpath->query(
                "//nav//li[contains(concat(' ', normalize-space(@class), ' '), ' fi-active ')]"
                ."/a//span[normalize-space()='Term Planning']",
            )->length,
        );
    }

    public function test_accounting_navigation_normalizes_assessment_reviews_alias_and_student_changes_route(): void
    {
        $accounting = $this->makeVerifiedStaff(User::StaffRoleAccounting);

        $this->actingAs($accounting);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName(), ['tab' => 'assessment_reviews']);
        $aliasItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($aliasItems['Student accounts']->isActive());
        $this->assertTrue($aliasItems['Assessment reviews']->isActive());
        $this->assertFalse($aliasItems['Overview']->isActive());

        $this->resolveCurrentAdminPage('filament.admin.resources.student-lifecycle-changes.index');
        $changesItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($changesItems['Student accounts']->isActive());
        $this->assertTrue($changesItems['Student status changes']->isActive());
        $this->assertFalse($changesItems['All student accounts']->isActive());
    }

    public function test_applicant_my_application_uses_original_request_for_parent_and_child_active_states(): void
    {
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');

        $this->actingAs($applicant);
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->resolveCurrentPanelPage('applicant', 'filament.applicant.pages.requirements');
        $this->app->forgetInstance(NavigationManager::class);
        $items = $this->flattenNavigationItems(Filament::getPanel('applicant')->getNavigation());

        $this->assertFalse($items['Application status']->isActive());
        $this->assertTrue($items['My application']->isActive());
        $this->assertFalse($items['Application form']->isActive());
        $this->assertTrue($items['Documents']->isActive());
        $this->assertFalse($items['Receipts & activity']->isActive());
    }

    private function makeVerifiedStaff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['stored-code']);

        return $user;
    }

    private function sidebarXPath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        return new \DOMXPath($document);
    }

    /**
     * @param  array<NavigationGroup|NavigationItem>  $nodes
     * @return array<string, NavigationItem>
     */
    private function flattenNavigationItems(array $nodes): array
    {
        $flat = [];
        $walk = function (array $items) use (&$flat, &$walk): void {
            foreach ($items as $item) {
                $flat[$item->getLabel()] = $item;
                $walk($item->getChildItems());
            }
        };

        foreach ($nodes as $node) {
            if ($node instanceof NavigationGroup) {
                $walk($node->getItems());
            } elseif ($node instanceof NavigationItem) {
                $walk([$node]);
            }
        }

        return $flat;
    }

    /**
     * @param  array<string, bool|int|string>  $query
     */
    private function resolveCurrentAdminPage(string $routeName, array $query = []): void
    {
        $this->resolveCurrentPanelPage('admin', $routeName, $query);
    }

    /**
     * @param  array<string, bool|int|string>  $query
     */
    private function resolveCurrentPanelPage(string $panelPath, string $routeName, array $query = []): void
    {
        $route = new Route(['GET'], '/'.$panelPath.'/test-page', fn (): null => null);
        $route->name($routeName);
        $request = Request::create('http://localhost/'.$panelPath.'/test-page', 'GET', $query);
        $route->bind($request);
        $request->setRouteResolver(fn (): Route => $route);
        $this->app->instance('originalRequest', $request);
    }

    /**
     * @return array<NavigationGroup>
     */
    private function staffNavigation(): array
    {
        $method = new \ReflectionMethod(AdminPanelProvider::class, 'staffNavigation');

        return $method->invoke(new AdminPanelProvider($this->app), new NavigationBuilder)->getNavigation();
    }
}
