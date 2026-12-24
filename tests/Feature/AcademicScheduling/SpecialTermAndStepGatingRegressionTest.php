<?php

namespace Tests\Feature\AcademicScheduling;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Scheduling\ConfirmClassOffering;
use App\Actions\Scheduling\OpenExternallyArrangedClasses;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Actions\Scheduling\SchedulePublishService;
use App\Actions\Scheduling\TermCoverageProjection;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Models\CandidateScheduleRow;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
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
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use App\Support\TermPlanningStepState;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SpecialTermAndStepGatingRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_special_term_with_only_externally_arranged_classes_completes_without_weekly_meetings_and_opens_for_enrollment(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'type' => Term::TypeSpecialTerm,
        ]);
        $package = $this->createActiveCalendarPackage($term);

        $program = Program::factory()->create(['code' => 'DBM', 'name' => 'Diploma in Business Management', 'is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['code' => 'WRT 101', 'state' => Course::StateActive]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => 'Work-Related Training 1 (300 Hours)',
            'credit_units' => 6,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeSpecialTerm,
        ]);
        $cohort = TermCohort::factory()->for($term)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'reference' => 'DBM 1-1',
            'confirmed_count' => 20,
            'confirmed_at' => now(),
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'expected_count' => 20,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'code' => 'WRT101-1A',
            'class_reference' => 'WRT101-1A',
            'source' => Section::SourceRegular,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'capacity' => 20,
            'state' => Section::StatePlanned,
            'confirmed_at' => null,
        ]);
        SectionDeliveryGroup::factory()->for($section)->create([
            'name' => 'WRT101-1A',
            'expected_count' => 20,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        app(ConfirmClassOffering::class)->execute($section, $registrar, [$cohort->id => 20]);

        $this->assertSame(0, SchedulingDemand::query()->count());

        $coverage = app(TermCoverageProjection::class)->forTerm($term);
        $this->assertNotEmpty($coverage['rows']);
        $this->assertSame('Prepared', $coverage['rows'][0]['status']);

        $stepState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertTrue($stepState['classes_done']);
        $this->assertTrue($stepState['resources_done']);
        $this->assertTrue($stepState['has_only_externally_arranged_classes']);
        $this->assertFalse($stepState['all_externally_arranged_opened']);
        $this->assertFalse($stepState['timetable_done']);
        $this->assertTrue($stepState['steps']['resources']['unlocked']);
        $this->assertTrue($stepState['steps']['timetable']['unlocked']);

        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'classes'])
            ->test(TermClasses::class)
            ->assertSee('Work-Related Training 1 (300 Hours)')
            ->assertSee('Confirmed (External)')
            ->assertSee('Externally arranged')
            ->assertDontSee('Needs meeting requirements')
            ->assertDontSee('Room type needed');

        $timetableComponent = Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermTimetable::class)
            ->assertSee('No weekly timetable needed')
            ->assertDontSee('Add and confirm classes to prepare weekly meeting requirements for this term.')
            ->assertActionVisible('openExternallyArrangedClasses');

        $timetableComponent
            ->callAction('openExternallyArrangedClasses')
            ->assertHasNoActionErrors()
            ->assertSee('Classes are open for enrollment');

        $this->assertSame(Section::StateOpen, $section->fresh()->state);
        $this->assertSame(TermOffering::StateScheduled, $offering->fresh()->state);

        $publishedVersion = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->sole();
        $this->assertNull($publishedVersion->schedule_run_id);
        $this->assertSame(
            OpenExternallyArrangedClasses::SourceModeExternallyArrangedOnly,
            $publishedVersion->source_versions['mode'] ?? null,
        );
        $this->assertSame([$offering->id], $publishedVersion->source_versions['term_offering_ids'] ?? null);
        $this->assertSame([$section->id], $publishedVersion->source_versions['section_ids'] ?? null);
        $this->assertSame(
            0,
            PublishedTimetableMeeting::query()->where('published_timetable_version_id', $publishedVersion->id)->count(),
        );

        // Fresh page render with null schedule_run_id must not throw TypeError and keeps the clean opened state.
        Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermTimetable::class)
            ->assertOk()
            ->assertSee('Classes are open for enrollment')
            ->assertSee('Open enrollments')
            ->assertDontSee('Open solver report')
            ->assertActionHidden('openExternallyArrangedClasses');

        $openedState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertTrue($openedState['all_externally_arranged_opened']);
        $this->assertTrue($openedState['timetable_done']);
    }

    public function test_sequential_step_hard_gating_locks_later_steps_and_blocks_server_side_mutations_until_previous_step_is_done(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create([
            'state' => Term::StateDraft,
            'type' => Term::TypeFirstSemester,
        ]);
        $package = $this->createActiveCalendarPackage($term);

        Room::factory()->create([
            'code' => 'RM-201',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $faculty = User::factory()->create([
            ...User::staffNamePayload('Marco', null, 'Villanueva'),
            'status' => User::StatusActive,
        ]);
        $faculty->assignRole(User::StaffRoleFaculty);

        // Pending draft calendar revision on top of active calendar locks Step 2 until activated.
        $draftRevision = TermCalendarPackage::factory()->for($term)->create([
            'version' => (int) $package->version + 1,
            'state' => TermCalendarPackage::StateDraft,
            'activated_at' => null,
        ]);

        $draftRevisionState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertFalse($draftRevisionState['calendar_done']);
        $this->assertTrue($draftRevisionState['steps']['classes']['locked']);
        $this->assertSame(1, $draftRevisionState['steps']['classes']['required_step_number']);

        $draftRevision->delete();

        // Create 2 classes: 1 confirmed (with demand) + 1 still unconfirmed draft -> Step 2 is NOT done.
        [$courseA] = $this->createRecurringClassInTerm($term, $package, 'CS 301', 'BSCS-3A', confirmed: true, actor: $registrar);
        [, $draftSection] = $this->createRecurringClassInTerm($term, $package, 'CS 302', 'BSCS-3A', confirmed: false, actor: $registrar);

        $partialState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertTrue($partialState['has_confirmed_class']);
        $this->assertFalse($partialState['classes_done']);
        $this->assertTrue($partialState['steps']['resources']['locked']);
        $this->assertSame(2, $partialState['steps']['resources']['required_step_number']);
        $this->assertTrue($partialState['steps']['timetable']['locked']);
        $this->assertSame(2, $partialState['steps']['timetable']['required_step_number']);

        Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermResources::class)
            ->assertSee('Complete Step 2 first')
            ->assertActionHidden('addRoom');

        Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermTimetable::class)
            ->assertSee('Complete Step 2 first')
            ->assertActionHidden('generateTimetable');

        // Confirm the remaining draft class -> Step 2 becomes Done, Step 3 unlocks, Step 4 locks behind Step 3.
        $cohortId = TermCohort::query()->where('term_id', $term->id)->value('id');
        app(ConfirmClassOffering::class)->execute($draftSection, $registrar, [(int) $cohortId => 25]);

        $step2DoneState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertTrue($step2DoneState['classes_done']);
        $this->assertTrue($step2DoneState['steps']['resources']['unlocked']);
        $this->assertTrue($step2DoneState['steps']['timetable']['locked']);
        $this->assertSame(3, $step2DoneState['steps']['timetable']['required_step_number']);

        // Qualify faculty for both courses WITHOUT recording availability -> Step 3 still NOT done, Step 4 still locked.
        $courseBId = $draftSection->fresh()->courseRevision->course_id;
        foreach ([$courseA->id, $courseBId] as $courseId) {
            FacultyQualification::factory()->create([
                'faculty_user_id' => $faculty->id,
                'course_id' => $courseId,
                'is_active' => true,
                'recorded_by' => $registrar->id,
            ]);
        }

        $withoutAvailabilityState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertFalse($withoutAvailabilityState['resources_done']);
        $this->assertTrue($withoutAvailabilityState['steps']['timetable']['locked']);
        $this->assertSame(3, $withoutAvailabilityState['steps']['timetable']['required_step_number']);

        Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermTimetable::class)
            ->assertSee('Complete Step 3 first')
            ->assertDontSee('Ready to generate');

        // Record faculty availability -> Step 3 becomes Done and Step 4 unlocks.
        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            term: $term,
            faculty: $faculty,
            actor: $faculty,
            availabilityMode: FacultyAvailabilityDeclaration::ModeAnyApproved,
        );

        $readyState = TermPlanningStepState::evaluate($term->fresh(), readOnly: false);
        $this->assertTrue($readyState['resources_done']);
        $this->assertTrue($readyState['steps']['timetable']['unlocked']);
        $this->assertFalse($readyState['steps']['timetable']['locked']);
    }

    public function test_publishing_mixed_term_timetable_also_opens_confirmed_externally_arranged_classes(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'type' => Term::TypeSecondSemester,
        ]);
        $package = $this->createActiveCalendarPackage($term);

        $room = Room::factory()->create([
            'code' => 'RM-305',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $faculty = User::factory()->create([
            ...User::staffNamePayload('Elena', null, 'Mendoza'),
            'status' => User::StatusActive,
        ]);
        $faculty->assignRole(User::StaffRoleFaculty);

        [$recurringCourse, $recurringSection, $recurringOffering, $demand] = $this->createRecurringClassInTerm(
            $term,
            $package,
            'IT 401',
            'BSIT-4A',
            confirmed: true,
            actor: $registrar,
        );

        FacultyQualification::factory()->create([
            'faculty_user_id' => $faculty->id,
            'course_id' => $recurringCourse->id,
            'is_active' => true,
            'recorded_by' => $registrar->id,
        ]);

        // Add a confirmed externally arranged OJT class in the same term.
        $cohort = TermCohort::query()->where('term_id', $term->id)->firstOrFail();
        $externalCourse = Course::factory()->create(['code' => 'OJT 402', 'state' => Course::StateActive]);
        $externalSpec = CourseSpecification::factory()->for($externalCourse)->create([
            'title' => 'Practicum (300 Hours)',
            'credit_units' => 6,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $externalEntry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $cohort->curriculum_version_id,
            'course_specification_id' => $externalSpec->id,
            'year_level' => '4',
            'term_type' => Term::TypeSecondSemester,
        ]);
        $externalOffering = TermOffering::factory()->for($term)->for($externalEntry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'expected_count' => 25,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $externalSection = Section::factory()->for($externalOffering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $externalSpec->id,
            'code' => 'OJT402-4A',
            'class_reference' => 'OJT402-4A',
            'source' => Section::SourceRegular,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'capacity' => 25,
            'state' => Section::StatePlanned,
            'confirmed_at' => null,
        ]);
        SectionDeliveryGroup::factory()->for($externalSection)->create([
            'name' => 'OJT402-4A',
            'expected_count' => 25,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        app(ConfirmClassOffering::class)->execute($externalSection, $registrar, [$cohort->id => 25]);

        $run = ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'contract_version' => ScheduleGenerationRun::ContractVersion,
            'candidate_state' => 'Accepted',
            'candidate_reviewed_by' => $registrar->id,
            'candidate_reviewed_at' => now(),
            'requested_by' => $registrar->id,
            'published_by' => null,
            'published_at' => null,
            'input_snapshot' => [
                'calendar_package_id' => $package->id,
            ],
        ]);

        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:30:00',
            'room_id' => $room->id,
            'faculty_user_id' => $faculty->id,
            'status' => CandidateScheduleRow::StatusOk,
            'violations' => [],
            'warnings' => [],
        ]);

        app(SchedulePublishService::class)->publish($run, $registrar);

        $this->assertSame(Section::StateOpen, $recurringSection->fresh()->state);
        $this->assertSame(TermOffering::StateScheduled, $recurringOffering->fresh()->state);
        $this->assertSame(Section::StateOpen, $externalSection->fresh()->state);
        $this->assertSame(TermOffering::StateScheduled, $externalOffering->fresh()->state);
    }

    private function createActiveCalendarPackage(Term $term): TermCalendarPackage
    {
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);

        TermTeachingGridRow::factory()->for($package, 'package')->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        return $package;
    }

    /**
     * @return array{0: Course, 1: Section, 2: TermOffering, 3: SchedulingDemand|null}
     */
    private function createRecurringClassInTerm(
        Term $term,
        TermCalendarPackage $package,
        string $courseCode,
        string $cohortReference,
        bool $confirmed,
        User $actor,
    ): array {
        $cohort = TermCohort::query()->where('term_id', $term->id)->where('reference', $cohortReference)->first();

        if (! $cohort instanceof TermCohort) {
            $program = Program::factory()->create(['is_active' => true]);
            $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
            $cohort = TermCohort::factory()->for($term)->for($program)->create([
                'curriculum_version_id' => $curriculum->id,
                'reference' => $cohortReference,
                'confirmed_count' => 30,
                'confirmed_at' => now(),
            ]);
        } else {
            $curriculum = $cohort->curriculumVersion;
        }

        $course = Course::factory()->create(['code' => $courseCode, 'state' => Course::StateActive]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => 'Title '.$courseCode,
            'credit_units' => 3,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        CourseComponent::factory()->for($spec)->create([
            'component_type' => CourseComponent::TypeLecture,
            'meeting_pattern' => '1x90',
            'weekly_contact_hours' => 1.5,
            'room_type_default' => CourseComponent::RoomTypeLectureRoom,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => $term->type,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'expected_count' => 25,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'code' => str_replace(' ', '', $courseCode).'-1A',
            'class_reference' => str_replace(' ', '', $courseCode).'-1A',
            'source' => Section::SourceRegular,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'capacity' => 30,
            'state' => Section::StatePlanned,
            'confirmed_at' => null,
        ]);
        SectionDeliveryGroup::factory()->for($section)->create([
            'name' => $section->code,
            'expected_count' => 25,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        if ($confirmed) {
            app(ConfirmClassOffering::class)->execute($section, $actor, [$cohort->id => 25]);
        }

        $demand = SchedulingDemand::query()
            ->where('term_offering_id', $offering->id)
            ->first();

        return [$course, $section->fresh(), $offering->fresh(), $demand];
    }

    private function staff(string $roleName): User
    {
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $role = Role::findOrCreate($roleName, 'web');
        if ($roleName === User::StaffRoleRegistrar) {
            $role->syncPermissions([
                Permission::findOrCreate('manage-schedules', 'web'),
                Permission::findOrCreate('approve-documents', 'web'),
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => $roleName]);

        return $user;
    }
}
