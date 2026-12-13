<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Cor\BuildCorOutput;
use App\Filament\Applicant\Pages\Application;
use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Pages\Auth\AccountSecurity;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Pages\PaymentChannels;
use App\Filament\Pages\SystemHealth;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\Courses\Pages\ImportCatalogSubjects;
use App\Filament\Resources\CurriculumVersions\Pages\ReviewCurriculumVersion;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Student\Pages\CorView;
use App\Filament\Student\Pages\Finance;
use App\Filament\Student\Pages\Profile;
use App\Models\CorVersion;
use App\Models\Course;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\OutputAccessLog;
use App\Models\Program;
use App\Models\RegistrationProposalItem;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermOffering;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

final class Issue94BatchDHardeningRegressionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        $this->seed(DatabaseSeeder::class);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_s4_system_health_deduplicates_capture_and_rejects_locked_property_tampering(): void
    {
        $sysAdmin = $this->staff(User::StaffRoleSystemSuperAdmin);
        $this->actingAs($sysAdmin);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleSystemSuperAdmin);

        $component = Livewire::test(SystemHealth::class)
            ->assertOk()
            ->assertSee('App & Database')
            ->assertSee('Job Queue')
            ->assertSee('Mail / SMTP')
            ->assertSee('Scheduling Solver');

        $capture = $component->get('capture');
        $this->assertArrayHasKey('rows', $capture);
        $this->assertArrayNotHasKey('local_rows', $capture);
        $this->assertArrayNotHasKey('external_rows', $capture);
        $this->assertCount(4, $capture['rows']);

        $this->assertLockedPropertyRejectsUpdate($component, 'capture', ['rows' => []]);
        $this->assertLockedPropertyRejectsUpdate($component, 'captureStale', true);
        $this->assertLockedPropertyRejectsUpdate($component, 'captureNotice', 'Tampered');

        $component->callAction('refreshLocalEvidence')->assertOk();
        $refreshedCapture = $component->get('capture');
        $this->assertArrayHasKey('rows', $refreshedCapture);
        $this->assertArrayNotHasKey('local_rows', $refreshedCapture);
        $this->assertArrayNotHasKey('external_rows', $refreshedCapture);
    }

    public function test_s4_payment_channels_and_list_enrollments_reject_locked_property_tampering(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $this->actingAs($accounting);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);

        $channels = Livewire::test(PaymentChannels::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($channels, 'isEditing', true);
        $this->assertLockedPropertyRejectsUpdate($channels, 'sourceVersion', 999);
        $this->assertLockedPropertyRejectsUpdate($channels, 'updatedAt', 'tampered');
        $this->assertLockedPropertyRejectsUpdate($channels, 'savedSnapshot', ['tampered' => true]);

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);

        $enrollments = Livewire::test(ListEnrollments::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($enrollments, 'finalizationResults', [['case' => 'forged']]);
    }

    public function test_s4_additional_server_owned_properties_reject_client_tampering(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);

        $security = Livewire::test(AccountSecurity::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($security, 'editingCredentials', true);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $planning = Livewire::withQueryParams(['termId' => $term->id])->test(TermClasses::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($planning, 'termAutoSelected', true);
        $this->assertLockedPropertyRejectsUpdate($planning, 'termAutoSelectBasis', 'tampered');
        $this->assertLockedPropertyRejectsUpdate($planning, 'generationFailure', ['title' => 'forged']);

        $curriculum = CurriculumVersion::factory()->create(['state' => CurriculumVersion::StateDraft]);
        $review = Livewire::test(ReviewCurriculumVersion::class, ['record' => $curriculum->getKey()])->assertOk();
        $this->assertLockedPropertyRejectsUpdate($review, 'recentlyMovedEntries', [1 => ['code' => 'FORGED']]);

        $timetable = Livewire::withQueryParams(['termId' => $term->id])->test(TermTimetable::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($timetable, 'watchingPendingRunId', 999);

        $grades = Livewire::test(GradesAndCompletion::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($grades, 'selectedIncResultId', 999);

        $importCatalog = Livewire::test(ImportCatalogSubjects::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($importCatalog, 'maxUnlockedStep', 3);
        $this->assertLockedPropertyRejectsUpdate($importCatalog, 'uploadError', 'Tampered');
        $this->assertLockedPropertyRejectsUpdate($importCatalog, 'mappingErrors', ['code' => 'Tampered']);
        $this->assertLockedPropertyRejectsUpdate($importCatalog, 'trackedFixRowKeys', ['row-1']);

        $applicant = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $applicant->assignRole('applicant');

        $assisted = Livewire::withQueryParams(['applicant' => $applicant->id])->test(AssistedAdmissionApplication::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($assisted, 'applicantId', 999);

        auth()->logout();
        session()->forget(WorkspaceContextResolver::SessionKey);

        $login = Livewire::test(ContextualLogin::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($login, 'requestedContext', 'admin');
        $this->assertLockedPropertyRejectsUpdate($login, 'rateLimitedUntil', 9999999999);
        $this->assertLockedPropertyRejectsUpdate($login, 'rateLimitRemainingSeconds', 99);
        $this->assertLockedPropertyRejectsUpdate($login, 'rateLimitTotalSeconds', 99);
        $this->assertLockedPropertyRejectsUpdate($login, 'rateLimitContext', 'tampered');

        $this->actingAs($applicant);
        session()->forget(WorkspaceContextResolver::SessionKey);
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $application = Livewire::test(Application::class)->assertOk();
        $this->assertLockedPropertyRejectsUpdate($application, 'savingDraft', true);
        $this->assertLockedPropertyRejectsUpdate($application, 'saveStatus', 'failed');
        $this->assertLockedPropertyRejectsUpdate($application, 'saveStatusMessage', 'Tampered');
    }

    public function test_s4_student_pages_remove_bloated_view_projections_from_livewire_snapshots_and_render_identically(): void
    {
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $profile = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $this->actingAs($studentUser);
        Filament::setCurrentPanel(Filament::getPanel('student'));

        $profilePage = Livewire::test(Profile::class)
            ->assertOk()
            ->assertSee($profile->student_number);

        $profileSnapshotData = $profilePage->snapshot['data'] ?? [];
        $this->assertArrayNotHasKey('profileSections', $profileSnapshotData);
        $this->assertArrayNotHasKey('correctionHistory', $profileSnapshotData);
        $this->assertArrayNotHasKey('studiesPanel', $profileSnapshotData);
        $this->assertArrayNotHasKey('recordPanel', $profileSnapshotData);
        $this->assertNotEmpty($profilePage->get('profileSections'));
        $this->assertIsArray($profilePage->get('studiesPanel'));
        $this->assertIsArray($profilePage->get('recordPanel'));

        $financePage = Livewire::test(Finance::class)->assertOk();
        $financeSnapshotData = $financePage->snapshot['data'] ?? [];
        $this->assertArrayNotHasKey('finance', $financeSnapshotData);
        $this->assertIsArray($financePage->get('finance'));
        $this->assertLockedPropertyRejectsUpdate($financePage, 'showHistory', true);
        $this->assertLockedPropertyRejectsUpdate($financePage, 'pastAccountId', 999);

        $corPage = Livewire::test(CorView::class)->assertOk();
        $corSnapshotData = $corPage->snapshot['data'] ?? [];
        $this->assertArrayNotHasKey('cor', $corSnapshotData);
        $this->assertIsArray($corPage->get('cor'));
        $this->assertLockedPropertyRejectsUpdate($corPage, 'isPreviousTermFallback', true);

        $profilePage->call('$refresh')->assertOk()->assertSee($profile->student_number);
        $financePage->call('refreshFinance')->assertOk();
        $financePage->call('$refresh')->assertOk();
    }

    public function test_s4_student_profile_with_proposed_subjects_and_cor_view_refresh_behave_safely(): void
    {
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create([
            'program_id' => $program->id,
            'state' => CurriculumVersion::StateActive,
        ]);
        $course = Course::factory()->create();
        $specification = CourseSpecification::factory()->create([
            'course_id' => $course->id,
            'credit_units' => 3.0,
        ]);
        $entry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $specification->id,
            'year_level' => '2nd Year',
            'term_label' => '1st Semester',
        ]);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => $entry->id,
        ]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id]);
        $profile = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 1,
            'state' => RegistrationProposalVersion::StateIssued,
            'purpose' => RegistrationProposalVersion::PurposeInitial,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'curriculum_version_id' => $curriculum->id,
            'prepared_by' => $registrar->id,
            'prepared_at' => now(),
            'issued_by' => $registrar->id,
            'issued_at' => now(),
        ]);
        RegistrationProposalItem::factory()->create([
            'registration_proposal_version_id' => $proposal->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'course_code_snapshot' => $course->code,
            'course_title_snapshot' => $specification->title,
            'units_snapshot' => 3.00,
        ]);
        $enrollment->update(['current_proposal_version_id' => $proposal->id]);

        $this->actingAs($studentUser);
        Filament::setCurrentPanel(Filament::getPanel('student'));

        $profilePage = Livewire::test(Profile::class)
            ->assertOk()
            ->assertSee('Second Year')
            ->assertSee('Subjects ready to review');
        $profilePage->call('$refresh')->assertOk()->assertSee('Second Year');

        $snapshot = [
            'case_reference' => $enrollment->case_reference,
            'student_number' => $profile->student_number,
            'student_name' => $profile->first_name.' '.$profile->last_name,
            'program_id' => $program->id,
            'program_code' => $program->code,
            'program_name' => $program->name,
            'curriculum_version_id' => $curriculum->id,
            'term_id' => $term->id,
            'term_label' => $term->label,
            'proposal_version_id' => $proposal->id,
            'assessment_total' => '5000.00',
            'fees' => [['label' => 'Tuition', 'amount' => '5000.00']],
            'courses' => [[
                'course_enrollment_id' => null,
                'proposal_item_id' => null,
                'section_id' => $section->id,
                'section_code' => $section->code,
                'course_code' => $course->code,
                'course_title' => $specification->title,
                'units' => '3.00',
                'meetings' => [],
            ]],
            'issued_at' => now()->toIso8601String(),
        ];
        $cor = CorVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 1,
            'registration_proposal_version_id' => $proposal->id,
            'published_timetable_version_id' => $proposal->published_timetable_version_id,
            'snapshot' => $snapshot,
            'content_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'issued_by' => $registrar->id,
            'issued_at' => now(),
        ]);
        $enrollment->update([
            'status' => 'officially_enrolled',
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
            'current_cor_version_id' => $cor->id,
        ]);

        $logsBefore = OutputAccessLog::query()
            ->where('output_type', BuildCorOutput::OutputType)
            ->where('actor_user_id', $studentUser->id)
            ->count();

        $corPage = Livewire::test(CorView::class)
            ->assertOk()
            ->assertSee($course->code);

        $logsAfterMount = OutputAccessLog::query()
            ->where('output_type', BuildCorOutput::OutputType)
            ->where('actor_user_id', $studentUser->id)
            ->count();
        $this->assertSame($logsBefore + 1, $logsAfterMount);

        $corPage->call('$refresh')->assertOk()->assertSee($course->code);
        $logsAfterRefresh = OutputAccessLog::query()
            ->where('output_type', BuildCorOutput::OutputType)
            ->where('actor_user_id', $studentUser->id)
            ->count();
        $this->assertSame($logsAfterMount, $logsAfterRefresh);
    }

    public function test_s3_admin_panel_provider_builds_canonical_navigation_for_all_five_staff_roles(): void
    {
        $method = new ReflectionMethod(AdminPanelProvider::class, 'staffNavigation');
        $provider = new AdminPanelProvider($this->app);

        foreach ([
            User::StaffRoleRegistrar => ['Overview'],
            User::StaffRoleAccounting => ['Overview', 'Fee plans', 'Student accounts', 'Payment channels'],
            User::StaffRoleFaculty => ['Overview', 'My schedule', 'Academic calendar', 'My availability', 'Class list & grades'],
            User::StaffRoleAcademicHead => ['Academic Oversight', 'School Resources'],
            User::StaffRoleSystemSuperAdmin => ['Users & Access', 'Public Content', 'System Health', 'Governance & Audit'],
        ] as $role => $expectedTopLabels) {
            $user = $this->staff($role);
            $this->actingAs($user);
            session()->put(WorkspaceContextResolver::SessionKey, $role);

            $navigation = $method->invoke($provider, new NavigationBuilder);
            $labels = collect($navigation->getNavigation())
                ->flatMap(fn ($group): array => $group->getItems())
                ->map(fn ($item): string => $item->getLabel())
                ->all();

            foreach ($expectedTopLabels as $expectedLabel) {
                $this->assertContains($expectedLabel, $labels, "Missing top-level navigation item [{$expectedLabel}] for role [{$role}].");
            }
        }
    }

    public function test_s3_view_enrollment_preserves_registrar_and_accounting_actions_and_presentation_after_decomposition(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $enrollment = Enrollment::factory()->create([
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_id' => $term->id,
            'credential_user_id' => $enrollment->credential_user_id,
        ]);

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);

        $registrarPage = Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getKey()])->assertOk();
        $this->assertLockedPropertyRejectsUpdate($registrarPage, 'fromTab', 'accounts');
        $this->assertLockedPropertyRejectsUpdate($registrarPage, 'reviewedProposalVersionId', 999);
        $this->assertLockedPropertyRejectsUpdate($registrarPage, 'financeExportFailed', true);
        $this->assertLockedPropertyRejectsUpdate($registrarPage, 'reviewedPayments', [1 => 'forged']);
        $this->assertIsArray($registrarPage->instance()->registrarRequirements());
        $this->assertIsArray($registrarPage->instance()->adjustmentViewData());
        $this->assertSame('prepareProposal', $registrarPage->instance()->prepareProposalAction()->getName());
        $this->assertSame('finalizeOfficialEnrollment', $registrarPage->instance()->finalizeOfficialEnrollmentAction()->getName());
        $this->assertSame('dropCourse', $registrarPage->instance()->dropCourseAction()->getName());

        $accounting = $this->staff(User::StaffRoleAccounting);
        $this->actingAs($accounting);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);

        $accountingPage = Livewire::test(ViewEnrollment::class, ['record' => $enrollment->getKey()])->assertOk();
        $this->assertIsArray($accountingPage->instance()->accountingViewData());
        $this->assertSame('verifyPaymentEvidence', $accountingPage->instance()->verifyPaymentEvidenceAction()->getName());
        $this->assertSame('recordOnsitePayment', $accountingPage->instance()->recordOnsitePaymentAction()->getName());
        $this->assertSame('exportTermAccount', $accountingPage->instance()->exportTermAccountAction()->getName());
    }

    private function assertLockedPropertyRejectsUpdate(object $component, string $property, mixed $value): void
    {
        try {
            $component->set($property, $value);
            $this->fail("Expected locked property [{$property}] to reject client updates.");
        } catch (CannotUpdateLockedPropertyException) {
            $this->addToAssertionCount(1);
        }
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
