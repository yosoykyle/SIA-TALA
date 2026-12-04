<?php

namespace Tests\Feature\Academics;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\SchoolResources;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermResources;
use App\Filament\Resources\AcademicYears\AcademicYearResource;
use App\Filament\Resources\AcademicYears\Pages\CreateAcademicYear;
use App\Filament\Resources\AcademicYears\Pages\EditAcademicYear;
use App\Filament\Resources\Courses\Pages\ListCourses;
use App\Filament\Resources\CurriculumVersions\Pages\ListCurriculumVersions;
use App\Filament\Resources\FacultyTermLoadOverrides\Pages\CreateFacultyTermLoadOverride;
use App\Filament\Resources\FacultyTermLoadOverrides\Pages\EditFacultyTermLoadOverride;
use App\Filament\Resources\Programs\Pages\ListPrograms;
use App\Filament\Resources\Programs\Pages\ViewProgram;
use App\Filament\Resources\Programs\Tables\ProgramsTable;
use App\Filament\Resources\Rooms\Pages\EditRoom;
use App\Filament\Resources\Terms\Pages\EditTerm;
use App\Filament\Resources\Terms\Pages\ListTerms;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\FacultyQualification;
use App\Models\FacultyTermLoadOverride;
use App\Models\FeePlan;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class AcademicSetupConsolidationAndOversightTest extends TestCase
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
            User::StaffRoleAcademicHead => [
                'authorize-overrides',
                'view-global-records',
            ],
            User::StaffRoleFaculty => [],
        ];

        foreach ($rolePermissions as $role => $permissions) {
            foreach ($permissions as $permission) {
                if (! Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    Permission::findOrCreate($permission, 'web');
                }
            }

            $roleModel = Role::query()->where('name', $role)->where('guard_name', 'web')->first()
                ?? Role::findOrCreate($role, 'web');
            $roleModel->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_school_resources_edit_room_and_edit_term_use_impact_guard_and_stale_draft_runs(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $ay = AcademicYear::factory()->create(['state' => AcademicYear::StateActive]);
        $term = Term::factory()->for($ay)->create([
            'state' => Term::StateActive,
            'default_max_units' => 24,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);

        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['code' => 'CONS101']);
        $spec = CourseSpecification::factory()->for($course)->create([
            'state' => CourseSpecification::StateActive,
            'credit_units' => 6,
        ]);
        $component = CourseComponent::factory()->for($spec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLaboratory,
            'room_type_default' => Room::TypeLaboratory,
            'required_room_feature_keys' => ['AIR_CONDITIONED'],
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'term_type' => $term->type,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'capacity' => 35,
            'state' => Section::StateOpen,
        ]);
        $group = SectionDeliveryGroup::factory()->for($section)->create(['expected_count' => 35]);
        $demand = SchedulingDemand::factory()->create([
            'term_offering_id' => $offering->id,
            'course_component_id' => $component->id,
            'section_delivery_group_id' => $group->id,
            'source_snapshot' => [
                'room_type_requirement' => Room::TypeLaboratory,
                'required_room_feature_keys' => ['AIR_CONDITIONED'],
            ],
        ]);

        $room = Room::factory()->create([
            'code' => 'CONS-LAB',
            'room_type' => Room::TypeLaboratory,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $room->features()->create(['feature_key' => 'AIR_CONDITIONED']);

        FacultyQualification::factory()->for($faculty, 'faculty')->for($course)->for($registrar, 'recorder')->create([
            'is_active' => true,
        ]);

        $publishedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $publishedRun->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'consol-guard-'.$term->id),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);

        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $room->code,
        ]);

        $draftRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ]);

        $this->actingAs($registrar);

        // 1. SchoolResources exposes "Open" CTA and blocks deactivating room assigned to PublishedTimetableMeeting.
        Livewire::withQueryParams(['tab' => 'rooms'])
            ->test(SchoolResources::class)
            ->assertTableActionHasLabel('inspectRoom', 'Open', $room)
            ->callTableAction('deactivateRoom', $room)
            ->assertNotified('Cannot deactivate CONS-LAB');
        $this->assertTrue((bool) $room->fresh()->is_active);

        // 2. EditRoom blocks reducing capacity / changing type / deactivating against PublishedTimetableMeeting.
        Livewire::test(EditRoom::class, ['record' => $room->id])
            ->fillForm([
                'room_type' => Room::TypeLectureRoom,
                'capacity' => 20,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasFormErrors(['room_type', 'capacity', 'is_active']);

        // 3. SchoolResources and TermResources both block removing faculty subject assigned to PublishedTimetableMeeting.
        Livewire::withQueryParams(['tab' => 'faculty'])
            ->test(SchoolResources::class)
            ->callTableAction('editFacultySubjects', $faculty, data: [
                'program_filter' => 'all',
                'course_ids' => [],
                'retained_course_ids' => [],
            ])
            ->assertHasTableActionErrors(['course_ids']);

        $this->assertTrue(
            FacultyQualification::query()
                ->where('faculty_user_id', $faculty->id)
                ->where('course_id', $course->id)
                ->where('is_active', true)
                ->exists(),
        );

        Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'faculty'])
            ->test(TermResources::class)
            ->callTableAction('editFacultySubjects', 'faculty-'.$faculty->id, data: [
                'program_filter' => 'all',
                'course_ids' => [],
                'retained_course_ids' => [],
            ])
            ->assertHasTableActionErrors(['course_ids']);

        // 4. EditTerm blocks lowering default_max_units below assigned faculty units without override,
        //    and marks active draft runs Stale when lowering safely above the assigned floor.
        Livewire::test(EditTerm::class, ['record' => $term->id])
            ->fillForm(['default_max_units' => 3])
            ->call('save')
            ->assertHasFormErrors(['default_max_units']);
        $this->assertEquals(24.0, (float) $term->fresh()->default_max_units);
        $this->assertSame('UnderReview', $draftRun->fresh()->candidate_state);

        Livewire::test(EditTerm::class, ['record' => $term->id])
            ->fillForm(['default_max_units' => 18])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEquals(18.0, (float) $term->fresh()->default_max_units);
        $this->assertSame('Stale', $draftRun->fresh()->candidate_state);
    }

    public function test_faculty_term_load_override_standalone_enforces_closed_term_and_floor_and_stales_drafts(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $otherFaculty = $this->staff(User::StaffRoleFaculty);

        $closedTerm = Term::factory()->create([
            'state' => Term::StateClosed,
            'default_max_units' => 21,
        ]);
        $activeTerm = Term::factory()->create([
            'state' => Term::StateActive,
            'default_max_units' => 15,
        ]);
        $package = TermCalendarPackage::factory()->for($activeTerm)->create(['state' => TermCalendarPackage::StateActive]);

        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['code' => 'LOAD201']);
        $spec = CourseSpecification::factory()->for($course)->create([
            'state' => CourseSpecification::StateActive,
            'credit_units' => 18,
        ]);
        $component = CourseComponent::factory()->for($spec, 'courseSpecification')->create();
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'term_type' => $activeTerm->type,
        ]);
        $offering = TermOffering::factory()->for($activeTerm)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'state' => Section::StateOpen,
        ]);
        $group = SectionDeliveryGroup::factory()->for($section)->create(['expected_count' => 30]);
        $demand = SchedulingDemand::factory()->create([
            'term_offering_id' => $offering->id,
            'course_component_id' => $component->id,
            'section_delivery_group_id' => $group->id,
        ]);

        $publishedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $activeTerm->id,
            'status' => ScheduleGenerationRun::StatusPublished,
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $activeTerm->id,
            'schedule_run_id' => $publishedRun->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'load-guard-'.$activeTerm->id),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);

        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'day_of_week' => 2,
            'starts_at' => '09:00:00',
            'ends_at' => '12:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => 'TBA',
        ]);

        $draftRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $activeTerm->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ]);

        $this->actingAs($registrar);

        // 1. Standalone create rejects Closed term.
        Livewire::withQueryParams(['termId' => $closedTerm->id])
            ->test(CreateFacultyTermLoadOverride::class)
            ->fillForm([
                'faculty_user_id' => $otherFaculty->id,
                'approved_overload_units' => 3,
                'authority' => 'Memo 2026-01',
                'reason' => 'Closed term attempt',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['term_id']);

        // 2. Standalone create rejects overload below published load floor (15 + 0 < 18).
        Livewire::withQueryParams(['termId' => $activeTerm->id])
            ->test(CreateFacultyTermLoadOverride::class)
            ->fillForm([
                'faculty_user_id' => $faculty->id,
                'approved_overload_units' => 0,
                'reason' => 'Below published load',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['approved_overload_units']);

        // 3. Valid standalone create (15 + 3 = 18) succeeds and stales draft run.
        Livewire::withQueryParams(['termId' => $activeTerm->id])
            ->test(CreateFacultyTermLoadOverride::class)
            ->fillForm([
                'faculty_user_id' => $faculty->id,
                'approved_overload_units' => 3,
                'authority' => 'Dean Memo 2026-99',
                'reason' => 'Covers 18-unit official schedule',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Stale', $draftRun->fresh()->candidate_state);

        $override = FacultyTermLoadOverride::query()
            ->where('term_id', $activeTerm->id)
            ->where('faculty_user_id', $faculty->id)
            ->firstOrFail();

        // 4. Standalone edit rejects lowering below 18 (e.g., overload=0 or deactivating override when default=15).
        Livewire::withQueryParams(['termId' => $activeTerm->id])
            ->test(EditFacultyTermLoadOverride::class, ['record' => $override->id])
            ->fillForm([
                'approved_overload_units' => 0,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasFormErrors(['approved_overload_units']);

        // 5. Standalone edit on a Closed term override is rejected.
        $closedOverride = FacultyTermLoadOverride::factory()
            ->for($otherFaculty, 'faculty')
            ->for($closedTerm)
            ->create(['default_max_units_snapshot' => 21, 'approved_overload_units' => 3]);

        Livewire::withQueryParams(['termId' => $closedTerm->id])
            ->test(EditFacultyTermLoadOverride::class, ['record' => $closedOverride->id])
            ->fillForm(['approved_overload_units' => 6, 'authority' => 'Memo'])
            ->call('save')
            ->assertHasFormErrors(['term_id']);
    }

    public function test_academic_year_hides_nav_and_enforces_status_rules_and_list_terms_redirects(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);

        $this->assertFalse(AcademicYearResource::shouldRegisterNavigation());

        Livewire::test(ListTerms::class)
            ->assertRedirect(TermOverview::getUrl());

        Livewire::test(CreateAcademicYear::class)
            ->fillForm([
                'label' => '2031-2032',
                'starts_on' => now()->addYears(3)->toDateString(),
                'ends_on' => now()->addYears(4)->toDateString(),
                'state' => AcademicYear::StateClosed,
            ])
            ->call('create')
            ->assertHasFormErrors(['state']);

        $year = AcademicYear::factory()->create(['state' => AcademicYear::StateActive]);
        Term::factory()->for($year)->create(['state' => Term::StateActive]);

        Livewire::test(EditAcademicYear::class, ['record' => $year->id])
            ->fillForm(['state' => AcademicYear::StateClosed])
            ->call('save')
            ->assertHasFormErrors(['state']);
    }

    public function test_locked_program_deactivation_sidebar_order_and_catalog_term_scoping(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);

        $ay2027 = AcademicYear::factory()->create([
            'label' => '2027-2028',
            'state' => AcademicYear::StateActive,
            'starts_on' => '2027-08-01',
            'ends_on' => '2028-05-31',
        ]);
        $ay2028 = AcademicYear::factory()->create([
            'label' => '2028-2029',
            'state' => AcademicYear::StateDraft,
            'starts_on' => '2028-08-01',
            'ends_on' => '2029-05-31',
        ]);

        $term2027 = Term::factory()->for($ay2027)->create([
            'label' => 'First Sem 2027',
            'state' => Term::StateActive,
            'starts_on' => '2027-08-05',
            'ends_on' => '2027-12-20',
        ]);
        $term2028 = Term::factory()->for($ay2028)->create([
            'label' => 'First Sem 2028',
            'state' => Term::StateDraft,
            'starts_on' => '2028-08-05',
            'ends_on' => '2028-12-20',
        ]);

        $program = Program::factory()->create(['code' => 'BSIT-CONS', 'name' => 'BS Information Technology', 'is_active' => true]);
        $otherProgram = Program::factory()->create(['code' => 'BSCS-CONS', 'name' => 'BS Computer Science', 'is_active' => true]);

        $curriculum2027 = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        CurriculumVersionBatch::query()->create([
            'curriculum_version_id' => $curriculum2027->id,
            'program_id' => $program->id,
            'academic_year_id' => $ay2027->id,
        ]);

        $otherCurriculum2027 = CurriculumVersion::factory()->for($otherProgram)->create(['state' => CurriculumVersion::StateActive]);
        CurriculumVersionBatch::query()->create([
            'curriculum_version_id' => $otherCurriculum2027->id,
            'program_id' => $otherProgram->id,
            'academic_year_id' => $ay2027->id,
        ]);

        $cycle = AdmissionCycle::factory()->published()->for($term2027)->create([
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDays(10),
            'correction_closes_at' => now()->addDays(15),
        ]);
        $cycle->programs()->attach([$program->id, $otherProgram->id]);

        AdmissionApplication::factory()->create([
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term2027->id,
            'program_id' => $program->id,
            'application_state' => AdmissionApplication::StateSubmitted,
        ]);

        $this->actingAs($registrar);

        // 1. Locked Program deactivation rejects while open-cycle applicant exists, and succeeds once withdrawn.
        $blocked = ProgramsTable::deactivateWithLock($program, $registrar);
        $this->assertNotNull($blocked);
        $this->assertTrue((bool) $program->fresh()->is_active);

        Livewire::test(ViewProgram::class, ['record' => $program->id])
            ->callAction('edit', data: [
                'code' => $program->code,
                'name' => $program->name,
                'duration_years' => $program->duration_years,
                'is_active' => false,
            ])
            ->assertHasActionErrors(['is_active']);
        $this->assertTrue((bool) $program->fresh()->is_active);

        AdmissionApplication::query()->where('program_id', $program->id)->update([
            'application_state' => AdmissionApplication::StateWithdrawn,
        ]);

        $this->assertNull(ProgramsTable::deactivateWithLock($program, $registrar));
        $this->assertFalse((bool) $program->fresh()->is_active);
        $program->refresh();
        $program->update(['is_active' => true]);

        // 2. Sidebar ordering: Programs -> Subject catalog -> Curricula.
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        $items = collect(Filament::getPanel('admin')->getNavigation())->flatMap(fn ($group) => $group->getItems());
        $catalogItem = $items->first(fn (NavigationItem $item): bool => $item->getLabel() === 'Programs & Curricula');
        $this->assertNotNull($catalogItem);
        $this->assertSame(
            ['Programs', 'Subject catalog', 'Curricula'],
            collect($catalogItem->getChildItems())->map->getLabel()->values()->all(),
        );

        // 3. CatalogCurriculaWorkbench passes selectedTermId into Program::admissionsAvailability().
        $workbench = Livewire::withQueryParams(['termId' => $term2027->id])
            ->test(CatalogCurriculaWorkbench::class);
        $card2027 = $workbench->instance()->cardDataFor($program->fresh(['curriculumVersions.academicYears']));
        $this->assertTrue($card2027['availability']['available']);
        $this->assertSame('Batch 2027–28', $card2027['availability']['batch_label']);

        $workbench2028 = Livewire::withQueryParams(['termId' => $term2028->id])
            ->test(CatalogCurriculaWorkbench::class);
        $card2028 = $workbench2028->instance()->cardDataFor($program->fresh(['curriculumVersions.academicYears']));
        $this->assertFalse($card2028['availability']['available']);
        $this->assertStringContainsString('Batch 2028–29', $card2028['availability']['reason']);

        // 4. Unified Academic Oversight labels and quiet read-only cues on Programs / Courses / Curricula.
        session()->forget(WorkspaceContextResolver::SessionKey);
        $this->actingAs($academicHead);

        Livewire::test(ListPrograms::class)
            ->assertActionHasLabel('returnToOversight', 'Academic Oversight')
            ->assertSee('Read-only oversight view');

        Livewire::test(ViewProgram::class, ['record' => $program->id])
            ->assertActionHasLabel('returnToOversight', 'Academic Oversight');

        Livewire::test(ListCourses::class)
            ->assertActionHasLabel('returnToOversight', 'Academic Oversight')
            ->assertSee('Read-only oversight view');

        Livewire::test(ListCurriculumVersions::class)
            ->assertActionHasLabel('returnToOversight', 'Academic Oversight')
            ->assertSee('Read-only oversight view');
    }

    public function test_academic_approvals_uses_operational_active_term_and_surfaces_cycle_and_fee_plan_readiness(): void
    {
        $academicHead = $this->staff(User::StaffRoleAcademicHead);

        // Isolate baseline active terms so ActiveTermResolver picks our in-session active term deterministically.
        Term::query()->where('state', Term::StateActive)->update(['state' => Term::StateClosed]);

        $ay = AcademicYear::factory()->create([
            'label' => '2027-2028',
            'state' => AcademicYear::StateActive,
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(8)->toDateString(),
        ]);
        $inSessionTerm = Term::factory()->for($ay)->create([
            'label' => 'In-Session Operational Term',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'starts_on' => now()->subDays(7)->toDateString(),
            'ends_on' => now()->addMonths(3)->toDateString(),
        ]);
        TermCalendarPackage::factory()->for($inSessionTerm)->create(['state' => TermCalendarPackage::StateActive]);

        $programMissingFee = Program::factory()->create(['code' => 'BSIT-FP', 'name' => 'BS IT Missing Fee', 'is_active' => true]);
        $programWithFee = Program::factory()->create(['code' => 'BSBA-FP', 'name' => 'BS BA With Fee', 'is_active' => true]);

        FeePlan::factory()->create([
            'program_id' => $programWithFee->id,
            'term_id' => $inSessionTerm->id,
            'version' => 1,
            'state' => FeePlan::StatePublished,
            'published_at' => now(),
            'created_by' => $academicHead->id,
        ]);

        AdmissionCycle::factory()->for($inSessionTerm)->create([
            'code' => 'ADM-CONS-DRAFT',
            'label' => 'Draft Intake Cycle',
            'state' => AdmissionCycle::StateDraft,
            'opens_at' => now()->addDays(3),
            'closes_at' => now()->addDays(20),
            'correction_closes_at' => now()->addDays(25),
        ]);

        $this->actingAs($academicHead);

        Livewire::test(AcademicApprovals::class)
            ->assertSet('termId', $inSessionTerm->id)
            ->assertSee('Admission Cycle readiness')
            ->assertSee('ADM-CONS-DRAFT')
            ->assertSee('Accounting Fee Plan readiness')
            ->assertSee('1 missing')
            ->assertSee('BSIT-FP')
            ->assertDontSee('BSBA-FP (BS BA With Fee)')
            ->assertViewHas('feePlanReadiness', fn (array $readiness): bool => $readiness['missing_count'] === 1
                && $readiness['missing_programs'][0]['code'] === 'BSIT-FP')
            ->assertViewHas('admissionCycleReadiness', fn (array $readiness): bool => $readiness['draft_count'] === 1
                && $readiness['blocked_count'] === 1);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }
}
