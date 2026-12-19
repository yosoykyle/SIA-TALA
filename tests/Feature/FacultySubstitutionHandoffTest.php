<?php

namespace Tests\Feature;

use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Actions\Scheduling\PublishedScheduleRevisionService;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\TermTimetable;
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
use App\Models\ScheduleRevisionEvent;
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
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class FacultySubstitutionHandoffTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Mail::fake();
    }

    public function test_faculty_can_report_unavailability_notice_and_notifies_registrars_without_mutating_timetable(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        $otherSection = Section::factory()->for($section->termOffering, 'termOffering')->create([
            'term_calendar_package_id' => $section->term_calendar_package_id,
            'course_specification_id' => $section->course_specification_id,
            'capacity' => 40,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'confirmed_at' => now(),
            'state' => Section::StateOpen,
        ]);

        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDay();

        // Reject reporting unavailability for a class the teacher does not own
        try {
            app(ManageFacultySubstitution::class)->notifyUnavailabilityNotice(
                term: $term,
                version: $version,
                faculty: $original,
                startsOn: $starts,
                endsOn: $ends,
                reason: 'Medical appointment',
                sectionIds: [$otherSection->id],
            );
            $this->fail('Expected ValidationException when reporting unavailability for an unowned section.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('section_ids', $exception->errors());
        }

        // Submit through FacultySchedule Livewire action
        $this->actingAs($original);

        Livewire::test(FacultySchedule::class, ['termId' => $term->id])
            ->assertOk()
            ->assertSee('Report unable to teach')
            ->assertActionVisible('reportUnavailable')
            ->callAction('reportUnavailable', data: [
                'starts_on' => $starts->toDateString(),
                'ends_on' => $ends->toDateString(),
                'section_ids' => [$section->id],
                'reason' => 'Medical leave for two days',
            ])
            ->assertHasNoActionErrors();

        // Timetable remains untouched (Decision then record)
        $this->assertSame(0, FacultySubstitution::query()->where('term_id', $term->id)->count());
        $this->assertSame(1, PublishedTimetableVersion::query()->where('term_id', $term->id)->count());

        // Registrar receives workspace-scoped notification with deep-link to TermTimetable
        $notification = $registrar->notifications()->latest()->first();
        $this->assertNotNull($notification);
        $this->assertSame('Faculty unable to teach — substitute needed', data_get($notification->data, 'title'));
        $this->assertSame(User::StaffRoleRegistrar, data_get($notification->data, 'viewData.'.WorkspaceNotificationMeta::WorkspaceKey));
        $actionUrl = (string) data_get($notification->data, 'actions.0.url', '');
        $this->assertStringContainsString('subFacultyId='.$original->id, $actionUrl);
    }

    public function test_registrar_can_replace_active_substitute_preserving_history_and_enforcing_guards(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        $firstSub = $this->faculty('Prof. First Sub');
        $secondSub = $this->faculty('Prof. Second Sub');
        $unqualifiedSub = $this->faculty('Prof. Unqualified Sub');

        FacultyQualification::factory()->create(['faculty_user_id' => $firstSub->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $secondSub->id, 'course_id' => $course->id, 'is_active' => true]);

        $service = app(ManageFacultySubstitution::class);
        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(3);

        /** @var FacultySubstitution $initial */
        $initial = $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Medical leave', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $firstSub->id],
        ])->first();

        // Reject replacing with same substitute
        try {
            $service->replace($initial, $version, $registrar, $firstSub->id, 'No change');
            $this->fail('Expected ValidationException when replacing with the same substitute.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('substitute_faculty_user_id', $exception->errors());
        }

        // Reject replacing with unqualified substitute
        try {
            $service->replace($initial, $version, $registrar, $unqualifiedSub->id, 'Emergency swap');
            $this->fail('Expected ValidationException when replacing with an unqualified substitute.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not qualified', collect($exception->errors())->flatten()->implode(' '));
        }

        // Succeed via TermTimetable Livewire replaceFacultySubstitution action
        $this->actingAs($registrar);

        Livewire::test(TermTimetable::class, ['termId' => $term->id, 'timetableState' => 'official'])
            ->assertOk()
            ->assertSee('Replace')
            ->assertSee('Make permanent')
            ->assertSee('End now')
            ->callAction('replaceFacultySubstitution', data: [
                'substitution_id' => $initial->id,
                'substitute_faculty_user_id' => $secondSub->id,
                'reason' => 'First substitute called in sick',
                'add_co_faculty' => true,
            ], arguments: ['substitutionId' => $initial->id])
            ->assertHasNoActionErrors();

        $initial->refresh();
        $this->assertSame(FacultySubstitution::StatusEnded, $initial->status);
        $this->assertNotNull($initial->ended_early_at);

        $replacement = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->where('section_id', $section->id)
            ->where('status', FacultySubstitution::StatusActive)
            ->first();

        $this->assertNotNull($replacement);
        $this->assertSame($secondSub->id, (int) $replacement->substitute_faculty_user_id);
        $this->assertSame($starts->toDateString(), $replacement->starts_on->toDateString());
        $this->assertSame($ends->toDateString(), $replacement->ends_on->toDateString());
        $this->assertTrue($replacement->add_co_faculty);

        // Previous sub, new sub, and original faculty notified
        $this->assertGreaterThanOrEqual(1, $firstSub->notifications()->where('data->title', 'Substitute assignment ended')->count());
        $this->assertGreaterThanOrEqual(1, $secondSub->notifications()->where('data->title', 'Substitute teaching assignment')->count());
        $this->assertGreaterThanOrEqual(1, $original->notifications()->where('data->title', 'Temporary substitute updated')->count());
    }

    public function test_revision_reconciliation_preserves_subs_on_room_change_blocks_time_clash_and_ends_on_cancel(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original, $meeting] = $this->createPublishedClassScenario($registrar);

        $altRoom = Room::factory()->create([
            'is_active' => true,
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 50,
        ]);
        $thirdRoom = Room::factory()->create([
            'is_active' => true,
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 50,
        ]);

        $subFaculty = $this->faculty('Prof. Sub Recon');
        FacultyQualification::factory()->create(['faculty_user_id' => $subFaculty->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyAvailabilityDeclaration::factory()->for($term)->create([
            'faculty_user_id' => $subFaculty->id,
            'availability_mode' => FacultyAvailabilityDeclaration::ModeAnyApproved,
        ]);

        // Give $subFaculty their own Tuesday 08:00-11:00 class on another section
        $otherCourse = Course::factory()->create();
        $otherSpec = CourseSpecification::factory()->for($otherCourse)->create(['credit_units' => 3.0, 'state' => CourseSpecification::StateActive]);
        $otherComp = CourseComponent::factory()->for($otherSpec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.0,
            'meeting_pattern' => '1x180',
            'room_type_default' => Room::TypeLectureRoom,
        ]);
        $otherEntry = CurriculumEntry::factory()->for($section->termOffering->curriculumEntry->curriculumVersion, 'curriculumVersion')->for($otherSpec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $otherOffering = TermOffering::factory()->for($term)->for($otherEntry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StateScheduled,
        ]);
        $otherSection = Section::factory()->for($otherOffering, 'termOffering')->create([
            'term_calendar_package_id' => $section->term_calendar_package_id,
            'course_specification_id' => $otherSpec->id,
            'capacity' => 40,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'confirmed_at' => now(),
            'state' => Section::StateOpen,
        ]);
        $otherCohort = TermCohort::factory()
            ->for($term)
            ->for($section->termOffering->curriculumEntry->curriculumVersion->program)
            ->for($section->termOffering->curriculumEntry->curriculumVersion, 'curriculumVersion')
            ->create([
                'year_level' => 1,
                'confirmed_count' => 25,
                'confirmed_at' => now(),
            ]);
        $otherSection->cohorts()->attach($otherCohort->id, ['expected_count' => 25]);
        $otherGroup = SectionDeliveryGroup::factory()->for($otherSection)->create([
            'expected_count' => 25,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        $otherDemand = SchedulingDemand::factory()->create([
            'term_offering_id' => $otherOffering->id,
            'course_component_id' => $otherComp->id,
            'section_delivery_group_id' => $otherGroup->id,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'readiness_findings' => [],
        ]);
        FacultyQualification::factory()->create(['faculty_user_id' => $subFaculty->id, 'course_id' => $otherCourse->id, 'is_active' => true]);

        SectionMeeting::query()->create([
            'schedule_run_id' => $run->id,
            'published_timetable_version_id' => $version->id,
            'scheduling_demand_id' => $otherDemand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $subFaculty->id,
            'room_id' => $thirdRoom->id,
            'day_of_week' => 2,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
            'published_at' => now(),
        ]);
        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $otherSection->id,
            'scheduling_demand_id' => $otherDemand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $subFaculty->id,
            'room_id' => $thirdRoom->id,
            'day_of_week' => 2,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $thirdRoom->code,
        ]);

        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(4);

        /** @var FacultySubstitution $sub */
        $sub = app(ManageFacultySubstitution::class)->createBatch($version, $registrar, $original->id, $starts, $ends, 'Medical leave', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $subFaculty->id],
        ])->first();

        $revisionService = app(PublishedScheduleRevisionService::class);

        // 1. Room revision preserves active substitution and re-points it to v2
        $revisionService->revise(
            run: $run,
            actor: $registrar,
            changeType: ScheduleRevisionEvent::ChangeRoom,
            changes: [['section_meeting_id' => $meeting->id, 'room_id' => $altRoom->id]],
            reason: 'Projector maintenance in original room',
        );

        $latestVersion = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();

        $sub->refresh();
        $this->assertSame(FacultySubstitution::StatusActive, $sub->status);
        $this->assertSame((int) $latestVersion->id, (int) $sub->published_timetable_version_id);

        // 2. Time change moving substituted section into $subFaculty's Tuesday 08:00-11:00 class is blocked
        $latestRun = ScheduleGenerationRun::query()->findOrFail($latestVersion->schedule_run_id);
        $currentMeeting = SectionMeeting::query()
            ->where('schedule_run_id', $latestRun->id)
            ->where('scheduling_demand_id', $demand->id)
            ->where('state', SectionMeeting::StateActive)
            ->firstOrFail();

        try {
            $revisionService->revise(
                run: $latestRun,
                actor: $registrar,
                changeType: ScheduleRevisionEvent::ChangeTime,
                changes: [[
                    'section_meeting_id' => $currentMeeting->id,
                    'day_of_week' => 2,
                    'starts_at' => '08:00:00',
                    'ends_at' => '11:00:00',
                ]],
                reason: 'Attempt conflicting shift',
            );
            $this->fail('Expected ValidationException when time change conflicts with active temporary substitute.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('active temporary substitute', collect($exception->errors())->flatten()->implode(' '));
        }

        // 3. Cancelling the section cleanly ends the active substitution
        $revisionService->cancelSection(
            run: $latestRun->fresh(),
            section: $section,
            actor: $registrar,
            reason: 'Section dissolved',
        );

        $sub->refresh();
        $this->assertSame(FacultySubstitution::StatusEnded, $sub->status);
        $this->assertNotNull($sub->ended_early_at);
    }

    public function test_convert_substitution_to_permanent_takeover_transfers_grade_ownership_and_closes_temp_sub(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        $substitute = $this->faculty('Prof. Takeover Sub');
        FacultyQualification::factory()->create(['faculty_user_id' => $substitute->id, 'course_id' => $course->id, 'is_active' => true]);
        FacultyAvailabilityDeclaration::factory()->for($term)->create([
            'faculty_user_id' => $substitute->id,
            'availability_mode' => FacultyAvailabilityDeclaration::ModeAnyApproved,
        ]);

        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(3);

        /** @var FacultySubstitution $sub */
        $sub = app(ManageFacultySubstitution::class)->createBatch($version, $registrar, $original->id, $starts, $ends, 'Initial sick leave', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $substitute->id],
        ])->first();

        $this->actingAs($registrar);

        Livewire::test(TermTimetable::class, ['termId' => $term->id, 'timetableState' => 'official'])
            ->assertOk()
            ->callAction('convertSubstitutionToTakeover', data: [
                'substitution_id' => $sub->id,
                'reason' => 'Original professor on extended leave for remainder of term',
            ], arguments: ['substitutionId' => $sub->id])
            ->assertHasNoActionErrors();

        // Temporary substitution is automatically closed
        $sub->refresh();
        $this->assertSame(FacultySubstitution::StatusEnded, $sub->status);
        $this->assertNotNull($sub->ended_early_at);

        // Designated grade ownership transferred to the substitute
        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'section_id' => $section->id,
            'faculty_user_id' => $substitute->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);

        // Latest published timetable version assigns the substitute directly
        $latestVersion = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();

        $this->assertGreaterThan($version->version, $latestVersion->version);
        $this->assertDatabaseHas('published_timetable_meetings', [
            'published_timetable_version_id' => $latestVersion->id,
            'section_id' => $section->id,
            'faculty_user_id' => $substitute->id,
        ]);
    }

    private function registrar(): User
    {
        $role = Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        foreach ([
            'ViewAny:Section', 'View:Section', 'Create:Section', 'Update:Section',
            'ViewAny:TermOffering', 'View:TermOffering', 'Create:TermOffering', 'Update:TermOffering',
            'ViewAny:SchedulingDemand', 'Create:SchedulingDemand', 'Update:SchedulingDemand',
            'ViewAny:ScheduleGenerationRun', 'View:ScheduleGenerationRun', 'Create:ScheduleGenerationRun', 'Update:ScheduleGenerationRun',
            'ViewAny:SectionMeeting', 'View:SectionMeeting', 'Update:SectionMeeting',
            'ViewAny:Room', 'View:Room', 'Create:Room', 'Update:Room',
            'ViewAny:FacultyQualification', 'View:FacultyQualification', 'Create:FacultyQualification', 'Update:FacultyQualification',
            'ViewAny:Term', 'View:Term', 'Update:Term',
            'ViewAny:TermCohort', 'View:TermCohort', 'Create:TermCohort', 'Update:TermCohort',
        ] as $permissionName) {
            $permission = Permission::findOrCreate($permissionName, 'web');
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    private function faculty(string $name): User
    {
        $role = Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $user = User::factory()->create(['name' => $name, 'status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array{0: Term, 1: Course, 2: Section, 3: SchedulingDemand, 4: ScheduleGenerationRun, 5: PublishedTimetableVersion, 6: Room, 7: User, 8: SectionMeeting}
     */
    private function createPublishedClassScenario(User $registrar): array
    {
        $ay = AcademicYear::factory()->create();
        $term = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'starts_on' => now()->subDays(5)->toDateString(),
            'ends_on' => now()->addDays(60)->toDateString(),
            'default_max_units' => 24.0,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'recorded_by' => $registrar->id,
            'activated_at' => now(),
        ]);
        foreach ([1, 2] as $day) {
            TermTeachingGridRow::query()->create([
                'term_calendar_package_id' => $package->id,
                'day_of_week' => $day,
                'starts_at' => '07:00:00',
                'ends_at' => '18:00:00',
            ]);
        }

        $room = Room::factory()->create([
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
            'state' => TermOffering::StateScheduled,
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
        $demand = SchedulingDemand::factory()->create([
            'term_offering_id' => $offering->id,
            'course_component_id' => $component->id,
            'section_delivery_group_id' => $group->id,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'readiness_findings' => [],
        ]);

        $original = $this->faculty('Prof. Original Teacher');
        FacultyQualification::factory()->create([
            'faculty_user_id' => $original->id,
            'course_id' => $course->id,
            'is_active' => true,
        ]);
        FacultyAvailabilityDeclaration::factory()->for($term)->create([
            'faculty_user_id' => $original->id,
            'availability_mode' => FacultyAvailabilityDeclaration::ModeAnyApproved,
        ]);

        $run = ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusPublished,
            'publication_version' => 1,
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'source_versions' => [],
            'content_hash' => hash('sha256', 'handoff-test-version-'.$term->id),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
        $meeting = SectionMeeting::query()->create([
            'schedule_run_id' => $run->id,
            'published_timetable_version_id' => $version->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $original->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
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

        return [$term, $course, $section, $demand, $run, $version, $room, $original, $meeting];
    }
}
