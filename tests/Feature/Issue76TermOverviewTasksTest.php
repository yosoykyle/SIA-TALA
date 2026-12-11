<?php

namespace Tests\Feature;

use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeadline;
use App\Actions\Scheduling\TermCoverageProjection;
use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\Sections\Pages\CreateSection;
use App\Filament\Resources\Sections\Pages\ListSections;
use App\Filament\Resources\Terms\Pages\CreateTerm;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Models\AcademicYear;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\OperationalEvent;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Issue76TermOverviewTasksTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame(config('database.test_database'), DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_legacy_classes_keep_recorded_population_and_lead_to_real_student_section_entry(): void
    {
        $this->registrar();
        auth()->user()->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));
        $term = Term::factory()->create();
        Section::factory()->count(2)->for(TermOffering::factory()->for($term))->create();

        Livewire::withQueryParams(['termId' => $term->id])->test(TermOverview::class)
            ->assertRedirect(TermCalendar::getUrl(['termId' => $term->id]));

        $calendar = Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class);
        $this->assertSame(2, $calendar->viewData('sourceClasses')->count());
        $this->assertSame(['classes' => 0, 'confirmed' => 0, 'runs' => 0], $calendar->viewData('counts'));
        $calendar->assertSee('2. Sections & classes')
            ->assertSee('Complete Step 1 first');

        TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class)
            ->assertSeeHtml('href="'.e(TermClasses::getUrl(['termId' => $term->id])).'"');

        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'cohorts'])->test(TermClasses::class)
            ->assertSuccessful();
    }

    #[TestWith([true, true])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    public function test_only_a_delivered_request_for_this_calendar_makes_missing_availability_waiting(bool $delivered, bool $hasDeadline): void
    {
        $this->registrar();
        $term = Term::factory()->create();
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        if ($hasDeadline) {
            app(RecordFacultyAvailabilityDeadline::class)->execute($term, auth()->user(), now()->addWeek()->toDateTimeString(), 'Approved deadline', null, 0);
        }
        $offering = TermOffering::factory()->for($term)->create();
        TermCohort::factory()->for($term)->create(['confirmed_at' => now()]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'confirmed_at' => now(),
        ]);
        $group = SectionDeliveryGroup::factory()->for($section, 'section')->create();
        SchedulingDemand::factory()->for($offering, 'termOffering')->for($group, 'sectionDeliveryGroup')->create();
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $faculty->assignRole(User::StaffRoleFaculty);
        FacultyQualification::factory()->create(['faculty_user_id' => $faculty->id, 'course_id' => $offering->course()->id]);
        OperationalEvent::factory()->create([
            'event_type' => OperationalEvent::TypeFacultyAvailabilityRequestedEmail,
            'related_record_type' => TermCalendarPackage::class,
            'related_record_id' => $delivered ? $package->id : TermCalendarPackage::factory()->create()->id,
            'user_id' => $faculty->id,
            'status' => OperationalEvent::StatusProcessed,
            'sent_at' => now(),
        ]);

        $projection = app(FacultyAvailabilityStatusProjection::class)->forTerm($term);
        $facultyRow = collect($projection['faculty_rows'])->firstWhere('faculty_user_id', $faculty->id);
        $this->assertNotNull($facultyRow);
        $this->assertSame($delivered ? 'Reminder sent' : 'Not sent', $facultyRow['reminder_status']);

        Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
            ->assertSee($facultyRow['reminder_status']);
    }

    #[TestWith([ScheduleGenerationRun::StatusQueued, null, 'pending'])]
    #[TestWith([ScheduleGenerationRun::StatusFailed, null, 'failed'])]
    #[TestWith([ScheduleGenerationRun::StatusBlocked, null, 'blocked'])]
    #[TestWith([ScheduleGenerationRun::StatusUnderReview, 'Accepted', 'accepted'])]
    #[TestWith([ScheduleGenerationRun::StatusUnderReview, 'Rejected', 'rejected'])]
    #[TestWith([ScheduleGenerationRun::StatusUnderReview, 'Stale', 'stale'])]
    public function test_separate_attempt_preserves_official_result_and_queued_work_is_waiting(string $status, ?string $candidateState, string $expectedState): void
    {
        $this->registrar();
        $term = Term::factory()->create();
        $official = PublishedTimetableVersion::factory()->for($term)->create();
        $run = ScheduleGenerationRun::factory()->for($term)->create(['status' => $status, 'candidate_state' => $candidateState, 'published_at' => null, 'published_by' => null]);

        $timetable = Livewire::withQueryParams([
            'termId' => $term->id,
            'selectedVersionId' => $official->id,
            'selectedRunId' => $run->id,
        ])->test(TermTimetable::class);

        $this->assertSame($official->id, $timetable->viewData('currentVersion')?->id);
        $this->assertSame($run->id, $timetable->viewData('allRuns')->first()?->id);
        $this->assertSame($status, $timetable->viewData('allRuns')->first()?->status);
        $this->assertSame($candidateState, $timetable->viewData('activeRun')?->candidate_state);
    }

    #[TestWith([User::StaffRoleRegistrar])]
    #[TestWith([User::StaffRoleAcademicHead])]
    public function test_change_term_overrides_the_unique_active_default_and_explicit_selection_wins(string $role): void
    {
        $this->registrar($role);
        TermCalendarPackage::query()->where('state', TermCalendarPackage::StateActive)
            ->update(['state' => TermCalendarPackage::StateClosed]);
        $active = TermCalendarPackage::factory()->create(['state' => TermCalendarPackage::StateActive])->term;
        $other = Term::factory()->create();

        $navigationUrl = TermPlanningCluster::getNavigationItems()[0]->getUrl();
        $this->assertSame(TermOverview::getUrl(), $navigationUrl);
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);
        $this->get($navigationUrl)->assertOk()
            ->assertSeeHtml('href="'.e(TermOverview::getUrl(['academicYearId' => $active->academic_year_id])).'"');
        $this->get(TermOverview::getUrl(['academicYearId' => $active->academic_year_id]))->assertOk()
            ->assertSeeHtml('href="'.e(TermCalendar::getUrl(['termId' => $active->id])).'"');

        Livewire::withQueryParams(['termId' => $active->id])->test(TermCalendar::class)
            ->assertSet('termId', $active->id)
            ->call('selectTerm', $other->id)
            ->assertRedirect(TermCalendar::getUrl(['termId' => $other->id]));
        Livewire::withQueryParams(['termId' => $other->id])->test(TermCalendar::class)
            ->assertSet('termId', $other->id)->assertSet('termAutoSelected', false);
    }

    public function test_invalid_term_does_not_fall_back_and_a_task_without_context_returns_to_the_chooser(): void
    {
        $this->registrar();
        auth()->user()->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));

        Livewire::withQueryParams(['termId' => (int) Term::query()->max('id') + 1])
            ->test(TermOverview::class)->assertNotFound();

        Term::query()->delete();
        Livewire::withQueryParams([])->test(TermClasses::class)
            ->assertRedirect(TermOverview::getUrl());
    }

    #[TestWith([Term::TypeFirstSemester, 'First Semester'])]
    #[TestWith([Term::TypeSecondSemester, 'Second Semester'])]
    #[TestWith([Term::TypeSpecialTerm, 'Special Term'])]
    public function test_term_creation_derives_a_routine_name_and_retains_an_explicit_custom_name(string $type, string $expectedName): void
    {
        $this->registrar();
        $year = AcademicYear::factory()->create();

        $page = Livewire::test(CreateTerm::class)->fillForm([
            'academic_year_id' => $year->id, 'type' => $type,
            'starts_on' => $year->starts_on->toDateString(), 'ends_on' => $year->ends_on->toDateString(),
        ])->call('create')->assertHasNoFormErrors();

        $term = Term::query()->where('academic_year_id', $year->id)->sole();
        $this->assertSame($expectedName, $term->label);
        $this->assertSame(Term::StateDraft, $term->state);
        $page->assertRedirect(TermOverview::getUrl(['termId' => $term->id]));
    }

    public function test_optional_name_keeps_academic_year_term_type_and_dates_required(): void
    {
        $this->registrar();
        $count = Term::query()->count();

        Livewire::test(CreateTerm::class)->fillForm([
            'academic_year_id' => null, 'label' => null, 'type' => null,
            'starts_on' => null, 'ends_on' => null,
        ])->assertSeeHtml('href="'.e(TermOverview::getUrl(['chooseTerm' => true])).'"')
            ->call('create')->assertHasFormErrors([
                'academic_year_id' => 'required', 'type' => 'required',
                'starts_on' => 'required', 'ends_on' => 'required',
            ]);

        $this->assertSame($count, Term::query()->count());
    }

    public function test_retained_class_entries_use_the_canonical_workbench_and_the_same_create_dialog(): void
    {
        $this->registrar();
        auth()->user()->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        TermTeachingGridRow::factory()->for($package, 'package')->create(['day_of_week' => 1]);
        $curriculum = CurriculumVersion::factory()->create(['state' => CurriculumVersion::StateActive]);
        TermCohort::factory()->for($term)->for($curriculum)->create([
            'program_id' => $curriculum->program_id,
            'confirmed_count' => 25,
            'confirmed_at' => now(),
            'confirmed_by' => auth()->id(),
        ]);

        Livewire::withQueryParams(['termId' => $term->id])->test(ListSections::class)
            ->assertRedirect(TermClasses::getUrl(['termId' => $term->id]));
        Livewire::withQueryParams(['termId' => $term->id])->test(CreateSection::class)
            ->assertRedirect(TermClasses::getUrl(['termId' => $term->id, 'action' => 'addClass']));
        Livewire::withQueryParams(['termId' => $term->id, 'action' => 'addClass'])->test(TermClasses::class)
            ->mountAction('addClass')->assertActionMounted('addClass')->assertMountedActionModalSee('Add & confirm class')
            ->call('unmountAction')->assertActionNotMounted('addClass');
        $this->assertSame(0, Section::query()->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))->count());
    }

    public function test_draft_class_dialog_saves_only_in_the_selected_term_without_confirming_or_publishing(): void
    {
        $this->registrar();
        auth()->user()->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        TermTeachingGridRow::factory()->for($package, 'package')->create(['day_of_week' => 1]);
        $curriculum = CurriculumVersion::factory()->create(['state' => CurriculumVersion::StateActive]);
        $spec = CourseSpecification::factory()->create(['state' => CourseSpecification::StateActive, 'allowed_modalities' => [TermOffering::ModalityOnline]]);
        CourseComponent::factory()->for($spec, 'courseSpecification')->create();
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create(['term_type' => $term->type]);
        $cohort = TermCohort::factory()->for($term)->for($curriculum)->create([
            'program_id' => $curriculum->program_id,
            'confirmed_count' => 20,
            'confirmed_at' => now(),
            'confirmed_by' => auth()->id(),
        ]);
        $otherCohort = TermCohort::factory()->create(['confirmed_count' => 20, 'confirmed_at' => now()]);

        $page = Livewire::withQueryParams(['termId' => $term->id])->test(TermClasses::class);
        $page->callAction('addClass', [
            'entry_id' => $entry->id,
            'source' => Section::SourceRegular,
            'modality' => TermOffering::ModalityOnline,
            'capacity' => 20,
            'cohorts' => [['id' => $otherCohort->id, 'count' => 20]],
        ])->assertHasActionErrors();
        $this->assertSame(0, Section::query()->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))->count());

        $page->call('unmountAction')->callAction('addClass', [
            'entry_id' => $entry->id,
            'source' => Section::SourceRegular,
            'modality' => TermOffering::ModalityOnline,
            'capacity' => 20,
            'cohorts' => [['id' => $cohort->id, 'count' => 20]],
        ])->assertHasNoActionErrors();

        $class = Section::query()->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))->sole();
        $this->assertSame(Section::StatePlanned, $class->state);
        $this->assertNotNull($class->confirmed_at);
        $this->assertSame(0, PublishedTimetableVersion::query()->where('term_id', $term->id)->count());
    }

    public function test_head_cannot_open_the_draft_class_command(): void
    {
        $this->registrar(User::StaffRoleAcademicHead);
        $term = Term::factory()->create();

        Livewire::withQueryParams(['termId' => $term->id])->test(TermClasses::class)
            ->assertActionHidden('addClass')->mountAction('addClass')->assertActionNotMounted('addClass');
    }

    public function test_pending_class_command_cannot_switch_term_context(): void
    {
        $this->registrar();
        auth()->user()->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        TermTeachingGridRow::factory()->for($package, 'package')->create(['day_of_week' => 1]);
        $curriculum = CurriculumVersion::factory()->create(['state' => CurriculumVersion::StateActive]);
        TermCohort::factory()->for($term)->for($curriculum)->create([
            'program_id' => $curriculum->program_id,
            'confirmed_count' => 20,
            'confirmed_at' => now(),
            'confirmed_by' => auth()->id(),
        ]);
        $other = Term::factory()->create();
        $page = Livewire::withQueryParams(['termId' => $term->id])->test(TermClasses::class)->mountAction('addClass');

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('termId', $other->id);
    }

    #[TestWith([User::StaffRoleRegistrar])]
    #[TestWith([User::StaffRoleAcademicHead])]
    public function test_term_faculty_scope_keeps_respondents_and_excludes_unrelated_active_faculty(string $role): void
    {
        $this->registrar($role);
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $term = Term::factory()->create();
        $offering = TermOffering::factory()->for($term)->create();
        $currentFaculty = User::factory()->create(['name' => 'TERM-QUALIFIED-FACULTY', 'status' => User::StatusActive]);
        $respondedFaculty = User::factory()->create(['name' => 'TERM-RESPONDED-FACULTY', 'status' => User::StatusActive]);
        $unrelatedFaculty = User::factory()->create(['name' => 'UNRELATED-FACULTY', 'status' => User::StatusActive]);
        foreach ([$currentFaculty, $respondedFaculty, $unrelatedFaculty] as $faculty) {
            $faculty->assignRole(User::StaffRoleFaculty);
        }
        FacultyQualification::factory()->create(['faculty_user_id' => $currentFaculty->id, 'course_id' => $offering->course()->id]);
        FacultyQualification::factory()->create(['faculty_user_id' => $respondedFaculty->id]);
        FacultyQualification::factory()->create(['faculty_user_id' => $unrelatedFaculty->id]);
        FacultyAvailabilityDeclaration::factory()->create([
            'term_id' => $term->id,
            'faculty_user_id' => $respondedFaculty->id,
            'declaration' => FacultyAvailabilityDeclaration::DeclarationUnavailable,
        ]);

        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'faculty'])->test(TermResources::class);
        $defaultRows = $page->instance()->getTableRecords()->items();

        $this->assertArrayHasKey('faculty-'.$currentFaculty->id, $defaultRows);
        $this->assertArrayHasKey('faculty-'.$respondedFaculty->id, $defaultRows);
        $this->assertArrayNotHasKey('faculty-'.$unrelatedFaculty->id, $defaultRows);
        $this->assertSame(2, $page->viewData('termFacultyCount'));
        $this->assertSame(1, $page->viewData('facultyResponseCount'));
        $this->assertSame(1, $page->viewData('noResponseCount'));

        $allRows = $page->filterTable('faculty_scope', 'all')->instance()->getTableRecords()->items();

        $this->assertArrayHasKey('faculty-'.$unrelatedFaculty->id, $allRows);
        $this->assertSame(2, $page->viewData('termFacultyCount'));

        $unfilteredRows = $page->call('removeTableFilter', 'faculty_scope')->instance()->getTableRecords()->items();

        $this->assertArrayHasKey('faculty-'.$unrelatedFaculty->id, $unfilteredRows);
        $this->assertSame(2, $page->viewData('termFacultyCount'));
    }

    public function test_empty_term_faculty_view_explains_setup_and_keeps_catalog_reachable(): void
    {
        $this->registrar();
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $term = Term::factory()->create();
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        $offering = TermOffering::factory()->for($term)->create();
        TermCohort::factory()->for($term)->create(['confirmed_at' => now()]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'confirmed_at' => now(),
        ]);
        $group = SectionDeliveryGroup::factory()->for($section, 'section')->create();
        SchedulingDemand::factory()->for($offering, 'termOffering')->for($group, 'sectionDeliveryGroup')->create();
        $faculty = User::factory()->create(['name' => 'AAA-CATALOG-ONLY-FACULTY', 'status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);

        // When 0 term-scoped faculty exist but active school faculty exist, Step 3 auto-falls back so Registrar can assign subjects immediately.
        $page = Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
            ->assertSee($faculty->fresh()->name)
            ->assertSee('Needs subject assignment');
        $this->assertSame(0, $page->viewData('termFacultyCount'));
        $this->assertTrue($page->viewData('facultyScopeAutoFallback'));

        $rows = $page->filterTable('faculty_scope', 'all')->searchTable($faculty->fresh()->name)->instance()->getTableRecords()->items();
        $this->assertArrayHasKey('faculty-'.$faculty->id, $rows);
    }

    #[TestWith([User::StaffRoleRegistrar])]
    #[TestWith([User::StaffRoleAcademicHead])]
    public function test_coverage_is_paged_and_filtered_without_changing_term_figures(string $role): void
    {
        $this->registrar($role);
        $term = Term::factory()->create(['type' => Term::TypeFirstSemester]);
        $program = Program::factory()->create(['name' => 'Coverage test program']);
        for ($index = 1; $index <= 12; $index++) {
            $curriculum = CurriculumVersion::factory()->create([
                'program_id' => $program->id,
                'version_code' => sprintf('COVERAGE-%02d', $index),
                'state' => CurriculumVersion::StateActive,
            ]);
            $entry = CurriculumEntry::factory()->create([
                'curriculum_version_id' => $curriculum->id,
                'year_level' => $index % 2 === 0 ? 'Second Year' : 'First Year',
                'term_type' => $term->type,
            ]);
            if ($index <= 2) {
                Section::factory()->for(TermOffering::factory()->for($term)->state(['curriculum_entry_id' => $entry->id]))->create();
            }
        }

        $projection = app(TermCoverageProjection::class)->forTerm($term);
        $this->assertSame(2, $projection['summary']['class_count']);
        $this->assertCount(12, collect($projection['rows'])->where('program_id', $program->id));

        $page = Livewire::withQueryParams(['academicYearId' => $term->academic_year_id])->test(TermOverview::class);
        $this->assertGreaterThanOrEqual(1, $page->instance()->getTableRecords()->total());
        $page->filterTable('state', Term::StateDraft)
            ->assertSeeHtml('href="'.e(TermCalendar::getUrl(['termId' => $term->id])).'"')
            ->searchTable('no-matching-term-xyz-12345')->assertSee('No terms recorded');
        $this->assertSame(0, $page->instance()->getTableRecords()->total());
        $page->searchTable('')->removeTableFilters();
        $this->assertGreaterThanOrEqual(1, $page->instance()->getTableRecords()->total());
    }

    public function test_coverage_empty_term_has_a_real_class_preparation_exit(): void
    {
        $this->registrar();
        CurriculumVersion::query()->where('state', CurriculumVersion::StateActive)
            ->update(['state' => CurriculumVersion::StateDraft]);
        $term = Term::factory()->create();

        Livewire::withQueryParams(['termId' => $term->id])->test(TermOverview::class)
            ->assertRedirect(TermCalendar::getUrl(['termId' => $term->id]));

        Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class)
            ->assertSeeHtml('href="'.e(TermCalendar::getUrl(['termId' => $term->id])).'"')
            ->assertSee('2. Sections & classes');

        TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class)
            ->assertSeeHtml('href="'.e(TermClasses::getUrl(['termId' => $term->id])).'"');
    }

    public function test_new_term_toolbar_action_renders_only_inside_an_academic_year(): void
    {
        $this->registrar();
        $term = Term::factory()->create();

        Livewire::test(TermOverview::class)
            ->assertOk()
            ->assertActionVisible(TestAction::make('createAcademicYear')->table())
            ->assertActionDoesNotExist(TestAction::make('createTerm')->table());

        Livewire::withQueryParams(['academicYearId' => $term->academic_year_id])->test(TermOverview::class)
            ->assertOk()
            ->assertActionVisible(TestAction::make('createTerm')->table())
            ->assertActionDoesNotExist(TestAction::make('createAcademicYear')->table());
    }

    private function registrar(string $role = User::StaffRoleRegistrar): void
    {
        Role::findOrCreate($role, 'web');
        $actor = User::factory()->create();
        $actor->assignRole($role);

        $this->actingAs($actor);
    }
}
