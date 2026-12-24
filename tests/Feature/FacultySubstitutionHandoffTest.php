<?php

namespace Tests\Feature;

use App\Actions\Grades\GradeRosterLockedException;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Actions\Scheduling\PublishedScheduleRevisionService;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\TermTimetable;
use App\Models\AcademicYear;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultySubstitution;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\GradeRosterVersion;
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
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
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
                'access_mode' => FacultySubstitution::AccessModeCoFaculty,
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
        $this->assertSame(FacultySubstitution::AccessModeCoFaculty, $replacement->access_mode);
        $this->assertFalse($replacement->delegated_grade_encoding);
        $this->assertNotNull($replacement->teaching_assignment_id);
        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'id' => $replacement->teaching_assignment_id,
            'section_id' => $section->id,
            'faculty_user_id' => $secondSub->id,
            'role' => ClassOfferingTeachingAssignment::RoleCoFaculty,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);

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

    public function test_date_range_aware_substitution_eligibility_excludes_only_active_weekday_conflicts_and_explains_reasons(): void
    {
        $registrar = $this->registrar();
        [$term, $baseCourse, $baseSection, $baseDemand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        $term->forceFill([
            'starts_on' => '2026-11-01',
            'ends_on' => '2027-03-31',
            'default_max_units' => 24.0,
        ])->save();

        $otherProf = $this->faculty('Prof. Other Faculty');
        $emma = $this->namedFaculty('Emma', 'E.', 'Carrillo');
        $backupSub = $this->faculty('Prof. Backup Free');

        // Target class HMX1206 (Tue/Fri 8:00-9:30 AM) taught by $original
        [$hmxCourse, $hmxSection] = $this->createAdditionalPublishedSection(
            term: $term,
            baseSection: $baseSection,
            run: $run,
            version: $version,
            room: $room,
            faculty: $original,
            courseCode: 'HMX1206',
            creditUnits: 3.0,
            meetings: [
                ['day' => 2, 'start' => '08:00:00', 'end' => '09:30:00'],
                ['day' => 5, 'start' => '08:00:00', 'end' => '09:30:00'],
            ],
        );

        // ACCT103 (Fri 8:00-9:30 AM) taught by $otherProf
        [$acctCourse, $acctSection] = $this->createAdditionalPublishedSection(
            term: $term,
            baseSection: $baseSection,
            run: $run,
            version: $version,
            room: $room,
            faculty: $otherProf,
            courseCode: 'ACCT103',
            creditUnits: 3.0,
            meetings: [
                ['day' => 5, 'start' => '08:00:00', 'end' => '09:30:00'],
            ],
        );

        // Emma's own non-conflicting base class MGT101 (Wed 1:00-4:00 PM, 3 units)
        $this->createAdditionalPublishedSection(
            term: $term,
            baseSection: $baseSection,
            run: $run,
            version: $version,
            room: $room,
            faculty: $emma,
            courseCode: 'MGT101',
            creditUnits: 3.0,
            meetings: [
                ['day' => 3, 'start' => '13:00:00', 'end' => '16:00:00'],
            ],
        );

        FacultyQualification::factory()->create(['faculty_user_id' => $emma->id, 'course_id' => $hmxCourse->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $emma->id, 'course_id' => $acctCourse->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $backupSub->id, 'course_id' => $hmxCourse->id, 'is_active' => true]);

        $service = app(ManageFacultySubstitution::class);
        $mon = CarbonImmutable::parse('2026-12-21');
        $wed = CarbonImmutable::parse('2026-12-23');
        $fri = CarbonImmutable::parse('2026-12-25');

        // Emma is temporarily substituting ACCT103 (Fri 8:00-9:30 AM) across Mon Dec 21 - Fri Dec 25, 2026
        $emmaAcctSub = $service->createBatch($version, $registrar, $otherProf->id, $mon, $fri, 'Seminar', [
            ['section_id' => $acctSection->id, 'substitute_faculty_user_id' => $emma->id],
        ])->first();
        $this->assertInstanceOf(FacultySubstitution::class, $emmaAcctSub);

        // 1. Single-day Monday leave (12/21/2026) does NOT exclude Emma (conflict is on Friday only)
        $monAvailable = $service->availableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $mon);
        $monUnavailable = $service->unavailableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $mon);

        $this->assertArrayHasKey($emma->id, $monAvailable);
        $this->assertSame('Emma E. Carrillo (6 / 24 units · 18 left)', $monAvailable[$emma->id]);
        $this->assertSame([], $monUnavailable);

        // 2. Partial-week Mon-Wed leave (includes HMX1206 Tuesday meeting, excludes Friday) also keeps Emma eligible
        $monWedAvailable = $service->availableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $wed);
        $this->assertArrayHasKey($emma->id, $monWedAvailable);
        $this->assertSame([], $service->unavailableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $wed));

        // 3. Multi-day Friday-including leave (Mon-Fri) DOES exclude Emma and surfaces structured conflict reason
        $weekAvailable = $service->availableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $fri);
        $weekUnavailable = $service->unavailableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $fri);

        $this->assertArrayNotHasKey($emma->id, $weekAvailable);
        $this->assertArrayHasKey($backupSub->id, $weekAvailable);
        $this->assertCount(1, $weekUnavailable);
        $this->assertSame($emma->id, $weekUnavailable[0]['faculty_id']);
        $this->assertSame('Emma E. Carrillo', $weekUnavailable[0]['teacher_name']);
        $this->assertStringContainsString('conflicts Fri 8:00–9:30 AM with ACCT103', $weekUnavailable[0]['reason']);

        // 4. TermTimetable record modal renders Emma's inline conflict explanation when Friday is in range
        $this->actingAs($registrar);

        Livewire::test(TermTimetable::class, [
            'termId' => $term->id,
            'timetableState' => 'official',
            'subFacultyId' => $original->id,
            'subStartsOn' => $mon->toDateString(),
            'subEndsOn' => $fri->toDateString(),
        ])
            ->assertOk()
            ->mountAction('recordFacultySubstitution')
            ->assertMountedActionModalSee('Unavailable qualified teacher')
            ->assertMountedActionModalSee('Emma E. Carrillo')
            ->assertMountedActionModalSee('conflicts Fri 8:00–9:30 AM with ACCT103');

        // 5. Sub-range intersection: if Emma's ACCT103 sub only spans Mon-Wed, Fri-including leave does NOT conflict
        $emmaAcctSub->forceFill(['ends_on' => $wed->toDateString()])->save();

        $subRangeAvailable = $service->availableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $fri);
        $this->assertArrayHasKey($emma->id, $subRangeAvailable);
        $this->assertSame([], $service->unavailableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $fri));

        // Restore Mon-Fri on Emma's ACCT103 sub for remaining assertions
        $emmaAcctSub->forceFill(['ends_on' => $fri->toDateString()])->save();

        // 6. Overload unit readout includes base + active overlapping temp sub units consistently with projectedOverloadWarnings
        $term->forceFill(['default_max_units' => 6.0])->save();
        $overloadAvailable = $service->availableSubstitutesForSection($version, $hmxSection->id, $original->id, $mon, $mon);
        $this->assertSame('Emma E. Carrillo (6 / 6 units · Overload warning +3)', $overloadAvailable[$emma->id]);

        $warnings = $service->projectedOverloadWarnings(
            version: $version,
            term: $term->fresh(),
            batchSectionsBySubstitute: [$emma->id => [$hmxSection->id]],
            overlappingSubstitutions: FacultySubstitution::query()->where('term_id', $term->id)->overlappingRange($mon, $mon)->get(),
        );
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('9 / 6 units (+3 over cap)', $warnings[0]);
    }

    public function test_create_batch_and_replace_enforce_active_weekday_conflict_rules_and_replace_modal_shows_reasons(): void
    {
        $registrar = $this->registrar();
        [$term, $baseCourse, $baseSection, $baseDemand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        $term->forceFill([
            'starts_on' => '2026-11-01',
            'ends_on' => '2027-03-31',
            'default_max_units' => 24.0,
        ])->save();

        $emma = $this->namedFaculty('Emma', 'E.', 'Carrillo');
        $backupSub = $this->faculty('Prof. Backup Cover');

        // Target class HMX1206 (Tue/Fri 8:00-9:30 AM)
        [$hmxCourse, $hmxSection] = $this->createAdditionalPublishedSection(
            term: $term,
            baseSection: $baseSection,
            run: $run,
            version: $version,
            room: $room,
            faculty: $original,
            courseCode: 'HMX1206',
            creditUnits: 3.0,
            meetings: [
                ['day' => 2, 'start' => '08:00:00', 'end' => '09:30:00'],
                ['day' => 5, 'start' => '08:00:00', 'end' => '09:30:00'],
            ],
        );

        // Emma teaches ACCT103 on Friday 8:00-9:30 AM as a base class
        $this->createAdditionalPublishedSection(
            term: $term,
            baseSection: $baseSection,
            run: $run,
            version: $version,
            room: $room,
            faculty: $emma,
            courseCode: 'ACCT103',
            creditUnits: 3.0,
            meetings: [
                ['day' => 5, 'start' => '08:00:00', 'end' => '09:30:00'],
            ],
        );

        FacultyQualification::factory()->create(['faculty_user_id' => $emma->id, 'course_id' => $hmxCourse->id, 'is_active' => true]);
        FacultyQualification::factory()->create(['faculty_user_id' => $backupSub->id, 'course_id' => $hmxCourse->id, 'is_active' => true]);

        $service = app(ManageFacultySubstitution::class);
        $mon = CarbonImmutable::parse('2026-12-21');
        $tue = CarbonImmutable::parse('2026-12-22');
        $fri = CarbonImmutable::parse('2026-12-25');

        // 1. createBatch allows Emma on Mon-Tue leave (no Friday in range)
        /** @var FacultySubstitution $monTueSub */
        $monTueSub = $service->createBatch($version, $registrar, $original->id, $mon, $tue, 'Short leave', [
            ['section_id' => $hmxSection->id, 'substitute_faculty_user_id' => $emma->id],
        ])->first();
        $this->assertSame($emma->id, (int) $monTueSub->substitute_faculty_user_id);

        // 2. replace allows swapping to Emma on a Mon-only sub
        $service->endEarly($monTueSub, $registrar);
        /** @var FacultySubstitution $monBackupSub */
        $monBackupSub = $service->createBatch($version, $registrar, $original->id, $mon, $mon, 'Single-day leave', [
            ['section_id' => $hmxSection->id, 'substitute_faculty_user_id' => $backupSub->id],
        ])->first();
        $replacedMon = $service->replace($monBackupSub, $version, $registrar, $emma->id, 'Emma can cover Monday');
        $this->assertSame($emma->id, (int) $replacedMon->substitute_faculty_user_id);
        $service->endEarly($replacedMon, $registrar);

        // 3. createBatch blocks Emma when Friday is inside the range
        try {
            $service->createBatch($version, $registrar, $original->id, $mon, $fri, 'Full-week leave', [
                ['section_id' => $hmxSection->id, 'substitute_faculty_user_id' => $emma->id],
            ]);
            $this->fail('Expected ValidationException when Friday conflict falls within date range.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('timetable conflict', collect($exception->errors())->flatten()->implode(' '));
            $this->assertStringContainsString('ACCT103', collect($exception->errors())->flatten()->implode(' '));
        }

        // 4. replace blocks Emma when Friday is inside the existing substitution range, and replace modal surfaces the reason
        /** @var FacultySubstitution $weekBackupSub */
        $weekBackupSub = $service->createBatch($version, $registrar, $original->id, $mon, $fri, 'Full-week leave', [
            ['section_id' => $hmxSection->id, 'substitute_faculty_user_id' => $backupSub->id],
        ])->first();

        try {
            $service->replace($weekBackupSub, $version, $registrar, $emma->id, 'Attempt conflicting swap');
            $this->fail('Expected ValidationException in replace() when Friday conflict falls within range.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('timetable conflict', collect($exception->errors())->flatten()->implode(' '));
            $this->assertStringContainsString('ACCT103', collect($exception->errors())->flatten()->implode(' '));
        }

        $this->actingAs($registrar);

        Livewire::test(TermTimetable::class, ['termId' => $term->id, 'timetableState' => 'official'])
            ->assertOk()
            ->mountAction('replaceFacultySubstitution', arguments: ['substitutionId' => $weekBackupSub->id])
            ->assertMountedActionModalSee('Unavailable qualified teacher')
            ->assertMountedActionModalSee('Emma E. Carrillo')
            ->assertMountedActionModalSee('conflicts Fri 8:00–9:30 AM with ACCT103');
    }

    public function test_temporary_co_faculty_access_is_revoked_on_replace_and_end_early_while_preserving_preexisting_co_faculty(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        app(ManageTeachingAssignment::class)->designate($section, $original, $registrar, 'Published timetable v1');

        $firstSub = $this->faculty('Prof. Temp CoFaculty One');
        $secondSub = $this->faculty('Prof. Temp CoFaculty Two');
        $permanentCoFacultySub = $this->faculty('Prof. Existing Permanent CoFaculty');

        foreach ([$firstSub, $secondSub, $permanentCoFacultySub] as $candidate) {
            FacultyQualification::factory()->create([
                'faculty_user_id' => $candidate->id,
                'course_id' => $course->id,
                'is_active' => true,
            ]);
        }

        // Pre-existing permanent co-faculty assignment must not be revoked by temporary substitution lifecycle
        $preexistingCoAssignment = app(ManageTeachingAssignment::class)->addCoFaculty(
            $section,
            $permanentCoFacultySub,
            $registrar,
            'Approved team-teaching observer',
        );

        $service = app(ManageFacultySubstitution::class);
        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(3);

        // 1. Reject invalid access_mode values
        try {
            $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Medical leave', [
                ['section_id' => $section->id, 'substitute_faculty_user_id' => $firstSub->id],
            ], accessMode: 'shared_gradebook');
            $this->fail('Expected ValidationException for unsupported access_mode.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('access_mode', $exception->errors());
        }

        // 2. Grant temporary co-faculty on createBatch and revoke it when replaced
        /** @var FacultySubstitution $subOne */
        $subOne = $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Conference travel', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $firstSub->id],
        ], accessMode: FacultySubstitution::AccessModeCoFaculty)->first();

        $this->assertSame(FacultySubstitution::AccessModeCoFaculty, $subOne->access_mode);
        $this->assertTrue($subOne->add_co_faculty);
        $this->assertFalse($subOne->delegated_grade_encoding);
        $this->assertNotNull($subOne->teaching_assignment_id);

        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'id' => $subOne->teaching_assignment_id,
            'section_id' => $section->id,
            'faculty_user_id' => $firstSub->id,
            'role' => ClassOfferingTeachingAssignment::RoleCoFaculty,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);

        // Replace with coverage_only -> firstSub's temporary CO_FACULTY is ended cleanly
        $subTwo = $service->replace(
            substitution: $subOne,
            version: $version,
            actor: $registrar,
            newSubstituteFacultyId: $secondSub->id,
            reason: 'First substitute unavailable',
            accessMode: FacultySubstitution::AccessModeCoverageOnly,
        );

        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'id' => $subOne->teaching_assignment_id,
            'state' => ClassOfferingTeachingAssignment::StateEnded,
        ]);
        $this->assertSame(FacultySubstitution::AccessModeCoverageOnly, $subTwo->access_mode);
        $this->assertNull($subTwo->teaching_assignment_id);

        // Replace with co_faculty for $secondSub -> endEarly revokes it cleanly
        $service->endEarly($subTwo, $registrar);
        /** @var FacultySubstitution $subThree */
        $subThree = $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Short leave', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $secondSub->id],
        ], accessMode: FacultySubstitution::AccessModeCoFaculty)->first();

        $this->assertNotNull($subThree->teaching_assignment_id);
        $service->endEarly($subThree, $registrar);

        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'id' => $subThree->teaching_assignment_id,
            'state' => ClassOfferingTeachingAssignment::StateEnded,
        ]);

        // 3. Pre-existing permanent co-faculty assignment stays active after temporary sub ends
        /** @var FacultySubstitution $subPermanent */
        $subPermanent = $service->createBatch($version, $registrar, $original->id, $starts, $ends, 'Leave with existing observer', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $permanentCoFacultySub->id],
        ], accessMode: FacultySubstitution::AccessModeCoFaculty)->first();

        $this->assertNull($subPermanent->teaching_assignment_id);
        $service->endEarly($subPermanent, $registrar);

        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'id' => $preexistingCoAssignment->id,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);

        // Original professor remained sole designated owner throughout
        $this->assertSame(1, ClassOfferingTeachingAssignment::query()
            ->where('section_id', $section->id)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->count());
        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'section_id' => $section->id,
            'faculty_user_id' => $original->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);
    }

    public function test_delegate_grades_mode_transfers_sole_designated_ownership_enforces_single_submitter_and_guards_submitted_rosters(): void
    {
        $registrar = $this->registrar();
        [$term, $course, $section, $demand, $run, $version, $room, $original] = $this->createPublishedClassScenario($registrar);

        [$roster, $row] = $this->attachEnrolledGradeRoster($section, $term, $original, $registrar);

        $substitute = $this->faculty('Prof. Delegated Sub');
        $replacementSub = $this->faculty('Prof. Delegated Replacement');
        foreach ([$substitute, $replacementSub] as $candidate) {
            FacultyQualification::factory()->create([
                'faculty_user_id' => $candidate->id,
                'course_id' => $course->id,
                'is_active' => true,
            ]);
        }

        $starts = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = $starts->addDays(4);

        $this->actingAs($registrar);

        // 1. Record substitution via TermTimetable with delegate_grades mode
        $undoRepeaterFake = Repeater::fake();
        try {
            Livewire::test(TermTimetable::class, [
                'termId' => $term->id,
                'timetableState' => 'official',
                'subFacultyId' => $original->id,
                'subStartsOn' => $starts->toDateString(),
                'subEndsOn' => $ends->toDateString(),
            ])
                ->assertOk()
                ->callAction('recordFacultySubstitution', data: [
                    'original_faculty_user_id' => $original->id,
                    'starts_on' => $starts->toDateString(),
                    'ends_on' => $ends->toDateString(),
                    'reason' => 'Extended medical leave during grade encoding',
                    'assignments' => [
                        ['section_id' => $section->id, 'substitute_faculty_user_id' => $substitute->id],
                    ],
                    'access_mode' => FacultySubstitution::AccessModeDelegateGrades,
                ])
                ->assertHasNoActionErrors();
        } finally {
            $undoRepeaterFake();
        }

        /** @var FacultySubstitution $delegatedSub */
        $delegatedSub = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->where('section_id', $section->id)
            ->where('status', FacultySubstitution::StatusActive)
            ->firstOrFail();

        $this->assertSame(FacultySubstitution::AccessModeDelegateGrades, $delegatedSub->access_mode);
        $this->assertTrue($delegatedSub->delegated_grade_encoding);
        $this->assertFalse($delegatedSub->add_co_faculty);
        $this->assertNotNull($delegatedSub->teaching_assignment_id);

        // PRD 05 §3.2 single-designated-owner invariant: strictly 1 active RoleDesignated, now owned by $substitute
        $activeDesignated = ClassOfferingTeachingAssignment::query()
            ->where('section_id', $section->id)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->get();
        $this->assertCount(1, $activeDesignated);
        $this->assertSame($substitute->id, (int) $activeDesignated->first()->faculty_user_id);

        $roster->refresh();
        $this->assertSame($substitute->id, (int) $roster->faculty_user_id);
        $this->assertSame((int) $delegatedSub->teaching_assignment_id, (int) $roster->teaching_assignment_id);

        // Clinic 5 single-submitter guard: original professor is blocked from saving draft
        $saveDraft = app(SaveGradeRosterDraft::class);
        try {
            $saveDraft->execute(
                $roster,
                [['id' => $row->id, 'final_result' => '1.50', 'inc_completion_note' => null]],
                $roster->lock_version,
                $roster->membership_signature,
                $original,
            );
            $this->fail('Expected GradeRosterLockedException when non-designated original faculty attempts draft save.');
        } catch (GradeRosterLockedException $exception) {
            $this->assertSame(GradeRosterLockedException::ReasonNotDesignated, $exception->reason);
        }

        // Designated substitute CAN save draft grades cleanly
        $savedRoster = $saveDraft->execute(
            $roster,
            [['id' => $row->id, 'final_result' => '1.75', 'inc_completion_note' => null]],
            $roster->lock_version,
            $roster->membership_signature,
            $substitute,
        );
        $this->assertSame('1.75', $row->fresh()->final_result);

        // 2. End early on Draft roster via TermTimetable defaults restore_original_grade_owner = true and preserves draft work
        Livewire::test(TermTimetable::class, ['termId' => $term->id, 'timetableState' => 'official'])
            ->assertOk()
            ->mountAction('endFacultySubstitution', arguments: ['substitutionId' => $delegatedSub->id])
            ->assertMountedActionModalSee('Return designated grade-encoding ownership to '.$original->name)
            ->assertActionDataSet(['restore_original_grade_owner' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $delegatedSub->refresh();
        $this->assertSame(FacultySubstitution::StatusEnded, $delegatedSub->status);
        $this->assertSame(1, ClassOfferingTeachingAssignment::query()
            ->where('section_id', $section->id)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->count());
        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'section_id' => $section->id,
            'faculty_user_id' => $original->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);
        $this->assertSame('1.75', $row->fresh()->final_result);

        // Substitute can no longer save after ownership returned
        $roster->refresh();
        try {
            $saveDraft->execute(
                $roster,
                [['id' => $row->id, 'final_result' => '2.00', 'inc_completion_note' => null]],
                $roster->lock_version,
                $roster->membership_signature,
                $substitute,
            );
            $this->fail('Expected GradeRosterLockedException after ownership returned to original professor.');
        } catch (GradeRosterLockedException $exception) {
            $this->assertSame(GradeRosterLockedException::ReasonNotDesignated, $exception->reason);
        }

        // 3. Submitted un-released roster warning on record + delegation returns roster to Draft without dropping grades
        $submittedByOriginal = app(SubmitGradeRoster::class)->execute($roster->fresh(), $original);
        $this->assertSame(GradeRoster::StateSubmitted, $submittedByOriginal->state);

        $undoRepeaterFake = Repeater::fake();
        try {
            Livewire::test(TermTimetable::class, [
                'termId' => $term->id,
                'timetableState' => 'official',
                'subFacultyId' => $original->id,
                'subStartsOn' => $starts->toDateString(),
                'subEndsOn' => $ends->toDateString(),
            ])
                ->assertOk()
                ->mountAction('recordFacultySubstitution')
                ->setActionData([
                    'assignments' => [
                        ['section_id' => $section->id, 'substitute_faculty_user_id' => $substitute->id],
                    ],
                    'access_mode' => FacultySubstitution::AccessModeDelegateGrades,
                    'reason' => 'Re-delegated for post-submission review',
                ])
                ->assertMountedActionModalSee('Submitted grade roster warning')
                ->callMountedAction()
                ->assertHasNoActionErrors();
        } finally {
            $undoRepeaterFake();
        }

        $roster->refresh();
        $this->assertSame($substitute->id, (int) $roster->faculty_user_id);
        $this->assertSame(GradeRoster::StateDraft, $roster->state);
        $this->assertSame('1.75', $row->fresh()->final_result);
        $this->assertDatabaseHas('grade_roster_versions', [
            'grade_roster_id' => $roster->id,
            'state' => GradeRosterVersion::StateInvalidated,
        ]);

        /** @var FacultySubstitution $secondDelegatedSub */
        $secondDelegatedSub = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->where('section_id', $section->id)
            ->where('status', FacultySubstitution::StatusActive)
            ->firstOrFail();

        // 4. Substitute submits roster -> End early warns and defaults restore_original_grade_owner = false so submission is NOT silently invalidated
        $submittedBySub = app(SubmitGradeRoster::class)->execute($roster->fresh(), $substitute);
        $this->assertSame(GradeRoster::StateSubmitted, $submittedBySub->state);

        Livewire::test(TermTimetable::class, ['termId' => $term->id, 'timetableState' => 'official'])
            ->assertOk()
            ->mountAction('endFacultySubstitution', arguments: ['substitutionId' => $secondDelegatedSub->id])
            ->assertMountedActionModalSee('Submitted grade roster warning')
            ->assertActionDataSet(['restore_original_grade_owner' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $secondDelegatedSub->refresh();
        $this->assertSame(FacultySubstitution::StatusEnded, $secondDelegatedSub->status);
        $roster->refresh();
        $this->assertSame(GradeRoster::StateSubmitted, $roster->state);
        $this->assertSame($substitute->id, (int) $roster->faculty_user_id);

        // 5. Replacing a delegated substitute with another delegated substitute transfers sole ownership cleanly
        /** @var FacultySubstitution $thirdSub */
        $thirdSub = app(ManageFacultySubstitution::class)->createBatch($version, $registrar, $original->id, $starts, $ends, 'Follow-up absence', [
            ['section_id' => $section->id, 'substitute_faculty_user_id' => $substitute->id],
        ], accessMode: FacultySubstitution::AccessModeDelegateGrades)->first();

        $replacedDelegated = app(ManageFacultySubstitution::class)->replace(
            substitution: $thirdSub,
            version: $version,
            actor: $registrar,
            newSubstituteFacultyId: $replacementSub->id,
            reason: 'Reassigned to replacement substitute',
            accessMode: FacultySubstitution::AccessModeDelegateGrades,
        );

        $this->assertSame(FacultySubstitution::AccessModeDelegateGrades, $replacedDelegated->access_mode);
        $this->assertTrue($replacedDelegated->delegated_grade_encoding);
        $this->assertSame(1, ClassOfferingTeachingAssignment::query()
            ->where('section_id', $section->id)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->count());
        $this->assertDatabaseHas('class_offering_teaching_assignments', [
            'section_id' => $section->id,
            'faculty_user_id' => $replacementSub->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
        ]);
    }

    /**
     * @return array{0: GradeRoster, 1: GradeRosterRow}
     */
    private function attachEnrolledGradeRoster(Section $section, Term $term, User $designatedFaculty, User $registrar): array
    {
        $package = TermCalendarPackage::query()->findOrFail($section->term_calendar_package_id);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => now('Asia/Manila')->subDay()->toDateString(),
            'closes_on' => now('Asia/Manila')->addDays(10)->toDateString(),
            'cutoff_at' => null,
        ]);

        $student = StudentProfile::factory()->create();
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'officially_enrolled_at' => now(),
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $section->term_offering_id,
            'section_id' => $section->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => 3,
            'added_at' => now(),
        ]);

        app(ManageTeachingAssignment::class)->designate($section, $designatedFaculty, $registrar, 'Published timetable v1');
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
        $row = $roster->rows()->where('is_current_membership', true)->sole();

        return [$roster, $row];
    }

    private function namedFaculty(string $firstName, ?string $middleName, string $lastName): User
    {
        $role = Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $user = User::factory()->create([
            ...User::staffNamePayload($firstName, $middleName, $lastName),
            'status' => User::StatusActive,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  list<array{day: int, start: string, end: string}>  $meetings
     * @return array{0: Course, 1: Section}
     */
    private function createAdditionalPublishedSection(
        Term $term,
        Section $baseSection,
        ScheduleGenerationRun $run,
        PublishedTimetableVersion $version,
        Room $room,
        User $faculty,
        string $courseCode,
        float $creditUnits,
        array $meetings,
    ): array {
        $course = Course::factory()->create(['code' => $courseCode.'-'.fake()->unique()->numerify('###')]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'credit_units' => $creditUnits,
            'state' => CourseSpecification::StateActive,
        ]);
        $component = CourseComponent::factory()->for($spec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.0,
            'meeting_pattern' => count($meetings).'x90',
            'room_type_default' => Room::TypeLectureRoom,
        ]);
        $cv = $baseSection->termOffering->curriculumEntry->curriculumVersion;
        $entry = CurriculumEntry::factory()->for($cv, 'curriculumVersion')->for($spec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $baseSection->term_calendar_package_id,
            'course_specification_id' => $spec->id,
            'capacity' => 40,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'confirmed_at' => now(),
            'state' => Section::StateOpen,
        ]);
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
        FacultyQualification::factory()->create([
            'faculty_user_id' => $faculty->id,
            'course_id' => $course->id,
            'is_active' => true,
        ]);

        foreach (array_values($meetings) as $index => $slot) {
            SectionMeeting::query()->create([
                'schedule_run_id' => $run->id,
                'published_timetable_version_id' => $version->id,
                'scheduling_demand_id' => $demand->id,
                'meeting_sequence' => $index + 1,
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'day_of_week' => $slot['day'],
                'starts_at' => $slot['start'],
                'ends_at' => $slot['end'],
                'modality' => TermOffering::ModalityFaceToFace,
                'state' => SectionMeeting::StateActive,
                'published_at' => now(),
            ]);

            PublishedTimetableMeeting::query()->create([
                'published_timetable_version_id' => $version->id,
                'section_id' => $section->id,
                'scheduling_demand_id' => $demand->id,
                'meeting_sequence' => $index + 1,
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'day_of_week' => $slot['day'],
                'starts_at' => $slot['start'],
                'ends_at' => $slot['end'],
                'modality' => TermOffering::ModalityFaceToFace,
                'location_label' => $room->code,
            ]);
        }

        return [$course, $section];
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
