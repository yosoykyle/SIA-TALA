<?php

namespace Tests\Feature;

use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Scheduling\BuildTimetablePrintPayload;
use App\Actions\Scheduling\GenerateSchedulingDemand;
use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Actions\Scheduling\ScheduleReleaseNotificationService;
use App\Filament\Pages\SchoolResources;
use App\Filament\Pages\TermClasses;
use App\Filament\Resources\ScheduleGenerationRuns\Schemas\PublishedScheduleRevisionForm;
use App\Models\AcademicYear;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultySubstitution;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class TermPlanningQaBatchRegressionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_generate_scheduling_demand_preserves_scheduled_offerings_after_publication(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $offering, $section, $demand] = $this->createSchedulableClass($registrar, TermOffering::StateScheduled);

        $summary = app(GenerateSchedulingDemand::class)->forTerm($registrar, $term);

        $demand->refresh();
        $this->assertGreaterThanOrEqual(1, $summary['total']);
        $this->assertSame(SchedulingDemand::ValidationReadyForReview, $demand->validation_state);
        $this->assertNotContains(
            'obsolete_scheduling_demand',
            array_column($demand->readinessFindings(), 'key'),
        );
    }

    public function test_term_classes_does_not_flag_published_sections_with_linked_classes_as_no_curriculum_subjects(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $offering, $section, $demand, $cohort] = $this->createSchedulableClass($registrar, TermOffering::StateScheduled);

        $this->actingAs($registrar);

        Livewire::test(TermClasses::class, ['termId' => $term->id, 'classesView' => 'cohorts'])
            ->assertOk()
            ->assertViewHas('sectionTriageCounts', function (array $counts): bool {
                return ($counts['all'] ?? 0) === 1 && ($counts['no_subjects'] ?? -1) === 0;
            });
    }

    public function test_revision_form_excludes_current_teacher_from_replacement_options(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $offering, $section, $demand] = $this->createSchedulableClass($registrar, TermOffering::StateScheduled);

        $currentFaculty = $this->faculty('Prof. Current');
        $backupFaculty = $this->faculty('Prof. Backup');
        FacultyQualification::factory()->create(['faculty_user_id' => $currentFaculty->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $backupFaculty->id, 'course_id' => $course->id, 'is_active' => true]);

        $room = Room::query()->where('is_active', true)->firstOrFail();
        $run = ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusPublished,
            'publication_version' => 1,
        ]);
        $meeting = SectionMeeting::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $currentFaculty->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
            'published_at' => now(),
        ]);

        $method = new \ReflectionMethod(PublishedScheduleRevisionForm::class, 'facultyOptions');
        $method->setAccessible(true);
        /** @var array<int, string> $options */
        $options = $method->invoke(null, $run, [$meeting->id]);

        $this->assertArrayNotHasKey($currentFaculty->id, $options);
        $this->assertArrayHasKey($backupFaculty->id, $options);
    }

    public function test_school_resources_subjects_tab_shows_substitution_readiness(): void
    {
        $registrar = $this->registrar();
        $courseSingle = Course::factory()->create(['code' => 'ACCT-SUB1']);
        CourseSpecification::factory()->for($courseSingle)->create([
            'title' => 'Financial Accounting Readiness',
            'state' => CourseSpecification::StateActive,
        ]);
        $faculty = $this->faculty('Prof. Single');
        FacultyQualification::factory()->create([
            'faculty_user_id' => $faculty->id,
            'course_id' => $courseSingle->id,
            'is_active' => true,
        ]);

        $this->actingAs($registrar);

        Livewire::test(SchoolResources::class, ['tab' => 'subjects'])
            ->assertOk()
            ->searchTable('ACCT-SUB1')
            ->assertCanSeeTableRecords([$courseSingle])
            ->assertSee('ACCT-SUB1')
            ->assertSee('1 teacher · No backup')
            ->assertSee($faculty->name);
    }

    public function test_faculty_substitution_lifecycle_enforces_hard_rules_soft_overload_and_notifies(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $offering, $section, $demand] = $this->createSchedulableClass($registrar, TermOffering::StateScheduled);
        $term->forceFill([
            'starts_on' => now()->subDays(5)->toDateString(),
            'ends_on' => now()->addDays(60)->toDateString(),
            'default_max_units' => 3.0,
        ])->save();

        $original = $this->faculty('Prof. Original');
        $unqualified = $this->faculty('Prof. Unqualified');
        $qualifiedSub = $this->faculty('Prof. Qualified Sub');
        $busySub = $this->faculty('Prof. Busy Sub');

        FacultyQualification::factory()->create(['faculty_user_id' => $original->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $qualifiedSub->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $busySub->id, 'course_id' => $course->id, 'is_active' => true]);

        $room = Room::query()->where('is_active', true)->firstOrFail();
        $run = ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusPublished,
            'publication_version' => 1,
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'source_versions' => [],
            'content_hash' => hash('sha256', 'test-sub-version'),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);

        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $original->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $room->code,
        ]);

        // Give $busySub a conflicting Monday 09:00-10:00 class
        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 2,
            'faculty_user_id' => $busySub->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '09:00:00',
            'ends_at' => '10:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $room->code,
        ]);

        // Give $qualifiedSub a non-conflicting Tuesday 3-unit class so adding this 3-unit sub triggers 6/3 overload warning
        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 3,
            'faculty_user_id' => $qualifiedSub->id,
            'room_id' => $room->id,
            'day_of_week' => 2,
            'starts_at' => '13:00:00',
            'ends_at' => '16:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $room->code,
        ]);

        $service = app(ManageFacultySubstitution::class);
        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(6);

        // 1. Hard block: unqualified substitute
        try {
            $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Sick leave', [
                ['section_id' => $section->id, 'substitute_faculty_user_id' => $unqualified->id],
            ]);
            $this->fail('Expected ValidationException for unqualified substitute.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not qualified', collect($e->errors())->flatten()->implode(' '));
        }

        // 2. Hard block: timetable conflict
        try {
            $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Sick leave', [
                ['section_id' => $section->id, 'substitute_faculty_user_id' => $busySub->id],
            ]);
            $this->fail('Expected ValidationException for timetable conflict.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('timetable conflict', collect($e->errors())->flatten()->implode(' '));
        }

        // 3. Soft warning: overload requires confirmation
        try {
            $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Sick leave', [
                ['section_id' => $section->id, 'substitute_faculty_user_id' => $qualifiedSub->id],
            ], confirmOverload: false);
            $this->fail('Expected ValidationException requiring temporary overload confirmation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('confirm_overload', $e->errors());
        }

        // 4. Succeeds with confirmOverload: true and sends database notifications
        $created = $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Sick leave', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $qualifiedSub->id],
        ], confirmOverload: true, addCoFaculty: true);

        $this->assertCount(1, $created);
        /** @var FacultySubstitution $sub */
        $sub = $created->first();
        $this->assertTrue($sub->overload_confirmed);
        $this->assertTrue($sub->isCurrentlyActive($starts));
        $this->assertGreaterThanOrEqual(1, $original->notifications()->count());
        $this->assertGreaterThanOrEqual(1, $qualifiedSub->notifications()->count());

        // 5. End now early termination
        $ended = $service->endEarly($sub, $registrar);
        $this->assertSame(FacultySubstitution::StatusEnded, $ended->status);
        $this->assertNotNull($ended->ended_early_at);
        $this->assertFalse($ended->isCurrentlyActive($starts));
    }

    public function test_build_timetable_print_payload_supports_all_teachers_packets_and_subject_filter(): void
    {
        $payload = app(BuildTimetablePrintPayload::class);
        $request = Request::create('/print', 'GET', [
            'timetableView' => 'faculty',
            'timetableFormat' => 'week',
            'subjectFilter' => 'ACCT101',
            'applyFilters' => '1',
        ]);
        $parsed = $payload->parseRequest($request);
        $this->assertSame('ACCT101', $parsed['returnCriteria']['subjectFilter']);

        $prepared = $payload->prepareWeeklyPresentation(
            weeklyPresentation: [
                'meetings' => [
                    ['id' => '1', 'faculty' => 'Prof. Alpha', 'courseCode' => 'ACCT101', 'day' => 1, 'start' => 480, 'end' => 600, 'plottable' => true, 'sections' => []],
                    ['id' => '2', 'faculty' => 'Prof. Beta', 'courseCode' => 'ACCT101', 'day' => 2, 'start' => 480, 'end' => 600, 'plottable' => true, 'sections' => []],
                ],
            ],
            termId: 0,
            rawView: 'faculty',
            returnCriteria: ['timetableView' => 'faculty'],
            applyFilters: true,
        );

        $this->assertCount(2, $prepared['weekly_section_packets']);
        $this->assertSame('Teacher', $prepared['weekly_section_packets'][0]['kind']);
        $this->assertSame('Prof. Alpha', $prepared['weekly_section_packets'][0]['label']);
        $this->assertSame('Prof. Beta', $prepared['weekly_section_packets'][1]['label']);
    }

    public function test_schedule_release_notification_service_sends_database_notification_to_faculty(): void
    {
        Mail::fake();
        $registrar = $this->registrar();
        [$term, $course, $offering, $section, $demand] = $this->createSchedulableClass($registrar, TermOffering::StateScheduled);
        $faculty = $this->faculty('Prof. Notified');
        $room = Room::query()->where('is_active', true)->firstOrFail();

        $run = ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusPublished,
            'publication_version' => 1,
        ]);
        SectionMeeting::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
            'published_at' => now(),
        ]);

        app(ScheduleReleaseNotificationService::class)->recordPublishedRun($run);

        $this->assertGreaterThanOrEqual(1, $faculty->notifications()->count());
    }

    public function test_special_term_externally_arranged_class_supports_practicum_adviser_designation(): void
    {
        $registrar = $this->registrar();
        $adviser = $this->faculty('Prof. OJT Adviser');

        $ay = AcademicYear::factory()->create();
        $term = Term::factory()->for($ay)->create([
            'type' => Term::TypeSpecialTerm,
            'state' => Term::StateActive,
        ]);
        $program = Program::factory()->create(['code' => 'DBM-OJT']);
        $cv = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['code' => 'OJT300']);
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => 'Work-Related Training (300 Hours)',
            'credit_units' => 6.0,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'state' => CourseSpecification::StateActive,
        ]);
        $entry = CurriculumEntry::factory()->for($cv, 'curriculumVersion')->for($spec, 'courseSpecification')->create([
            'term_type' => Term::TypeSpecialTerm,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'course_specification_id' => $spec->id,
            'confirmed_at' => now(),
            'state' => Section::StatePlanned,
        ]);

        $assignment = app(ManageTeachingAssignment::class)->designate(
            $section,
            $adviser,
            $registrar,
            'Special Term / Practicum adviser assignment',
        );

        $this->assertSame(ClassOfferingTeachingAssignment::RoleDesignated, $assignment->role);
        $this->assertSame($adviser->id, $assignment->faculty_user_id);
        $this->assertTrue($section->fresh()->isExternallyArranged());
    }

    private function registrar(): User
    {
        $role = Role::firstOrCreate(['name' => User::StaffRoleRegistrar, 'guard_name' => 'web']);
        foreach (['manage-schedules', 'view-term-planning', 'manage-offerings', 'manage-academic-setup'] as $permName) {
            $perm = Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
            $role->givePermissionTo($perm);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    private function faculty(string $name): User
    {
        $role = Role::firstOrCreate(['name' => User::StaffRoleFaculty, 'guard_name' => 'web']);
        $user = User::factory()->create(['name' => $name, 'status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array{0: Term, 1: Course, 2: TermOffering, 3: Section, 4: SchedulingDemand, 5: TermCohort}
     */
    private function createSchedulableClass(User $registrar, string $offeringState): array
    {
        $ay = AcademicYear::factory()->create();
        $term = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'recorded_by' => $registrar->id,
            'activated_at' => now(),
        ]);
        TermTeachingGridRow::query()->create([
            'term_calendar_package_id' => $package->id,
            'day_of_week' => 1,
            'starts_at' => '07:00:00',
            'ends_at' => '18:00:00',
        ]);
        TermTeachingGridRow::query()->create([
            'term_calendar_package_id' => $package->id,
            'day_of_week' => 2,
            'starts_at' => '07:00:00',
            'ends_at' => '18:00:00',
        ]);

        Room::factory()->create([
            'is_active' => true,
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 50,
        ]);

        $program = Program::factory()->create();
        $cv = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create();
        $spec = CourseSpecification::factory()->for($course)->create([
            'credit_units' => 3.0,
            'state' => CourseSpecification::StateActive,
        ]);
        $component = CourseComponent::factory()->for($spec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.0,
            'meeting_pattern' => '1x180',
            'room_type_default' => Room::TypeLectureRoom,
        ]);
        $entry = CurriculumEntry::factory()->for($cv, 'curriculumVersion')->for($spec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => $offeringState,
        ]);

        $cohort = TermCohort::factory()->for($term)->for($program)->for($cv, 'curriculumVersion')->create([
            'year_level' => 1,
            'confirmed_count' => 30,
            'confirmed_at' => now(),
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'capacity' => 40,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'confirmed_at' => now(),
            'state' => Section::StateOpen,
        ]);
        $section->cohorts()->attach($cohort->id, ['expected_count' => 30]);
        $group = SectionDeliveryGroup::factory()->for($section)->create([
            'expected_count' => 30,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        $teacher = $this->faculty('Prof. Ready');
        FacultyQualification::factory()->create([
            'faculty_user_id' => $teacher->id,
            'course_id' => $course->id,
            'is_active' => true,
        ]);
        FacultyAvailabilityDeclaration::factory()->for($term)->create([
            'faculty_user_id' => $teacher->id,
            'availability_mode' => FacultyAvailabilityDeclaration::ModeAnyApproved,
        ]);

        $demand = SchedulingDemand::factory()->create([
            'term_offering_id' => $offering->id,
            'course_component_id' => $component->id,
            'section_delivery_group_id' => $group->id,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'readiness_findings' => [],
        ]);

        return [$term, $course, $offering, $section, $demand, $cohort];
    }
}
