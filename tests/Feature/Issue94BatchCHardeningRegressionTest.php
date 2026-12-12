<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\GovernanceAudit;
use App\Filament\Pages\RegistrarOverview;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermResources;
use App\Filament\Resources\CurriculumVersions\Pages\ReviewCurriculumVersion;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Resources\SchedulingDemands\SchedulingDemandResource;
use App\Models\CorVersion;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\OperationalEvent;
use App\Models\SchedulingDemand;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class Issue94BatchCHardeningRegressionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        foreach ([
            User::StaffRoleRegistrar,
            User::StaffRoleAcademicHead,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
            User::StaffRoleSystemSuperAdmin,
            'student',
            'applicant',
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_s2_scoped_stylesheets_load_on_governance_audit_and_scheduling_demands_and_omit_unrelated_pages(): void
    {
        $sysAdmin = $this->staff(User::StaffRoleSystemSuperAdmin);
        $governanceHtml = (string) $this->actingAs($sysAdmin)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin])
            ->get(GovernanceAudit::getUrl(panel: 'admin'))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/tala-term-planning[^"]*\.css/', $governanceHtml);
        $this->assertDoesNotMatchRegularExpression('/tala-catalog[^"]*\.css/', $governanceHtml);
        $this->assertDoesNotMatchRegularExpression('/tala-timetable[^"]*\.css/', $governanceHtml);

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $overviewHtml = (string) $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(RegistrarOverview::getUrl(panel: 'admin'))
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/tala-term-planning[^"]*\.css/', $overviewHtml);
        $this->assertDoesNotMatchRegularExpression('/tala-timetable[^"]*\.css/', $overviewHtml);
        $this->assertDoesNotMatchRegularExpression('/tala-catalog[^"]*\.css/', $overviewHtml);

        $demand = SchedulingDemand::factory()->create();
        $demandHtml = (string) $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(SchedulingDemandResource::getUrl('view', ['record' => $demand], panel: 'admin'))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/tala-term-planning[^"]*\.css/', $demandHtml);
        $this->assertMatchesRegularExpression('/tala-timetable[^"]*\.css/', $demandHtml);
    }

    public function test_p8_review_curriculum_version_denies_direct_download_skipped_rows_and_mutating_actions_for_read_only_staff(): void
    {
        $academicHead = $this->staff(User::StaffRoleAcademicHead);
        $draftCurriculum = CurriculumVersion::factory()->create([
            'state' => CurriculumVersion::StateDraft,
        ]);

        $this->actingAs($academicHead);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAcademicHead);

        Livewire::test(ReviewCurriculumVersion::class, ['record' => $draftCurriculum->getKey()])
            ->assertActionHidden('addBatch')
            ->assertActionHidden('addCurriculumRow')
            ->assertActionHidden('addExternalCompetency')
            ->call('downloadSkippedRowsCsv')
            ->assertForbidden();
    }

    public function test_p8_term_planning_and_enrollment_mutating_actions_deny_unauthorized_roles_directly(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);

        $this->actingAs($academicHead);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAcademicHead);

        $termClassesTest = Livewire::withQueryParams(['termId' => $term->id])->test(TermClasses::class);
        $this->assertFalse($termClassesTest->instance()->loadCurriculumSubjectsAction()->isAuthorized());
        $this->assertFalse($termClassesTest->instance()->addClassAction()->isAuthorized());

        $termResourcesTest = Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class);
        $this->assertFalse($termResourcesTest->instance()->sendAvailabilityReminderAction()->isAuthorized());

        $enrollment = Enrollment::factory()->create([
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);
        $cor = CorVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
        ]);
        $enrollment->update(['current_cor_version_id' => $cor->id]);
        TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_id' => $term->id,
            'credential_user_id' => $enrollment->credential_user_id,
        ]);
        OperationalEvent::factory()->create([
            'event_domain' => OperationalEvent::DomainNotifications,
            'event_type' => OperationalEvent::TypeOfficialEnrollmentEmail,
            'related_record_type' => Enrollment::class,
            'related_record_id' => $enrollment->id,
            'status' => OperationalEvent::StatusFailed,
        ]);

        $accounting = $this->staff(User::StaffRoleAccounting);
        $this->actingAs($accounting);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        $accountingEnrollment = Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getKey()]);
        $this->assertTrue($accountingEnrollment->instance()->exportTermAccountAction()->isAuthorized());
        $accountingEnrollment->assertActionDoesNotExist('resendOfficialEnrollmentEmail');

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        $registrarEnrollment = Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getKey()]);
        $this->assertFalse($registrarEnrollment->instance()->exportTermAccountAction()->isAuthorized());
        $registrarEnrollment->assertActionVisible('resendOfficialEnrollmentEmail');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['stored-code']);

        return $user;
    }
}
