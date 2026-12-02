<?php

namespace Tests\Feature;

use App\Actions\SystemAdministration\StaffInvitationService;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\Enrollment;
use App\Models\IrregularEnrollmentRequest;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Database\Seeders\AdmissionsAcceptanceSeeder;
use Database\Seeders\AllStatesQaShowcaseSeeder;
use Database\Seeders\ClientAlignedAcceptanceBaselineSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ServitechPhStandardMockSeeder;
use Database\Seeders\TAL96D4BAcceptanceStateSeeder;
use Database\Seeders\TAL96D5BAcceptanceStateSeeder;
use Database\Seeders\TAL96D5E1ExplorationPersonaSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WaveARouteThrottlingAndSeederGuardsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', ...User::staffRoleNames()] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public function test_staff_invitation_post_activation_regenerates_session_id(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['status' => User::StatusActive]);
        $admin->assignRole(User::StaffRoleSystemSuperAdmin);

        $result = app(StaffInvitationService::class)->invite($admin, [
            'email' => 'wavea.staff.activation@example.test',
            'first_name' => 'Wave',
            'last_name' => 'Staff',
            'roles' => [User::StaffRoleFaculty],
        ]);

        $this->get(route('staff-invitations.activate', [
            'invitation' => $result->invitation,
            'token' => $result->plainTextToken,
        ]))->assertOk();

        $sessionIdBeforeActivation = session()->getId();
        $this->assertNotSame('', $sessionIdBeforeActivation);

        $this->post(route('staff-invitations.accept', $result->invitation), [
            'token' => $result->plainTextToken,
            'password' => 'a very strong passphrase 2026!',
            'password_confirmation' => 'a very strong passphrase 2026!',
        ])->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));

        $this->assertAuthenticatedAs($result->invitation->user->fresh());
        $this->assertNotSame($sessionIdBeforeActivation, session()->getId());
    }

    public function test_public_recovery_and_session_expire_routes_have_throttle_middleware_and_enforce_rate_limits(): void
    {
        $statusRoute = Route::getRoutes()->getByName('applications.status.show');
        $expireRoute = Route::getRoutes()->getByName('session.expire');

        $this->assertNotNull($statusRoute);
        $this->assertNotNull($expireRoute);
        $this->assertContains('throttle:30,1', $statusRoute->gatherMiddleware());
        $this->assertContains('throttle:30,1', $expireRoute->gatherMiddleware());

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->get(route('applications.status.show'))->assertOk();
        }

        $this->get(route('applications.status.show'))->assertStatus(429);
    }

    public function test_private_download_print_and_export_routes_carry_throttle_middleware(): void
    {
        $expectedThrottledRoutes = [
            'cor.print',
            'admissions.application.acknowledgment',
            'admissions.evidence.download',
            'admissions.evidence.view',
            'finance.statement',
            'finance.payments.acknowledgement',
            'finance.payment-evidence.download',
            'finance.payment-evidence.view',
            'finance.exports.download',
            'faculty.schedule.print',
            'student.schedule.print',
            'timetable.version.print',
            'grade-rosters.print',
            'grade-rosters.csv',
            'student-academics.unofficial-record',
            'transcripts.preview',
            'transcript-snapshots.show',
        ];

        foreach ($expectedThrottledRoutes as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Expected route [{$routeName}] to exist.");
            $this->assertContains(
                'throttle:60,1',
                $route->gatherMiddleware(),
                "Expected route [{$routeName}] to carry throttle:60,1 middleware.",
            );
        }
    }

    public function test_download_irregular_documents_rejects_path_traversal_and_does_not_leak_base_temp_file(): void
    {
        Storage::fake('local');

        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $registrar->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $registrar->saveAppAuthenticationRecoveryCodes(['registrar-code']);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole(['student', 'applicant']);
        $studentProfile = StudentProfile::factory()->for($studentUser)->create();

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
        $enrollment = Enrollment::factory()->for($studentProfile)->for($term)->create([
            'credential_user_id' => $studentUser->id,
            'admission_application_id' => $application->id,
            'status' => 'draft',
        ]);

        Storage::disk('local')->put('secrets/confidential.txt', 'do-not-leak');

        $irregularRequest = IrregularEnrollmentRequest::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_profile_id' => $studentProfile->id,
            'supporting_documents' => [
                'irregular-requests/../secrets/confidential.txt',
                "irregular-requests/bad\0file.pdf",
                'irregular-requests\\..\\secrets\\confidential.txt',
                '../secrets/confidential.txt',
                'irregular-requests/./missing.pdf',
            ],
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($registrar)
            ->test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->assertSuccessful()
            ->mountAction('downloadIrregularDocuments')
            ->assertNotFound();

        Storage::disk('local')->put('irregular-requests/doc-one.pdf', 'pdf-content-1');
        Storage::disk('local')->put('irregular-requests/doc-two.pdf', 'pdf-content-2');
        $irregularRequest->update([
            'supporting_documents' => [
                'irregular-requests/../secrets/confidential.txt',
                'irregular-requests/doc-one.pdf',
                'irregular-requests/doc-two.pdf',
            ],
        ]);

        $beforeTempFiles = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'irr*') ?: [];

        Livewire::actingAs($registrar)
            ->test(ViewEnrollment::class, ['record' => $enrollment->getRouteKey()])
            ->callAction('downloadIrregularDocuments')
            ->assertFileDownloaded('irregular-application-'.$enrollment->id.'.zip');

        $afterTempFiles = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'irr*') ?: [];
        $newTempFiles = array_values(array_diff($afterTempFiles, $beforeTempFiles));

        foreach ($newTempFiles as $tempFile) {
            $this->assertStringEndsWith('.zip', $tempFile, 'Empty base tempnam file without .zip must not be leaked.');
            @unlink($tempFile);
        }
    }

    /** @return array<string, array{class-string}> */
    public static function guardedSeeders(): array
    {
        return [
            'ServitechPhStandardMockSeeder' => [ServitechPhStandardMockSeeder::class],
            'AllStatesQaShowcaseSeeder' => [AllStatesQaShowcaseSeeder::class],
            'ClientAlignedAcceptanceBaselineSeeder' => [ClientAlignedAcceptanceBaselineSeeder::class],
            'AdmissionsAcceptanceSeeder' => [AdmissionsAcceptanceSeeder::class],
            'TAL96D4BAcceptanceStateSeeder' => [TAL96D4BAcceptanceStateSeeder::class],
            'TAL96D5BAcceptanceStateSeeder' => [TAL96D5BAcceptanceStateSeeder::class],
            'TAL96D5E1ExplorationPersonaSeeder' => [TAL96D5E1ExplorationPersonaSeeder::class],
        ];
    }

    #[DataProvider('guardedSeeders')]
    public function test_qa_and_mock_seeders_throw_in_production_and_non_local_environments(string $seederClass): void
    {
        foreach (['production', 'staging'] as $blockedEnv) {
            $this->app->detectEnvironment(fn (): string => $blockedEnv);

            try {
                app($seederClass)->run();
                $this->fail("{$seederClass} must refuse to run in {$blockedEnv}.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('local and testing', $exception->getMessage());
            } finally {
                $this->app->detectEnvironment(fn (): string => 'testing');
            }
        }
    }

    public function test_admissions_acceptance_seeder_still_runs_cleanly_in_local_and_testing(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);

        Term::factory()->create([
            'state' => Term::StateActive,
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-20',
        ]);

        foreach (['DBM', 'DIT', 'DTHM'] as $code) {
            Program::factory()->create(['code' => $code, 'is_active' => true]);
        }

        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $this->app->detectEnvironment(fn (): string => 'local');

        try {
            $this->seed(AdmissionsAcceptanceSeeder::class);
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }

        $this->assertDatabaseHas('admission_cycles', ['code' => 'CYCLE-2026-A']);
    }
}
