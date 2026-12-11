<?php

namespace Tests\Feature;

use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Completion\RecordTranscriptRequest;
use App\Actions\Completion\TranscriptPreview;
use App\Actions\Integrations\SchedulingSolver\SchedulingSolverTransportException;
use App\Actions\Scheduling\ScheduleSolverDispatchLifecycleService;
use App\Actions\SystemAdministration\SystemHealthPresenter;
use App\Filament\Pages\Auth\AccountSecurity;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Pages\RegistrarOverview;
use App\Filament\Pages\TermCalendar;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\GradeRosters\Pages\ListGradeRosters;
use App\Filament\Resources\Rooms\Pages\ListRooms;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\StudentLifecycleChanges\Pages\ListStudentLifecycleChanges;
use App\Filament\Resources\Terms\Pages\ViewTerm;
use App\Http\Middleware\NoStoreSensitiveOutput;
use App\Models\AcademicYear;
use App\Models\CorVersion;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FaqEntry;
use App\Models\FinancialAccommodation;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\Program;
use App\Models\ScheduleGenerationRun;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class Issue94BatchAHardeningRegressionTest extends TestCase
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

    public function test_c1_application_routes_have_no_closures_and_legacy_redirects_preserve_behavior(): void
    {
        $applicationClosureRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(function (IlluminateRoute $route): bool {
                $name = (string) ($route->getName() ?? '');

                if (str_starts_with($name, 'boost.') || str_starts_with($name, 'storage.')) {
                    return false;
                }

                $uri = $route->uri();
                if ($uri === 'up' || str_starts_with($uri, 'livewire-')) {
                    return false;
                }

                return $route->getActionName() === 'Closure';
            })
            ->map(fn (IlluminateRoute $route): string => $route->uri().' ('.($route->getName() ?? 'unnamed').')')
            ->values()
            ->all();

        $this->assertSame([], $applicationClosureRoutes);

        // /application-status/{token?} still serves no-store recovery view.
        $this->get('/application-status/sample-token')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Legacy account-security routes forward query strings to panel AccountSecurity URL.
        foreach (['admin', 'student', 'applicant'] as $panelId) {
            $this->get("/{$panelId}/account-security?tab=mfa")
                ->assertRedirect(AccountSecurity::getUrl(panel: $panelId).'?tab=mfa');
        }

        // Legacy admin term-planning and FAQ redirects enforce authorization and forward query params.
        $registrar = $this->mfaStaff(User::StaffRoleRegistrar);
        $faculty = $this->mfaStaff(User::StaffRoleFaculty);
        $superAdmin = $this->mfaStaff(User::StaffRoleSystemSuperAdmin);
        Permission::query()->firstOrCreate(['name' => 'manage-faqs', 'guard_name' => 'web']);
        $superAdmin->givePermissionTo('manage-faqs');
        $faq = FaqEntry::factory()->create();

        $this->actingAs($registrar)
            ->get('/admin/rooms?tab=active')
            ->assertRedirectContains('/admin/term-planning/rooms?tab=active');

        $this->actingAs($faculty)
            ->get('/admin/rooms')
            ->assertForbidden();

        $this->actingAs($superAdmin->fresh())
            ->get("/admin/faq-entries/{$faq->id}/edit")
            ->assertRedirectContains("/faq-entries/{$faq->id}/edit");

        $this->actingAs($registrar)
            ->get("/admin/faq-entries/{$faq->id}/edit")
            ->assertForbidden();

        $this->actingAs($registrar)
            ->get('/admin/rooms/not-a-number')
            ->assertNotFound();
    }

    public function test_c2_system_health_accepts_loopback_local_http_in_production_and_rejects_non_loopback(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            Config::set('tala_integrations.scheduling_solver.driver', 'local_http');
            Config::set('tala_integrations.scheduling_solver.url', 'http://127.0.0.1:8080');

            $validCapture = app(SystemHealthPresenter::class)->capture();
            $validSolver = collect($validCapture['rows'])->firstWhere('key', 'solver');
            $this->assertNotNull($validSolver);
            $this->assertNotSame(SystemHealthPresenter::Unavailable, $validSolver['status']);

            Config::set('tala_integrations.scheduling_solver.url', 'http://192.168.1.50:8080');

            $invalidCapture = app(SystemHealthPresenter::class)->capture();
            $invalidSolver = collect($invalidCapture['rows'])->firstWhere('key', 'solver');
            $this->assertNotNull($invalidSolver);
            $this->assertSame(SystemHealthPresenter::Unavailable, $invalidSolver['status']);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_c5_accounting_promissory_cta_and_registrar_quick_search_use_filament_v5_params(): void
    {
        $accounting = $this->mfaStaff(User::StaffRoleAccounting);
        $registrar = $this->mfaStaff(User::StaffRoleRegistrar);
        Permission::query()->firstOrCreate(['name' => 'approve-documents', 'guard_name' => 'web']);
        $registrar->givePermissionTo('approve-documents');
        $registrar = $registrar->fresh();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $student = StudentProfile::factory()->create();

        Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);

        FinancialAccommodation::query()->create([
            'student_profile_id' => $student->id,
            'term_id' => $term->id,
            'balance_snapshot' => 5000.00,
            'covered_amount' => 5000.00,
            'basis' => FinancialAccommodation::BasisInstitutionalAccommodation,
            'promissory_required' => true,
            'allows_next_term_enrollment' => true,
            'authority' => 'Registrar / Accounting Test',
            'recorded_by' => $accounting->id,
            'status' => FinancialAccommodation::StatusPending,
            'effective_from' => now()->toDateString(),
            'expires_on' => now()->addMonth()->toDateString(),
        ]);

        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        $accountingHtml = Livewire::actingAs($accounting)
            ->test(ListEnrollments::class)
            ->assertSuccessful()
            ->html();

        $this->assertStringContainsString('tab=accounts', $accountingHtml);
        $this->assertStringContainsString('scope=all', $accountingHtml);
        $this->assertStringContainsString('filters%5Bpending_promissory_notes%5D%5BisActive%5D=1', $accountingHtml);
        $this->assertStringNotContainsString('activeTab=all_cases', $accountingHtml);
        $this->assertStringNotContainsString('tableFilters%5B', $accountingHtml);

        // Following the Accounting CTA preserves tab, all-terms scope, and the pending promissory filter in Filament 5.
        Livewire::actingAs($accounting)
            ->withQueryParams([
                'tab' => 'accounts',
                'scope' => 'all',
                'filters' => ['pending_promissory_notes' => ['isActive' => true]],
            ])
            ->test(ListEnrollments::class)
            ->assertSuccessful()
            ->assertSet('activeTab', 'accounts')
            ->assertSet('accountingScope', 'all')
            ->assertSet('tableFilters.pending_promissory_notes.isActive', true);

        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Livewire::actingAs($registrar)
            ->test(RegistrarOverview::class)
            ->assertSuccessful()
            ->set('lookupSearch', 'APP-999999')
            ->call('searchLearner')
            ->assertRedirect(ListAdmissionApplications::getUrl(['search' => 'APP-999999']));

        Livewire::actingAs($registrar)
            ->test(RegistrarOverview::class)
            ->assertSuccessful()
            ->set('lookupSearch', 'Dela Cruz')
            ->call('searchLearner')
            ->assertRedirect(GradesAndCompletion::getUrl(['viewTab' => 'academic-progress', 'search' => 'Dela Cruz']));

        // Target pages honor the `search` URL query parameter.
        Livewire::actingAs($registrar)
            ->withQueryParams(['search' => 'APP-999999'])
            ->test(ListAdmissionApplications::class)
            ->assertSuccessful()
            ->assertSet('tableSearch', 'APP-999999');

        Livewire::actingAs($registrar)
            ->withQueryParams(['viewTab' => 'academic-progress', 'search' => 'Dela Cruz'])
            ->test(GradesAndCompletion::class)
            ->assertSuccessful()
            ->assertSet('tableSearch', 'Dela Cruz');
    }

    public function test_c6_transcript_preview_maps_course_enrollment_statuses_to_human_readable_remarks(): void
    {
        $registrar = $this->mfaStaff(User::StaffRoleRegistrar);
        $program = Program::factory()->create();
        $academicYear = AcademicYear::factory()->create();
        $term = Term::factory()->create(['academic_year_id' => $academicYear->id, 'state' => Term::StateActive]);
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);
        $student = StudentProfile::factory()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'entry_academic_year_id' => $academicYear->id,
            'entry_term_id' => $term->id,
        ]);

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);

        $rows = [];
        foreach ([
            ['CS-101', CourseEnrollment::StatusActive, '1.50'],
            ['CS-102', CourseEnrollment::StatusDropped, 'DRP'],
            ['CS-103', CourseEnrollment::StatusWithdrawn, 'W'],
        ] as [$code, $status, $grade]) {
            $course = Course::factory()->create(['code' => $code]);
            $spec = CourseSpecification::factory()->create([
                'course_id' => $course->id,
                'title' => "Subject {$code}",
                'credit_units' => 3.00,
            ]);
            $entry = CurriculumEntry::factory()->create([
                'curriculum_version_id' => $curriculum->id,
                'course_specification_id' => $spec->id,
            ]);
            $offering = TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
            ]);
            $section = Section::factory()->create(['term_offering_id' => $offering->id]);
            $courseEnrollment = CourseEnrollment::factory()->create([
                'enrollment_id' => $enrollment->id,
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'status' => $status,
                'units_snapshot' => 3.00,
            ]);
            $roster = GradeRoster::factory()->create([
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'state' => GradeRoster::StateReleased,
            ]);
            $rosterRow = GradeRosterRow::factory()->create([
                'grade_roster_id' => $roster->id,
                'course_enrollment_id' => $courseEnrollment->id,
            ]);
            $event = GradeOutcomeEvent::factory()->create([
                'grade_roster_row_id' => $rosterRow->id,
                'result_code' => $grade,
            ]);

            $rows[] = [
                'course_specification' => $spec->load('course'),
                'term' => $term->load('academicYear'),
                'event' => $event,
                'course_enrollment' => $courseEnrollment,
                'units' => '3.00',
                'result' => $grade,
            ];
        }

        $projection = new class(collect($rows)) extends OfficialCourseResultProjection
        {
            /** @param Collection<int, array<string, mixed>> $stubRows */
            public function __construct(private readonly Collection $stubRows) {}

            public function forStudent(StudentProfile $student, ?Term $term = null): Collection
            {
                return $this->stubRows;
            }
        };

        $service = app(RecordTranscriptRequest::class);
        $request = $service->execute($student, $registrar, 'EXT-TOR-REMARKS', now('Asia/Manila')->toDateString());
        $request = $service->prepare($request, $registrar, [
            'signatory_name' => 'Synthetic Registrar',
            'signatory_title' => 'College Registrar',
            'seal_placement_instruction' => 'Apply seal in certification box.',
        ]);

        $preview = (new TranscriptPreview($projection))->forRequest($request);
        $remarksByCode = collect($preview['academic_years'])
            ->flatten(1)
            ->pluck('remarks', 'course_code')
            ->all();

        $this->assertSame('Recorded', $remarksByCode['CS-101'] ?? null);
        $this->assertSame('Dropped', $remarksByCode['CS-102'] ?? null);
        $this->assertSame('Withdrawn', $remarksByCode['CS-103'] ?? null);
    }

    public function test_c9_dual_role_registrar_and_academic_head_is_writable_in_registrar_workspace_and_read_only_in_academic_head_workspace(): void
    {
        $dualRole = $this->mfaStaff(User::StaffRoleRegistrar);
        $dualRole->assignRole(User::StaffRoleAcademicHead);
        $dualRole = $dualRole->fresh();

        $headOnly = $this->mfaStaff(User::StaffRoleAcademicHead);
        $term = Term::factory()->create(['state' => Term::StateDraft]);

        // 1. Dual-role user in Registrar workspace is NOT locked out.
        $this->actingAs($dualRole);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);

        $resolver = app(WorkspaceContextResolver::class);
        $this->assertFalse($resolver->isAcademicHeadWorkspace($dualRole));
        $this->assertSame('Registrar', RoomResource::getNavigationGroup());
        $this->assertSame('Registrar', CalendarEventResource::getNavigationGroup());

        $registrarWorkbench = Livewire::actingAs($dualRole)
            ->withQueryParams(['termId' => $term->id])
            ->test(TermCalendar::class);
        $this->assertFalse($registrarWorkbench->instance()->isReadOnlyOversight());

        // Term Planning sub-resources and Term pages must not prepend Academic Oversight breadcrumbs in Registrar workspace.
        $registrarRooms = Livewire::actingAs($dualRole)
            ->withQueryParams(['termId' => $term->id])
            ->test(ListRooms::class)
            ->assertSuccessful();
        $this->assertNotContains('Academic Oversight', array_values($registrarRooms->instance()->getBreadcrumbs()));

        $registrarTerm = Livewire::actingAs($dualRole)
            ->test(ViewTerm::class, ['record' => $term->getRouteKey()])
            ->assertSuccessful();
        $this->assertNotContains('Academic oversight', array_values($registrarTerm->instance()->getBreadcrumbs()));

        // 2. Dual-role user switched to Academic Head workspace IS read-only across oversight surfaces.
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAcademicHead);
        $this->assertTrue($resolver->isAcademicHeadWorkspace($dualRole));
        $this->assertSame('Academic Head', RoomResource::getNavigationGroup());
        $this->assertSame('Academic Head', CalendarEventResource::getNavigationGroup());

        $headWorkbench = Livewire::actingAs($dualRole)
            ->withQueryParams(['termId' => $term->id])
            ->test(TermCalendar::class)
            ->assertSuccessful();
        $this->assertTrue($headWorkbench->instance()->isReadOnlyOversight());

        $headRooms = Livewire::actingAs($dualRole)
            ->withQueryParams(['termId' => $term->id])
            ->test(ListRooms::class)
            ->assertSuccessful();
        $this->assertContains('Academic Oversight', array_values($headRooms->instance()->getBreadcrumbs()));

        $headTerm = Livewire::actingAs($dualRole)
            ->test(ViewTerm::class, ['record' => $term->getRouteKey()])
            ->assertSuccessful();
        $this->assertContains('Academic oversight', array_values($headTerm->instance()->getBreadcrumbs()));

        $headLifecycle = Livewire::actingAs($dualRole)
            ->test(ListStudentLifecycleChanges::class)
            ->assertSuccessful();
        $this->assertContains('Academic Oversight', array_values($headLifecycle->instance()->getBreadcrumbs()));

        $headEnrollments = Livewire::actingAs($dualRole)
            ->test(ListEnrollments::class)
            ->assertSuccessful();
        $this->assertSame([], $headEnrollments->instance()->getTabs());

        $headGradeRosters = Livewire::actingAs($dualRole)
            ->test(ListGradeRosters::class)
            ->assertSuccessful();
        $this->assertSame('Course, class, term or faculty', $headGradeRosters->instance()->getTable()->getSearchPlaceholder());

        // 3. Single-role Academic Head remains read-only even without an explicit session workspace.
        $this->actingAs($headOnly);
        session()->forget(WorkspaceContextResolver::SessionKey);
        $this->assertTrue($resolver->isAcademicHeadWorkspace($headOnly));
    }

    public function test_c11_reconcile_stale_solver_runs_fails_orphaned_runs_and_schedule_uses_manila_timezone(): void
    {
        $registrar = $this->mfaStaff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateDraft]);

        $staleQueued = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'requested_by' => $registrar->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'candidate_key' => null,
        ]);
        DB::table('schedule_runs')->where('id', $staleQueued->id)->update(['updated_at' => now()->subMinutes(35)]);

        $staleDispatching = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'requested_by' => $registrar->id,
            'status' => ScheduleGenerationRun::StatusDispatching,
            'candidate_key' => null,
            'diagnostics' => ['solver_dispatch' => ['dispatch_cycle' => 1, 'last_attempt' => 2]],
        ]);
        DB::table('schedule_runs')->where('id', $staleDispatching->id)->update(['updated_at' => now()->subMinutes(30)]);

        $freshQueued = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'requested_by' => $registrar->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'candidate_key' => null,
        ]);

        $this->assertSame(0, Artisan::call('scheduling:reconcile-stale-runs', ['--timeout-minutes' => 20]));

        $this->assertSame(ScheduleGenerationRun::StatusFailed, $staleQueued->fresh()->status);
        $this->assertSame(ScheduleGenerationRun::StatusFailed, $staleDispatching->fresh()->status);
        $this->assertSame(ScheduleGenerationRun::StatusQueued, $freshQueued->fresh()->status);

        // Guard against race: if a worker claims/refreshes a run before the sweeper acquires the lock, staleBefore prevents killing it.
        $claimedBeforeSweep = app(ScheduleSolverDispatchLifecycleService::class)->finalizeUnhandledFailure(
            (int) $freshQueued->id,
            1,
            SchedulingSolverTransportException::permanent(
                SchedulingSolverTransportException::ClassificationTimeout,
                'Simulated late sweeper attempt',
            ),
            staleBefore: now()->subMinutes(20),
        );
        $this->assertFalse($claimedBeforeSweep);
        $this->assertSame(ScheduleGenerationRun::StatusQueued, $freshQueued->fresh()->status);

        $schedule = app(Schedule::class);
        $windowEvent = collect($schedule->events())->first(
            static fn (Event $event): bool => is_string($event->command)
                && str_contains($event->command, 'enrollment:dispatch-window-notifications'),
        );
        $this->assertInstanceOf(Event::class, $windowEvent);
        $this->assertSame(config('app.display_timezone', 'Asia/Manila'), $windowEvent->timezone);

        $staleSweeperEvent = collect($schedule->events())->first(
            static fn (Event $event): bool => is_string($event->command)
                && str_contains($event->command, 'scheduling:reconcile-stale-runs'),
        );
        $this->assertInstanceOf(Event::class, $staleSweeperEvent);
        $this->assertSame('*/10 * * * *', $staleSweeperEvent->expression);
        $this->assertTrue($staleSweeperEvent->withoutOverlapping);
    }

    public function test_c12_c14_composite_indexes_exist_and_prune_read_notifications_respects_90_day_window(): void
    {
        $expectedIndexes = [
            ['notifications', ['notifiable_type', 'notifiable_id', 'read_at', 'created_at']],
            ['activity_log', ['log_name', 'created_at']],
            ['activity_log', ['created_at']],
            ['irregular_enrollment_requests', ['state', 'submitted_at']],
            ['payment_evidence_versions', ['state', 'term_account_id', 'submitted_at']],
            ['grade_rosters', ['state', 'updated_at']],
            ['financial_accommodations', ['status', 'created_at']],
            ['official_output_restrictions', ['output_type', 'resolved_at']],
            ['enrollments', ['canonical_outcome', 'term_id']],
            ['applicant_intakes', ['application_state', 'updated_at']],
            ['inc_completion_submissions', ['state', 'submitted_at']],
        ];

        foreach ($expectedIndexes as [$table, $columns]) {
            $indexes = collect(DB::select(
                'SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_list FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? GROUP BY index_name',
                [$table],
            ))->pluck('columns_list')->all();

            $this->assertContains(
                implode(',', $columns),
                $indexes,
                'Missing composite index on '.$table.' ('.implode(', ', $columns).')',
            );
        }

        $user = User::factory()->create();
        $oldReadId = (string) Str::uuid();
        $recentReadId = (string) Str::uuid();
        $oldUnreadId = (string) Str::uuid();

        foreach ([
            [$oldReadId, now()->subDays(95), now()->subDays(95)],
            [$recentReadId, now()->subDays(30), now()->subDays(30)],
            [$oldUnreadId, null, now()->subDays(120)],
        ] as [$id, $readAt, $createdAt]) {
            DatabaseNotification::query()->create([
                'id' => $id,
                'type' => 'TestNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => ['title' => 'Test'],
                'read_at' => $readAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $this->assertSame(0, Artisan::call('notifications:prune-read', ['--days' => 90]));

        $this->assertDatabaseMissing('notifications', ['id' => $oldReadId]);
        $this->assertDatabaseHas('notifications', ['id' => $recentReadId]);
        $this->assertDatabaseHas('notifications', ['id' => $oldUnreadId]);
    }

    public function test_c13_sensitive_output_routes_apply_no_store_middleware_and_accounting_cor_back_link_targets_enrollment(): void
    {
        $sensitiveRouteNames = [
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
            'grade-rosters.grade-sheet',
            'student-academics.unofficial-record',
            'student-academics.certificate-of-grades',
            'transcripts.preview',
            'transcript-snapshots.show',
        ];

        foreach ($sensitiveRouteNames as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Expected route {$routeName} to exist.");
            $this->assertContains(
                NoStoreSensitiveOutput::class,
                $route->gatherMiddleware(),
                "Route {$routeName} must apply NoStoreSensitiveOutput middleware.",
            );
        }

        // Verify Accounting-copy COR print renders no-store Cache-Control and routes back to Enrollment view, not /student/cor.
        $accountingRegistrar = $this->mfaStaff(User::StaffRoleAccounting);
        $accountingRegistrar->assignRole(User::StaffRoleRegistrar);
        $accountingRegistrar = $accountingRegistrar->fresh();
        $student = StudentProfile::factory()->create();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $corVersion = CorVersion::factory()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 1,
        ]);
        $enrollment->update(['current_cor_version_id' => $corVersion->id]);

        $response = $this->actingAs($accountingRegistrar)
            ->get(route('cor.print', $enrollment));

        $response->assertOk();
        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $response->assertSee(EnrollmentResource::getUrl('view', ['record' => $enrollment]), false);
        $response->assertSee('Back to enrollment');
        $response->assertDontSee('/student/cor');
    }

    public function test_p2_tala_wizard_script_includes_asset_version_query_parameter(): void
    {
        $source = file_get_contents(app_path('Support/TalaPanelTheme.php'));
        $this->assertIsString($source);
        $this->assertStringContainsString("asset('js/tala-wizard.js').'?v='.self::publicAssetVersion('js/tala-wizard.js')", $source);
    }

    private function mfaStaff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('TESTSECRETKEY1234');
        $user->saveAppAuthenticationRecoveryCodes(['TEST-RECOVERY-0001']);

        return $user->fresh();
    }
}
