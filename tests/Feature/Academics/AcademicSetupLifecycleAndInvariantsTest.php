<?php

namespace Tests\Feature\Academics;

use App\Actions\AcademicSetup\CurriculumSpreadsheetImportService;
use App\Actions\AcademicSetup\CurriculumSpreadsheetParser;
use App\Actions\AcademicSetup\CurriculumVersionLifecycleService;
use App\Actions\AcademicSetup\CurriculumWorkbenchService;
use App\Actions\Admissions\AdmissionCycleReadinessService;
use App\Actions\Admissions\PublishAdmissionCycle;
use App\Actions\Admissions\ResolveAdmissionEntryCycle;
use App\Actions\Applicants\AdmissionWindowService;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Actions\Calendar\TermCalendarPackageReadinessService;
use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Filament\Applicant\Pages\Application;
use App\Filament\Resources\CalendarEvents\Pages\CreateCalendarEvent;
use App\Filament\Resources\Courses\Pages\ViewCourse;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\FeePlans\Pages\ListFeePlans;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseRequirement;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermDatedException;
use App\Models\TermOffering;
use App\Models\User;
use App\Queries\Academics\ActiveTermResolver;
use App\Queries\PublicAcademicCalendarQuery;
use App\Support\FacultyActiveTermResolver;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class AcademicSetupLifecycleAndInvariantsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(config('database.test_database'), DB::connection()->getDatabaseName());

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $rolePermissions = [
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
            User::StaffRoleAcademicHead => [
                'authorize-overrides',
                'view-global-records',
            ],
            User::StaffRoleFaculty => [],
            'applicant' => [],
            'student' => [],
        ];

        foreach ($rolePermissions as $role => $permissions) {
            foreach ($permissions as $permission) {
                if (! Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    Permission::findOrCreate($permission, 'web');
                }
            }

            $roleModel = Role::query()->where('name', $role)->where('guard_name', 'web')->first()
                ?? Role::findOrCreate($role, 'web');

            $expected = collect($permissions)->sort()->values()->all();
            $current = $roleModel->permissions()->pluck('name')->sort()->values()->all();
            if ($current !== $expected) {
                $roleModel->syncPermissions($permissions);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Mail::fake();
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_active_term_resolver_prefers_in_session_term_over_future_active_and_wires_all_consumers(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        // Isolate baseline active terms/packages inside this test transaction.
        TermCalendarPackage::query()->update(['state' => TermCalendarPackage::StateClosed]);
        Term::query()->where('state', Term::StateActive)->update(['state' => Term::StateClosed]);

        $todayManila = CarbonImmutable::parse('2026-10-15', 'Asia/Manila');
        $this->travelTo($todayManila->setTime(10, 0));

        $ay = AcademicYear::factory()->create([
            'label' => '2026-2027',
            'starts_on' => '2026-08-01',
            'ends_on' => '2027-07-31',
            'state' => AcademicYear::StateActive,
        ]);

        $endedActive = Term::factory()->for($ay)->create([
            'type' => Term::TypeSpecialTerm,
            'label' => 'Ended Active Term',
            'state' => Term::StateActive,
            'starts_on' => '2026-06-01',
            'ends_on' => '2026-07-15',
        ]);
        $inSessionNoCal = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'In-Session Without Calendar',
            'state' => Term::StateActive,
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-15',
        ]);
        $inSessionWithCal = Term::factory()->for($ay)->create([
            'type' => Term::TypeSecondSemester,
            'label' => 'In-Session Operational',
            'state' => Term::StateActive,
            'starts_on' => '2026-08-15',
            'ends_on' => '2026-12-20',
        ]);
        $futureActiveWithCal = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'Future Active Term',
            'state' => Term::StateActive,
            'starts_on' => '2027-01-10',
            'ends_on' => '2027-05-20',
        ]);
        $draftWithCal = Term::factory()->for($ay)->create([
            'type' => Term::TypeSpecialTerm,
            'label' => 'Future Draft Term',
            'state' => Term::StateDraft,
            'starts_on' => '2027-06-01',
            'ends_on' => '2027-07-15',
        ]);

        $this->createActivatedPackage($registrar, $inSessionWithCal);
        $this->createActivatedPackage($registrar, $futureActiveWithCal);
        $this->createActivatedPackage($registrar, $draftWithCal);
        $draftWithCal->refresh()->update(['state' => Term::StateDraft]);

        $orderedIds = ActiveTermResolver::orderedActive($todayManila)->pluck('id')->all();
        $this->assertSame([
            $inSessionWithCal->id,
            $inSessionNoCal->id,
            $futureActiveWithCal->id,
            $endedActive->id,
        ], $orderedIds);
        $this->assertSame($inSessionWithCal->id, ActiveTermResolver::resolveOperational($todayManila)?->id);

        // Consumers prefer in-session active term over future active term, and public calendar hides Draft terms.
        $this->assertSame($inSessionWithCal->id, app(FacultyActiveTermResolver::class)->resolveId($faculty));

        $feePlansPage = Livewire::actingAs($accounting)->test(ListFeePlans::class)->instance();
        $this->assertSame($inSessionWithCal->id, $feePlansPage->activeFeePlanTerm()?->id);

        $enrollmentsPage = Livewire::actingAs($accounting)->test(ListEnrollments::class)->instance();
        $this->assertSame($inSessionWithCal->id, $enrollmentsPage->accountingActiveTerm()?->id);

        $publicTitles = array_column(app(PublicAcademicCalendarQuery::class)->get(), 'title');
        $this->assertSame([
            'In-Session Operational · 2026-2027',
            'Future Active Term · 2026-2027',
        ], $publicTitles);
        $this->assertNotContains('Future Draft Term · 2026-2027', $publicTitles);

        // When all active terms have ended, ActiveTermResolver falls back to the most recently ended active term.
        $afterAll = CarbonImmutable::parse('2027-08-05', 'Asia/Manila');
        $this->assertSame($futureActiveWithCal->id, ActiveTermResolver::resolveOperational($afterAll)?->id);
    }

    public function test_admission_cycle_decouples_from_active_term_and_notifies_accounting_on_publish(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $activeAccounting = $this->staff(User::StaffRoleAccounting);
        $disabledAccounting = User::factory()->create(['status' => User::StatusDisabled]);
        $disabledAccounting->assignRole(User::StaffRoleAccounting);

        // Clean any competing open cycles inside this transaction.
        AdmissionCycle::query()->where('state', AdmissionCycle::StatePublished)->update(['state' => AdmissionCycle::StateCancelled]);

        $ay = AcademicYear::factory()->create([
            'label' => '2027-2028',
            'starts_on' => '2027-08-01',
            'ends_on' => '2028-05-31',
            'state' => AcademicYear::StateDraft,
            'is_operational' => true,
        ]);
        $draftFutureTerm = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'state' => Term::StateDraft,
            'starts_on' => '2027-08-02',
            'ends_on' => '2027-12-15',
        ]);

        $program = Program::factory()->create([
            'code' => 'BSIT-DEC',
            'name' => 'Bachelor of Science in Information Technology',
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_year_id' => $ay->id,
            'added_by' => $registrar->id,
        ]);

        $cycle = AdmissionCycle::factory()->for($draftFutureTerm)->create([
            'code' => 'ADM-DRAFT-2027',
            'label' => 'AY 2027-2028 Draft Term Cycle',
            'state' => AdmissionCycle::StateDraft,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(14),
            'correction_closes_at' => now()->addDays(21),
            'requirements_due_at' => now()->addDays(30),
            'payment_due_at' => now()->addDays(35),
            'period_ends_at' => now()->addDays(45),
            'registrar_owner_id' => $registrar->id,
        ]);
        $cycle->programs()->attach($program->id, [
            'accepts_first_year' => true,
            'accepts_transferee' => false,
        ]);

        $reqSet = AdmissionRequirementSet::factory()->for($cycle)->create([
            'application_path' => AdmissionCycle::PathFirstYear,
            'state' => AdmissionRequirementSet::StateDraft,
        ]);
        AdmissionRequirement::factory()->for($reqSet, 'requirementSet')->create([
            'credential_classification' => AdmissionRequirement::ClassificationCoreFirstYearCompletionCredential,
            'exception_permitted' => false,
        ]);
        $reqSet->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'effective_at' => now()->subMinute(),
            'published_at' => now()->subMinute(),
        ]);

        $readiness = app(AdmissionCycleReadinessService::class)->for($cycle->fresh());
        $this->assertTrue($readiness['ready']);
        $this->assertSame([], $readiness['blockers']);

        $published = app(PublishAdmissionCycle::class)->execute($cycle, $registrar, 'BOT-2027-01');
        $this->assertSame(AdmissionCycle::StatePublished, $published->state);

        // Accounting receives proactive notification with Fee Plans link.
        $accountingNotices = $activeAccounting->notifications()->get()
            ->filter(fn ($n): bool => str_contains((string) data_get($n->data, 'title'), 'Admission cycle published'));
        $this->assertCount(1, $accountingNotices);
        $this->assertSame(
            route('filament.admin.resources.fee-plans.index', ['term' => $draftFutureTerm->id], absolute: false),
            data_get($accountingNotices->first()->data, 'actions.0.url'),
        );
        $this->assertCount(0, $disabledAccounting->notifications()->get());

        // Downstream public / applicant / entry cycle resolvers accept Draft-term published cycle.
        $windows = app(AdmissionWindowService::class);
        $this->assertTrue($windows->hasOpenAdmissionsWindow());
        $this->assertTrue($windows->isAdmissionsWindowOpenForTerm($draftFutureTerm->id));
        $this->assertSame($published->id, $windows->currentCycle()?->id);
        $this->assertSame($published->id, app(ResolveAdmissionEntryCycle::class)->resolve($program->id, AdmissionApplication::PathFirstYear)->id);
        $this->assertTrue(Application::openAdmissionCyclesQuery()->whereKey($published->id)->exists());

        $this->get('/')
            ->assertOk()
            ->assertViewHas('admissionsOpen', true)
            ->assertViewHas('openIntakeCount', 1)
            ->assertViewHas('acceptingProgramIds', [$program->id]);

        $applicationPage = new class extends Application
        {
            /** @return array<int, string> */
            public function exposeOptions(int $cycleId, string $path): array
            {
                return $this->officialProgramOptions($cycleId, $path);
            }
        };
        $this->assertArrayHasKey($program->id, $applicationPage->exposeOptions(0, AdmissionApplication::PathFirstYear));

        // Closed / non-operational targets remain blocked.
        $draftFutureTerm->update(['state' => Term::StateClosed]);
        $closedProjection = app(AdmissionCycleReadinessService::class)->for($published->fresh());
        $this->assertFalse($closedProjection['ready']);
        $this->assertContains('target_term_and_dates', collect($closedProjection['blockers'])->pluck('code')->all());

        $draftFutureTerm->update(['state' => Term::StateDraft]);
        $ay->update(['state' => AcademicYear::StateArchived]);
        $archivedAyProjection = app(AdmissionCycleReadinessService::class)->for($published->fresh());
        $this->assertFalse($archivedAyProjection['ready']);
        $this->assertContains('target_term_and_dates', collect($archivedAyProjection['blockers'])->pluck('code')->all());

        $ay->update(['state' => AcademicYear::StateActive, 'is_operational' => false]);
        $historicalAyProjection = app(AdmissionCycleReadinessService::class)->for($published->fresh());
        $this->assertFalse($historicalAyProjection['ready']);
        $this->assertContains('target_term_and_dates', collect($historicalAyProjection['blockers'])->pluck('code')->all());
    }

    public function test_enrollment_readiness_scopes_missing_fee_plans_to_offered_programs_and_extends_accounting_alerts(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $ay = AcademicYear::factory()->create([
            'label' => '2028-2029',
            'starts_on' => '2028-08-01',
            'ends_on' => '2029-05-31',
            'state' => AcademicYear::StateActive,
            'is_operational' => true,
        ]);
        $draftIntakeTerm = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'Intake Semester',
            'state' => Term::StateDraft,
            'starts_on' => '2028-08-05',
            'ends_on' => '2028-12-15',
        ]);
        $activeTimetableTerm = Term::factory()->for($ay)->create([
            'type' => Term::TypeSecondSemester,
            'label' => 'Published Timetable Term',
            'state' => Term::StateActive,
            'starts_on' => '2029-01-10',
            'ends_on' => '2029-05-20',
        ]);

        $offeredProgram = Program::factory()->create(['code' => 'BSCS-OFF', 'name' => 'BS Computer Science', 'is_active' => true]);
        $dormantProgram = Program::factory()->create(['code' => 'BSBA-DORM', 'name' => 'Dormant Program', 'is_active' => true]);

        $cv = CurriculumVersion::factory()->for($offeredProgram)->create(['state' => CurriculumVersion::StateActive]);
        $spec = CourseSpecification::factory()->create(['state' => CourseSpecification::StateActive]);
        $entry = CurriculumEntry::factory()->for($cv)->for($spec, 'courseSpecification')->create();

        TermOffering::factory()->for($activeTimetableTerm)->for($entry, 'curriculumEntry')->create(['state' => TermOffering::StateScheduled]);
        PublishedTimetableVersion::factory()->create(['term_id' => $activeTimetableTerm->id, 'state' => PublishedTimetableVersion::StatePublished]);

        $cycle = AdmissionCycle::factory()->for($draftIntakeTerm)->published()->create([
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(20),
            'registrar_owner_id' => $registrar->id,
        ]);
        $cycle->programs()->attach($offeredProgram->id, ['accepts_first_year' => true, 'accepts_transferee' => false]);

        $readinessQuery = app(EnrollmentStartReadinessQuery::class);

        $missingActive = $readinessQuery->programsMissingPublishedFeePlan($activeTimetableTerm)->pluck('id')->all();
        $this->assertContains($offeredProgram->id, $missingActive);
        $this->assertNotContains($dormantProgram->id, $missingActive);

        $missingDraft = $readinessQuery->programsMissingPublishedFeePlan($draftIntakeTerm)->pluck('id')->all();
        $this->assertContains($offeredProgram->id, $missingDraft);
        $this->assertNotContains($dormantProgram->id, $missingDraft);

        $alerts = collect($readinessQuery->accountingReadinessAlerts())->keyBy('term_id');
        $this->assertTrue($alerts->has($activeTimetableTerm->id));
        $this->assertTrue($alerts->has($draftIntakeTerm->id));
        $this->assertSame([$offeredProgram->id], array_column($alerts[$activeTimetableTerm->id]['missing_programs'], 'id'));
    }

    public function test_curriculum_lifecycle_blocks_duplicate_courses_self_prereqs_cycles_inactive_program_and_bad_authz(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $lifecycle = app(CurriculumVersionLifecycleService::class);

        $program = Program::factory()->create(['code' => 'BSIT-INV', 'is_active' => true, 'duration_years' => 4]);
        $draft = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateDraft]);

        $courseA = Course::factory()->create(['code' => 'INV101']);
        $courseB = Course::factory()->create(['code' => 'INV102']);
        $courseC = Course::factory()->create(['code' => 'INV103']);

        $specA1 = $this->readySpec($courseA, 'Subject A v1');
        $specA2 = $this->readySpec($courseA, 'Subject A v2');
        $specB = $this->readySpec($courseB, 'Subject B');
        $specC = $this->readySpec($courseC, 'Subject C');

        // Self-prerequisite on A1, cycle A -> B -> C -> A, and duplicate Course A placements.
        $specA1->requirements()->create([
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'SELF',
            'related_course_id' => $courseA->id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);
        $specA1->requirements()->create([
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'CYCLE-AB',
            'related_course_id' => $courseB->id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 2,
        ]);
        $specB->requirements()->create([
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'CYCLE-BC',
            'related_course_id' => $courseC->id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);
        $specC->requirements()->create([
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'CYCLE-CA',
            'related_course_id' => $courseA->id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);

        CurriculumEntry::factory()->for($draft)->for($specA1, 'courseSpecification')->create(['year_level' => '1', 'term_type' => Term::TypeFirstSemester]);
        CurriculumEntry::factory()->for($draft)->for($specA2, 'courseSpecification')->create(['year_level' => '2', 'term_type' => Term::TypeFirstSemester]);
        CurriculumEntry::factory()->for($draft)->for($specB, 'courseSpecification')->create(['year_level' => '1', 'term_type' => Term::TypeSecondSemester]);
        CurriculumEntry::factory()->for($draft)->for($specC, 'courseSpecification')->create(['year_level' => '2', 'term_type' => Term::TypeSecondSemester]);

        $program->update(['is_active' => false]);

        $errors = $lifecycle->readinessErrors($draft->fresh());
        $joined = implode("\n", $errors);

        $this->assertStringContainsString('is inactive', $joined);
        $this->assertStringContainsString('placed more than once', $joined);
        $this->assertStringContainsString('cannot list itself as a prerequisite', $joined);
        $this->assertStringContainsString('Prerequisite cycle detected', $joined);

        try {
            $lifecycle->activate($registrar, $draft->fresh());
            $this->fail('Expected activate() to reject inactive program / duplicate course / self-prereq / cycle.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('curriculum_version', $exception->errors());
        }

        // Verify retire / addBatch / removeBatch enforce non-copy authorization cleanly.
        $ay = AcademicYear::factory()->create();
        $cleanProgram = Program::factory()->create(['code' => 'BSIT-AUTH', 'is_active' => true]);
        $activeCurriculum = CurriculumVersion::factory()->for($cleanProgram)->create(['state' => CurriculumVersion::StateActive]);

        foreach ([$academicHead, $faculty] as $unauthorized) {
            try {
                $lifecycle->addBatch($unauthorized, $activeCurriculum, $ay);
                $this->fail('Unauthorized user must not add batch.');
            } catch (AuthorizationException) {
            }

            try {
                $lifecycle->retire($unauthorized, $activeCurriculum);
                $this->fail('Unauthorized user must not retire curriculum.');
            } catch (AuthorizationException) {
            }
        }

        $batch = $lifecycle->addBatch($registrar, $activeCurriculum, $ay);
        $this->assertModelExists($batch);
        $lifecycle->removeBatch($registrar, $activeCurriculum, $ay);
        $retired = $lifecycle->retire($registrar, $activeCurriculum);
        $this->assertSame(CurriculumVersion::StateSuperseded, $retired->state);
    }

    public function test_workbench_import_prune_view_course_guards_and_program_cycle_helpers(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $workbench = app(CurriculumWorkbenchService::class);

        $programA = Program::factory()->create(['code' => 'PROG-A', 'is_active' => true, 'duration_years' => 4]);
        $programB = Program::factory()->create(['code' => 'PROG-B', 'is_active' => true, 'duration_years' => 4]);
        $draftA = CurriculumVersion::factory()->for($programA)->create(['state' => CurriculumVersion::StateDraft]);
        $draftB = CurriculumVersion::factory()->for($programB)->create(['state' => CurriculumVersion::StateDraft]);

        // 1. findMatchingActiveSpecification compares classification, description, modalities, and same_faculty_default.
        $course = Course::factory()->create(['code' => 'MAT101', 'state' => Course::StateActive]);
        $activeSpec = CourseSpecification::factory()->for($course)->create([
            'title' => 'Discrete Math',
            'description' => 'Original description',
            'credit_units' => 3.00,
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'same_faculty_default' => true,
            'state' => CourseSpecification::StateActive,
        ]);
        CourseComponent::factory()->for($activeSpec)->create([
            'component_type' => CourseComponent::TypeLecture,
            'meeting_pattern' => '2x90',
            'weekly_contact_hours' => 3.00,
            'room_type_default' => CourseComponent::RoomTypeLectureRoom,
        ]);

        $mismatchedEntry = $workbench->quickPlaceSubject($registrar, $draftA, [
            'code' => 'mat 101',
            'title' => 'Discrete Math',
            'description' => 'Updated description',
            'credit_units' => 3,
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
            'year_level' => 1,
            'term_type' => Term::TypeFirstSemester,
            'room_schedule_preset' => 'lecture',
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace, CourseSpecification::ModalityOnline],
            'same_faculty_default' => false,
        ]);
        $this->assertNotSame($activeSpec->id, $mismatchedEntry->course_specification_id);
        $this->assertSame(CourseSpecification::StateDraft, $mismatchedEntry->courseSpecification->state);

        // 2. assignSpecificationToCurricula reports already-placed curricula in skipped_programs.
        $assignResult = $workbench->assignSpecificationToCurricula($registrar, $activeSpec, [
            'apply_to' => 'selected',
            'curriculum_version_ids' => [$draftA->id, $draftB->id],
            'placement_year_level' => 1,
            'placement_term_type' => Term::TypeFirstSemester,
        ]);
        $this->assertSame(1, $assignResult['added_curricula']);
        $this->assertCount(1, $assignResult['skipped_programs']);
        $this->assertStringContainsString('PROG-A', $assignResult['skipped_programs'][0]);

        // 3. ImportModeReplaceDraft prunes orphaned DRAFT-* CourseSpecification forks.
        $orphanFork = CourseSpecification::factory()->for($course)->create([
            'revision_code' => 'DRAFT-ORPHAN-TEST',
            'state' => CourseSpecification::StateDraft,
            'title' => 'Orphan Fork',
            'credit_units' => 3.00,
        ]);
        $draftToReplace = CurriculumVersion::factory()->for($programA)->create(['state' => CurriculumVersion::StateDraft]);
        CurriculumEntry::factory()->for($draftToReplace)->for($orphanFork, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
        ]);

        $parser = app(CurriculumSpreadsheetParser::class);
        $importService = app(CurriculumSpreadsheetImportService::class);
        $csvPath = $this->createCsvFile([
            ['Subject Code', 'Subject Name', 'Units', 'Lec Hours/Week', 'Lab Hours/Week', 'Year Level', 'Semester'],
            ['REP202', 'New Replacement Subject', 3, 3, 0, 1, '1st Semester'],
        ]);
        $parsed = $parser->parseRows($csvPath, 0, $parser->extractSheet($csvPath, 0)['suggested_mapping'], 'csv');
        $preview = $importService->buildPreview($parsed, $draftToReplace, importMode: CurriculumSpreadsheetImportService::ImportModeReplaceDraft);
        $importService->commitImport($registrar, $preview['rows'], $draftToReplace, skipBlocked: true, importMode: CurriculumSpreadsheetImportService::ImportModeReplaceDraft);

        $this->assertDatabaseMissing('course_specifications', ['id' => $orphanFork->id]);
        $this->assertDatabaseHas('course_specifications', ['id' => $activeSpec->id]);

        // 4. ViewCourse::editRevisionAction enforces readinessErrors (0 units on ORDINARY) & self-prereq, and editCourseDetailsAction uses canonical code SSoT.
        $draftCourse = Course::factory()->create(['code' => 'VC101']);
        $draftSpec = $this->readySpec($draftCourse, 'View Course Draft', CourseSpecification::StateDraft);
        $otherCourse = Course::factory()->create(['code' => 'VC102']);
        $this->assertSame('VC101', CurriculumWorkbenchService::normalizeCourseCode(' vc  101 '));

        $this->actingAs($registrar);
        Livewire::test(ViewCourse::class, ['record' => $draftCourse->id])
            ->callAction('editCourseDetails', data: ['code' => 'vc 102'])
            ->assertHasActionErrors(['code']);
        $this->assertSame('VC101', $draftCourse->fresh()->code);

        Livewire::test(ViewCourse::class, ['record' => $draftCourse->id])
            ->callAction('editRevision', data: [
                'title' => 'View Course Draft',
                'credit_units' => 0,
                'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
                'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
                'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
                'same_faculty_default' => true,
            ])
            ->assertHasActionErrors(['credit_units']);
        $this->assertSame('3.00', (string) $draftSpec->fresh()->credit_units);

        $editPage = Livewire::test(ViewCourse::class, ['record' => $draftCourse->id])->mountAction('editRevision');
        $editPage->set('mountedActions.0.data.requirements', [
            'self_item' => [
                'rule_type' => CourseRequirement::TypePrerequisite,
                'group_key' => 'SELF-TEST',
                'related_course_id' => $draftCourse->id,
                'state' => CourseRequirement::StateActive,
                'sequence' => 1,
            ],
        ])->callMountedAction()->assertHasActionErrors(['requirements']);
        $this->assertSame(0, $draftSpec->fresh()->requirements()->count());

        // 5. Program::openCycleApplicantsCount & isOnlyActiveProgramInOpenCycle check opens_at and sibling admissionsAvailability.
        $ay = AcademicYear::factory()->create(['state' => AcademicYear::StateActive]);
        $term = Term::factory()->for($ay)->create(['state' => Term::StateActive]);
        $futureCycle = AdmissionCycle::factory()->for($term)->published()->create([
            'opens_at' => now()->addDays(5),
            'closes_at' => now()->addDays(20),
            'registrar_owner_id' => $registrar->id,
        ]);
        $openCycle = AdmissionCycle::factory()->for($term)->published()->create([
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(20),
            'registrar_owner_id' => $registrar->id,
        ]);

        $progMain = Program::factory()->create(['code' => 'MAIN-P', 'is_active' => true]);
        $progNoBatchSibling = Program::factory()->create(['code' => 'NOBATCH-P', 'is_active' => true]);
        $mainCv = CurriculumVersion::factory()->for($progMain)->create(['state' => CurriculumVersion::StateActive]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $progMain->id,
            'curriculum_version_id' => $mainCv->id,
            'academic_year_id' => $ay->id,
            'added_by' => $registrar->id,
        ]);

        $futureCycle->programs()->attach([$progMain->id, $progNoBatchSibling->id]);
        $openCycle->programs()->attach([$progMain->id, $progNoBatchSibling->id]);

        AdmissionApplication::factory()->create([
            'admission_cycle_id' => $futureCycle->id,
            'term_id' => $term->id,
            'program_id' => $progMain->id,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);

        $this->assertSame(0, $progMain->openCycleApplicantsCount());
        $this->assertTrue($progMain->isOnlyActiveProgramInOpenCycle());

        // Giving the sibling a batch curriculum makes it actually available, lifting the sole-program lock.
        $siblingCv = CurriculumVersion::factory()->for($progNoBatchSibling)->create(['state' => CurriculumVersion::StateActive]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $progNoBatchSibling->id,
            'curriculum_version_id' => $siblingCv->id,
            'academic_year_id' => $ay->id,
            'added_by' => $registrar->id,
        ]);
        $this->assertFalse($progMain->isOnlyActiveProgramInOpenCycle());
    }

    public function test_calendar_readiness_core_signature_utc_audit_section_policy_and_multirole_calendar_event_form(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);
        $dualUser = $this->staff(User::StaffRoleRegistrar);
        $dualUser->assignRole(User::StaffRoleFaculty);

        // 1. TermCalendarPackageReadinessService handles null admin dates safely with datedExceptions and validates TZ-free 30-min slots.
        $term = Term::factory()->create([
            'state' => Term::StateDraft,
            'starts_on' => '2026-08-01',
            'ends_on' => '2026-12-15',
        ]);
        $nullAdminPackage = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateDraft,
            'administrative_starts_on' => '2026-08-01',
            'administrative_ends_on' => '2026-12-15',
        ]);
        $nullAdminPackage->setAttribute('administrative_starts_on', null);
        $nullAdminPackage->setAttribute('administrative_ends_on', null);
        $nullAdminPackage->setRelation('datedExceptions', collect([
            new TermDatedException([
                'starts_on' => '2026-09-10',
                'ends_on' => '2026-09-10',
                'exception_type' => 'Holiday',
                'label' => 'Special Holiday',
                'blocks_teaching' => true,
            ]),
        ]));

        $previousTz = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Kathmandu'); // +05:45 non-half-hour boundary TZ that broke strtotime() % 1800
            $readiness = app(TermCalendarPackageReadinessService::class)->for($nullAdminPackage);
            $this->assertFalse($readiness['ready']);
            $this->assertContains('calendar_bounds_invalid', collect($readiness['blockers'])->pluck('code')->all());

            $validGridPkg = TermCalendarPackage::factory()->for($term)->create([
                'version' => 2,
                'state' => TermCalendarPackage::StateDraft,
                'administrative_starts_on' => '2026-08-01',
                'administrative_ends_on' => '2026-12-15',
                'classes_start_on' => '2026-08-10',
                'classes_end_on' => '2026-12-05',
            ]);
            $validGridPkg->teachingGridRows()->create([
                'day_of_week' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '17:30:00',
                'breaks' => [['starts_at' => '12:00:00', 'ends_at' => '13:00:00']],
            ]);
            $tzReadiness = app(TermCalendarPackageReadinessService::class)->for($validGridPkg->fresh());
            $this->assertTrue($tzReadiness['ready']);
        } finally {
            date_default_timezone_set($previousTz);
        }

        // 2. coreSignature ignores cosmetic label/authority_reference typos on datedExceptions.
        $exception = TermDatedException::query()->create([
            'term_calendar_package_id' => $validGridPkg->id,
            'starts_on' => '2026-09-18',
            'ends_on' => '2026-09-18',
            'exception_type' => 'Holiday',
            'label' => 'Foundaton Day Typo',
            'blocks_teaching' => true,
            'authority_reference' => 'MEMO-DRAFT-1',
        ]);
        $signatureBefore = $validGridPkg->fresh()->coreSignature();
        $exception->update(['label' => 'Foundation Day', 'authority_reference' => 'MEMO-FINAL-9']);
        $this->assertSame($signatureBefore, $validGridPkg->fresh()->coreSignature());

        $exception->update(['blocks_teaching' => false, 'exception_type' => 'InformationOnly']);
        $this->assertNotSame($signatureBefore, $validGridPkg->fresh()->coreSignature());

        // 3. ActivateTermCalendarPackage notifies active Accounting users.
        app(ActivateTermCalendarPackage::class)->execute($validGridPkg->fresh(), $registrar);
        $this->assertTrue($accounting->notifications()->get()->contains(
            fn ($n): bool => str_contains((string) data_get($n->data, 'title'), 'Term calendar activated'),
        ));

        // 4. CalendarPhaseGateService::recordEnrollmentEditGateBlock writes UTC created_at / updated_at.
        $evaluatedManila = CarbonImmutable::parse('2026-10-15 00:30:00', 'Asia/Manila'); // 2026-10-14 16:30:00 UTC
        try {
            app(CalendarPhaseGateService::class)->assertEnrollmentEditWindowOpen($term->id, $evaluatedManila);
            $this->fail('Expected CalendarGateViolation when enrollment window is not configured.');
        } catch (CalendarGateViolation) {
        }
        $logRow = DB::table('activity_log')
            ->where('log_name', 'calendar_gate')
            ->where('subject_id', $term->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($logRow);
        $this->assertSame('2026-10-14 16:30:00', $logRow->created_at);
        $this->assertSame('2026-10-14 16:30:00', $logRow->updated_at);

        // 5. SectionPolicy grants AcademicHead read parity on view while keeping viewAny/mutations restricted.
        $offering = TermOffering::factory()->for($term)->create();
        $section = Section::factory()->for($offering, 'termOffering')->create();
        $this->assertTrue($academicHead->can('view', $section));
        $this->assertFalse($academicHead->can('viewAny', Section::class));
        $this->assertFalse($academicHead->can('update', $section));
        $this->assertTrue($registrar->can('view', $section));
        $this->assertTrue($registrar->can('viewAny', Section::class));

        // 6. CalendarEventForm shows faculty_user_id and state for dual-role Registrar+Faculty (both default/no-session and Registrar workspace).
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        session()->forget(WorkspaceContextResolver::SessionKey);
        Livewire::actingAs($dualUser)
            ->withQueryParams(['termId' => $term->id])
            ->test(CreateCalendarEvent::class)
            ->assertFormFieldVisible('faculty_user_id')
            ->assertFormFieldVisible('state');

        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Livewire::actingAs($dualUser)
            ->withQueryParams(['termId' => $term->id])
            ->test(CreateCalendarEvent::class)
            ->assertFormFieldVisible('faculty_user_id')
            ->assertFormFieldVisible('state');

        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleFaculty);
        Livewire::actingAs($dualUser)
            ->withQueryParams(['termId' => $term->id])
            ->test(CreateCalendarEvent::class)
            ->assertForbidden();
        session()->forget(WorkspaceContextResolver::SessionKey);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['recovery-code']);

        return $user;
    }

    private function createActivatedPackage(User $registrar, Term $term): TermCalendarPackage
    {
        $package = TermCalendarPackage::factory()->for($term)->create([
            'administrative_starts_on' => $term->starts_on?->toDateString(),
            'administrative_ends_on' => $term->ends_on?->toDateString(),
            'classes_start_on' => $term->starts_on?->toDateString(),
            'classes_end_on' => $term->ends_on?->toDateString(),
            'special_term_schedule_basis' => $term->type === Term::TypeSpecialTerm ? 'Approved Summer Schedule Memo' : null,
            'recorded_by' => $registrar->id,
        ]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [['starts_at' => '12:00:00', 'ends_at' => '13:00:00']],
        ]);

        return app(ActivateTermCalendarPackage::class)->execute($package, $registrar);
    }

    private function readySpec(Course $course, string $title, string $state = CourseSpecification::StateActive): CourseSpecification
    {
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => $title,
            'credit_units' => 3.00,
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'same_faculty_default' => true,
            'state' => $state,
        ]);
        CourseComponent::factory()->for($spec)->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.00,
            'meeting_pattern' => '2x90',
            'room_type_default' => CourseComponent::RoomTypeLectureRoom,
        ]);

        return $spec;
    }

    /**
     * @param  list<list<mixed>>  $rows
     */
    private function createCsvFile(array $rows): string
    {
        $dir = storage_path('app/private/test-imports');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.'replace-draft-'.uniqid().'.csv';
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->fail('Unable to create temporary CSV fixture.');
        }

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        fclose($handle);

        return $path;
    }
}
