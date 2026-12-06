<?php

namespace Tests\Feature\Scheduling;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Scheduling\BuildOfficialScheduleOutput;
use App\Actions\Scheduling\GenerateSchedulingDemand;
use App\Actions\Scheduling\OfficialTimetableImpactGuard;
use App\Actions\Scheduling\PublishedScheduleRevisionService;
use App\Actions\Scheduling\ReadyTermPlanningProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Actions\Scheduling\SchedulePublishService;
use App\Filament\Pages\MyAvailability;
use App\Filament\Pages\TermCalendar;
use App\Filament\Resources\ScheduleGenerationRuns\Schemas\PublishedScheduleRevisionForm;
use App\Models\CalendarEvent;
use App\Models\CandidateScheduleRow;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultyTermLoadOverride;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\RoomFeature;
use App\Models\ScheduleGenerationRun;
use App\Models\ScheduleRevisionEvent;
use App\Models\SchedulingCommitment;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TimetableRevision;
use App\Models\User;
use App\Policies\RoomPolicy;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SchedulingInvariantsAndRevisionSafetyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('test_tala_db', DB::connection()->getDatabaseName());

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([
            User::StaffRoleRegistrar,
            User::StaffRoleFaculty,
            User::StaffRoleAccounting,
            User::StaffRoleAcademicHead,
        ] as $role) {
            if (! Role::query()->where('name', $role)->where('guard_name', 'web')->exists()) {
                Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            }
        }
    }

    public function test_schedule_publish_preserves_registrar_pin_commitments_atomically_and_notifies_accounting(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $fixture = $this->createSchedulableClassFixture($registrar, [$faculty], 'PIN-101');
        $term = $fixture['term'];
        $room = $fixture['room'];
        $demand = $fixture['demand'];
        $section = $fixture['section'];

        $pin = SchedulingCommitment::query()->create([
            'term_id' => $term->id,
            'section_id' => $section->id,
            'faculty_user_id' => $faculty->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '10:00:00',
            'authority_reference' => 'REGISTRAR-PIN',
            'reason' => 'Locked morning lecture block',
            'recorded_by' => $registrar->id,
        ]);
        $originalId = $pin->id;
        $originalCreatedAt = $pin->created_at?->toDateTimeString();

        $run = $this->createAcceptedCandidateRun($term, $registrar, [
            [
                'demand' => $demand,
                'faculty' => $faculty,
                'room' => $room,
                'day' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
            ],
        ]);

        $publishedRun = app(SchedulePublishService::class)->publish(
            $run,
            $registrar,
            'Official semester release',
            'REG-PUB-PIN-1',
        );

        $pinAfter = SchedulingCommitment::query()->findOrFail($originalId);
        $this->assertSame($originalId, $pinAfter->id);
        $this->assertSame($originalCreatedAt, $pinAfter->created_at?->toDateTimeString());
        $this->assertSame('REGISTRAR-PIN', $pinAfter->authority_reference);

        $version = $publishedRun->timetableVersions()->latest('version')->firstOrFail();
        $this->assertSame(PublishedTimetableVersion::StatePublished, $version->state);
        $this->assertSame(1, $version->meetings()->count());

        $accountingNotification = $accounting->notifications()->latest('created_at')->first();
        $this->assertNotNull($accountingNotification);
        $this->assertStringContainsString('timetable published', mb_strtolower((string) ($accountingNotification->data['title'] ?? '')));
    }

    public function test_temporary_substitute_preserves_designated_teacher_with_and_without_co_faculty_and_across_followup_revisions(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $facultyA = $this->staff(User::StaffRoleFaculty);
        $facultyB = $this->staff(User::StaffRoleFaculty);
        $facultyC = $this->staff(User::StaffRoleFaculty);

        $fixture = $this->createSchedulableClassFixture($registrar, [$facultyA, $facultyB, $facultyC], 'SUB-201');
        $term = $fixture['term'];
        $section = $fixture['section'];
        $offering = $fixture['offering'];
        $room = $fixture['room'];
        $demand = $fixture['demand'];

        $run = $this->createAcceptedCandidateRun($term, $registrar, [
            [
                'demand' => $demand,
                'faculty' => $facultyA,
                'room' => $room,
                'day' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
            ],
        ]);
        $publishedRun = app(SchedulePublishService::class)->publish($run, $registrar, 'Initial release', 'PUB-SUB-1');

        $designatedV1 = ClassOfferingTeachingAssignment::query()
            ->where('term_offering_id', $offering->id)
            ->where('section_id', $section->id)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->sole();
        $this->assertSame($facultyA->id, (int) $designatedV1->faculty_user_id);

        $revisionService = app(PublishedScheduleRevisionService::class);
        $meetingV1 = SectionMeeting::query()
            ->where('schedule_run_id', $publishedRun->id)
            ->where('state', SectionMeeting::StateActive)
            ->sole();

        // 1. Temporary substitute WITHOUT co-faculty keeps facultyA as Designated and adds no Co-Faculty.
        $revisionService->revise(
            $publishedRun,
            $registrar,
            ScheduleRevisionEvent::ChangeFacultyReassignment,
            [[
                'section_meeting_id' => $meetingV1->id,
                'faculty_user_id' => $facultyB->id,
            ]],
            'Medical leave substitute without co-faculty',
            'SUB-MEMO-1',
            PublishedScheduleRevisionForm::ScopeTemporarySubstitute,
            addCoFaculty: false,
        );

        $versionV2 = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();
        $runV2 = $versionV2->scheduleRun()->firstOrFail();
        $this->assertContains($section->id, $versionV2->impact_summary['temporary_substitute_section_ids'] ?? []);

        $activeAssignmentsAfterSub = ClassOfferingTeachingAssignment::query()
            ->where('term_offering_id', $offering->id)
            ->where('section_id', $section->id)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->get();
        $this->assertSame($facultyA->id, (int) $activeAssignmentsAfterSub->firstWhere('role', ClassOfferingTeachingAssignment::RoleDesignated)?->faculty_user_id);
        $this->assertCount(0, $activeAssignmentsAfterSub->where('role', ClassOfferingTeachingAssignment::RoleCoFaculty));

        // 2. Follow-up time revision on the temporarily substituted section STILL preserves facultyA as Designated.
        $meetingV2 = SectionMeeting::query()
            ->where('schedule_run_id', $runV2->id)
            ->where('state', SectionMeeting::StateActive)
            ->sole();
        $revisionService->revise(
            $runV2,
            $registrar,
            ScheduleRevisionEvent::ChangeTime,
            [[
                'section_meeting_id' => $meetingV2->id,
                'day_of_week' => 1,
                'starts_at' => '10:00:00',
                'ends_at' => '12:00:00',
            ]],
            'Room conflict adjustment while on temporary sub',
            'TIME-MEMO-1',
        );

        $activeDesignatedAfterTime = ClassOfferingTeachingAssignment::query()
            ->where('term_offering_id', $offering->id)
            ->where('section_id', $section->id)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->sole();
        $this->assertSame($facultyA->id, (int) $activeDesignatedAfterTime->faculty_user_id);

        // 3. Temporary substitute WITH add_co_faculty preserves facultyA as Designated AND adds facultyC as Co-Faculty.
        $versionV3 = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();
        $runV3 = $versionV3->scheduleRun()->firstOrFail();
        $meetingV3 = SectionMeeting::query()
            ->where('schedule_run_id', $runV3->id)
            ->where('state', SectionMeeting::StateActive)
            ->sole();
        $revisionService->revise(
            $runV3,
            $registrar,
            ScheduleRevisionEvent::ChangeFacultyReassignment,
            [[
                'section_meeting_id' => $meetingV3->id,
                'faculty_user_id' => $facultyC->id,
            ]],
            'Temporary sub with co-faculty grading access',
            'SUB-MEMO-2',
            PublishedScheduleRevisionForm::ScopeTemporarySubstitute,
            addCoFaculty: true,
        );

        $activeAssignmentsWithCo = ClassOfferingTeachingAssignment::query()
            ->where('term_offering_id', $offering->id)
            ->where('section_id', $section->id)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->get();
        $this->assertSame($facultyA->id, (int) $activeAssignmentsWithCo->firstWhere('role', ClassOfferingTeachingAssignment::RoleDesignated)?->faculty_user_id);
        $this->assertSame([$facultyC->id], $activeAssignmentsWithCo->where('role', ClassOfferingTeachingAssignment::RoleCoFaculty)->pluck('faculty_user_id')->map(fn ($id): int => (int) $id)->values()->all());

        // 4. Permanent takeover updates Designated to facultyB cleanly and clears temporary substitute flag.
        $versionV4 = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();
        $runV4 = $versionV4->scheduleRun()->firstOrFail();
        $meetingV4 = SectionMeeting::query()
            ->where('schedule_run_id', $runV4->id)
            ->where('state', SectionMeeting::StateActive)
            ->sole();
        $revisionService->revise(
            $runV4,
            $registrar,
            ScheduleRevisionEvent::ChangeFacultyReassignment,
            [[
                'section_meeting_id' => $meetingV4->id,
                'faculty_user_id' => $facultyB->id,
            ]],
            'Permanent faculty takeover',
            'TAKEOVER-1',
            PublishedScheduleRevisionForm::ScopePermanentTakeover,
        );

        $designatedAfterTakeover = ClassOfferingTeachingAssignment::query()
            ->where('term_offering_id', $offering->id)
            ->where('section_id', $section->id)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->sole();
        $this->assertSame($facultyB->id, (int) $designatedAfterTakeover->faculty_user_id);

        $versionV5 = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->firstOrFail();
        $this->assertNotContains($section->id, $versionV5->impact_summary['temporary_substitute_section_ids'] ?? []);
    }

    public function test_publish_draft_revision_normalizes_hi_times_expands_availability_and_records_accurate_change_type_and_meeting_ids(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $fixture = $this->createSchedulableClassFixture($registrar, [$faculty], 'DRF-301', [
            ['day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '10:00'],
            ['day_of_week' => 2, 'start_time' => '08:00', 'end_time' => '10:00'],
        ], componentCount: 2);
        $term = $fixture['term'];
        $roomA = $fixture['room'];
        $roomB = Room::factory()->create([
            'code' => 'RM-DRF-B',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 50,
            'is_active' => true,
        ]);
        $demands = $fixture['demands'];

        $run = $this->createAcceptedCandidateRun($term, $registrar, [
            [
                'demand' => $demands[0],
                'faculty' => $faculty,
                'room' => $roomA,
                'day' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
            ],
            [
                'demand' => $demands[1],
                'faculty' => $faculty,
                'room' => $roomA,
                'day' => 2,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
                'sequence' => 1,
            ],
        ]);
        $publishedRun = app(SchedulePublishService::class)->publish($run, $registrar, 'Draft revision baseline', 'PUB-DRF-1');
        $versionV1 = $publishedRun->timetableVersions()->latest('version')->with('meetings')->firstOrFail();

        $pubMeeting1 = $versionV1->meetings->firstWhere('day_of_week', 1);
        $pubMeeting2 = $versionV1->meetings->firstWhere('day_of_week', 2);
        $this->assertInstanceOf(PublishedTimetableMeeting::class, $pubMeeting1);
        $this->assertInstanceOf(PublishedTimetableMeeting::class, $pubMeeting2);

        // Mixed draft: meeting 1 shifts time using 'H:i' format + expand_availability; meeting 2 changes room only.
        $draftChanges = [
            $pubMeeting1->id => [
                'day_of_week' => 1,
                'starts_at' => '10:00',
                'ends_at' => '12:00',
                'expand_availability' => true,
            ],
            $pubMeeting2->id => [
                'room_id' => $roomB->id,
            ],
        ];
        $normalizedDraftChanges = [];
        foreach ($draftChanges as $meetingId => $change) {
            $normalizedDraftChanges[(int) $meetingId] = collect($change)->sortKeys()->all();
        }
        ksort($normalizedDraftChanges);

        $draftRevision = TimetableRevision::query()->create([
            'term_id' => $term->id,
            'source_version_id' => $versionV1->id,
            'state' => TimetableRevision::StateDraft,
            'change_type' => 'TargetedRevision',
            'changes_snapshot' => $normalizedDraftChanges,
            'impact_snapshot' => [
                'changed_section_ids' => [$fixture['section']->id],
                'affected_registration_case_ids' => [],
                'affected_count' => 0,
                'has_time_change' => true,
            ],
            'content_hash' => hash('sha256', json_encode([
                'source_version_id' => (int) $versionV1->id,
                'changes' => $normalizedDraftChanges,
            ], JSON_THROW_ON_ERROR)),
            'authority_reference' => 'DRF-AUTH-1',
            'reason' => 'Shift lecture slot and move second meeting room',
            'prepared_by' => $registrar->id,
            'prepared_at' => now(),
        ]);

        $events = app(PublishedScheduleRevisionService::class)->publishDraftRevision($publishedRun, $draftRevision, $registrar);
        $this->assertCount(2, $events);

        $eventForM1 = $events->firstWhere('new_snapshot_json.starts_at', '10:00:00');
        $eventForM2 = $events->firstWhere('new_snapshot_json.room_id', $roomB->id);
        $this->assertNotNull($eventForM1);
        $this->assertNotNull($eventForM2);
        $this->assertSame(ScheduleRevisionEvent::ChangeTime, $eventForM1->change_type);
        $this->assertSame(ScheduleRevisionEvent::ChangeRoom, $eventForM2->change_type);

        // Teacher availability was monotonically expanded without leaking metadata into successor meetings.
        $latestDeclaration = FacultyAvailabilityDeclaration::query()
            ->where('term_id', $term->id)
            ->where('faculty_user_id', $faculty->id)
            ->latest('version')
            ->firstOrFail();
        $this->assertTrue(collect($latestDeclaration->normalizedTeachingWindows())->contains(
            fn (array $window): bool => (int) $window['day_of_week'] === 1
                && $window['start_time'] <= '10:00'
                && $window['end_time'] >= '12:00',
        ));

        // Activity log section_meeting_ids matches successor SectionMeeting IDs.
        $activity = Activity::query()
            ->where('subject_type', ScheduleGenerationRun::class)
            ->where('subject_id', $publishedRun->id)
            ->where('event', 'published_schedule_revised')
            ->latest('id')
            ->firstOrFail();
        $expectedSuccessorIds = $events->pluck('section_meeting_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $loggedIds = collect($activity->properties['section_meeting_ids'] ?? [])->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $this->assertSame($expectedSuccessorIds, $loggedIds);

        // PublishedTimetableVersion meetings reflect the normalized H:i:s times without unstripped metadata errors.
        $versionV2 = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->with('meetings')
            ->firstOrFail();
        $updatedM1 = $versionV2->meetings->firstWhere('day_of_week', 1);
        $this->assertSame('10:00:00', substr((string) $updatedM1?->starts_at, 0, 8));
        $this->assertSame('12:00:00', substr((string) $updatedM1?->ends_at, 0, 8));
    }

    public function test_official_timetable_impact_guard_enforces_room_faculty_term_rules_and_aligns_policy_and_faculty_schedule(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $fixture = $this->createSchedulableClassFixture($registrar, [$faculty], 'GRD-401', requiredRoomFeatures: ['PROJECTOR'], roomType: Room::TypeLaboratory, capacity: 35);
        $term = $fixture['term'];
        $room = $fixture['room'];
        $course = $fixture['course'];
        $demand = $fixture['demand'];

        RoomFeature::factory()->for($room, 'room')->create([
            'feature_key' => 'PROJECTOR',
        ]);
        RoomFeature::factory()->for($room, 'room')->create([
            'feature_key' => 'EXTRA_WHITEBOARD',
        ]);

        $run = $this->createAcceptedCandidateRun($term, $registrar, [
            [
                'demand' => $demand,
                'faculty' => $faculty,
                'room' => $room,
                'day' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
            ],
        ]);
        $publishedRun = app(SchedulePublishService::class)->publish($run, $registrar, 'Guard test baseline', 'PUB-GRD-1');

        $guard = app(OfficialTimetableImpactGuard::class);
        $this->assertTrue($guard->roomHasActiveOfficialMeetings($room->id));
        $this->assertTrue($guard->roomHasActiveOfficialMeetings($room->id, $term->id));
        $this->assertSame(1, OfficialTimetableImpactGuard::officialMeetingsQuery($term->id)->where('room_id', $room->id)->count());

        // Deactivate + wrong type + under capacity + missing required projector -> 4 errors.
        $allErrors = $guard->validateRoomChange(
            $room,
            Room::TypeLectureRoom,
            10,
            ['EXTRA_WHITEBOARD'],
            false,
        );
        $this->assertCount(4, $allErrors);

        // Removing only unrequired extra feature while keeping projector, lab type, >= 30 seats, and active -> 0 errors.
        $validEditErrors = $guard->validateRoomChange(
            $room,
            Room::TypeLaboratory,
            30,
            ['PROJECTOR'],
            true,
        );
        $this->assertSame([], $validEditErrors);

        // RoomPolicy denies deactivate and deleteUnusedRoom when active official meetings exist.
        $policy = app(RoomPolicy::class);
        $this->assertFalse($policy->deactivate($registrar, $room));
        $this->assertFalse($policy->deleteUnusedRoom($registrar, $room));

        // Faculty qualification removal blocked while teaching in official meetings.
        $qualError = $guard->facultyQualificationRemovalError($faculty->id, $course->id);
        $this->assertNotNull($qualError);
        $this->assertStringContainsString($course->code, $qualError);

        // Term default_max_units reduction blocked below official 3-unit load without override, allowed when override exists or cap >= 3.
        $termError = $guard->termDefaultMaxUnitsReductionError($term, 2.0);
        $this->assertNotNull($termError);
        $this->assertNull($guard->termDefaultMaxUnitsReductionError($term, 3.0));

        FacultyTermLoadOverride::query()->create([
            'term_id' => $term->id,
            'faculty_user_id' => $faculty->id,
            'default_max_units_snapshot' => 24.0,
            'approved_overload_units' => 3.0,
            'authority' => 'DEAN-GRD-1',
            'reason' => 'Approved overload',
            'is_active' => true,
        ]);
        $this->assertNull($guard->termDefaultMaxUnitsReductionError($term, 2.0));

        // BuildOfficialScheduleOutput::forFaculty reads from PublishedTimetableMeeting snapshot (not stale SectionMeeting mutation).
        $sectionMeeting = SectionMeeting::query()->where('schedule_run_id', $publishedRun->id)->firstOrFail();
        $altRoom = Room::factory()->create(['code' => 'RM-MUTATED-NO-PUB', 'room_type' => Room::TypeLaboratory, 'capacity' => 40, 'is_active' => true]);
        $sectionMeeting->forceFill(['room_id' => $altRoom->id])->saveQuietly();

        $output = app(BuildOfficialScheduleOutput::class)->forFaculty($faculty, Request::create('/faculty/schedule', 'GET', ['term_id' => $term->id]));
        $rowJson = json_encode($output['rows'][0] ?? [], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($room->code, $rowJson);
        $this->assertStringNotContainsString($altRoom->code, $rowJson);
    }

    public function test_ready_term_planning_projection_merges_room_intervals_flags_blocked_rooms_enforces_24_unit_fallback_validates_pinned_rooms_and_dedups_cohort_delivery_groups(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        // Term with null default_max_units tests 24.0 fallback; 1 day open 08:00-12:00 (240 mins).
        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'default_max_units' => null,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
        ]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '12:00:00',
            'breaks' => [],
        ]);

        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            term: $term,
            faculty: $faculty,
            actor: $faculty,
            availabilityMode: FacultyAvailabilityDeclaration::ModeAnyApproved,
        );

        $room = Room::factory()->create([
            'code' => 'RM-PROJ-1',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        RoomFeature::factory()->for($room, 'room')->create(['feature_key' => 'dedicated_sim_lab']);

        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $cohort = TermCohort::factory()->for($term)->for($program)->for($curriculum)->create();

        // Single 3-unit class needing 60 min/week with 2 active SectionDeliveryGroups (split section).
        $course = Course::factory()->create(['code' => 'PRJ-101', 'state' => Course::StateActive]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'credit_units' => 3,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $component = CourseComponent::factory()->for($spec)->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.00,
            'meeting_pattern' => '1x180',
            'room_type_default' => Room::TypeLectureRoom,
            'required_room_feature_keys' => ['dedicated_sim_lab'],
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
        ]);
        $section->cohorts()->attach($cohort->id, ['expected_count' => 30]);
        $groupA = SectionDeliveryGroup::factory()->for($section)->create(['name' => 'G1', 'expected_count' => 15, 'modality' => TermOffering::ModalityFaceToFace, 'state' => SectionDeliveryGroup::StateReady]);
        $groupB = SectionDeliveryGroup::factory()->for($section)->create(['name' => 'G2', 'expected_count' => 15, 'modality' => TermOffering::ModalityFaceToFace, 'state' => SectionDeliveryGroup::StateReady]);
        SchedulingDemand::factory()->for($offering)->for($component)->for($groupA)->create(['modality' => TermOffering::ModalityFaceToFace, 'meeting_count' => 1, 'required_duration_minutes' => 60]);
        SchedulingDemand::factory()->for($offering)->for($component)->for($groupB)->create(['modality' => TermOffering::ModalityFaceToFace, 'meeting_count' => 1, 'required_duration_minutes' => 60]);

        FacultyQualification::factory()->create(['faculty_user_id' => $faculty->id, 'course_id' => $course->id, 'is_active' => true]);

        // 1. Overlapping ScopeRoom blocks: 08:00-10:30 (150m) + 09:30-11:00 (90m) = merged 180m -> 60m open left!
        //    Wait: groupA + groupB are 2 F2F demands of 60m each = 120m room-hours needed; test 1 group first or widen merged remaining!
        $groupB->update(['state' => SectionDeliveryGroup::StateClosed]);
        CalendarEvent::factory()->create([
            'term_id' => $term->id,
            'process_key' => CalendarEvent::ProcessMasterSchedule,
            'scope_type' => CalendarEvent::ScopeRoom,
            'room_id' => $room->id,
            'event_type' => CalendarEvent::TypeUnavailable,
            'state' => CalendarEvent::StateActive,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '10:30:00',
            'blocks_scheduling' => true,
        ]);
        CalendarEvent::factory()->create([
            'term_id' => $term->id,
            'process_key' => CalendarEvent::ProcessMasterSchedule,
            'scope_type' => CalendarEvent::ScopeRoom,
            'room_id' => $room->id,
            'event_type' => CalendarEvent::TypeUnavailable,
            'state' => CalendarEvent::StateActive,
            'day_of_week' => 1,
            'starts_at' => '09:30:00',
            'ends_at' => '11:00:00',
            'blocks_scheduling' => true,
        ]);

        $projectionPartial = app(ReadyTermPlanningProjection::class)->forTerm($term);
        $codesPartial = array_column($projectionPartial['blockers'], 'code');
        $this->assertNotContains('room_hours_exceeded', $codesPartial, 'Overlapping ScopeRoom intervals must be merged rather than double-subtracted.');
        $this->assertNotContains('rooms_unsuitable', $codesPartial);

        // 2. Cohort delivery group dedup: restore groupB with 180m demand (on 240m calendar without room block) -> 180m <= 240m (whereas 2*180=360m > 240m!).
        CalendarEvent::query()->where('term_id', $term->id)->delete();
        $groupB->update(['state' => SectionDeliveryGroup::StateReady]);
        SchedulingDemand::query()->where('section_delivery_group_id', $groupA->id)->update(['required_duration_minutes' => 180]);
        SchedulingDemand::query()->where('section_delivery_group_id', $groupB->id)->update(['required_duration_minutes' => 180]);

        $room2 = Room::factory()->create(['code' => 'RM-PROJ-2', 'room_type' => Room::TypeLectureRoom, 'capacity' => 40, 'is_active' => true]);
        RoomFeature::factory()->for($room2, 'room')->create(['feature_key' => 'dedicated_sim_lab']);
        $projectionDedup = app(ReadyTermPlanningProjection::class)->forTerm($term);
        $this->assertNotContains('section_weekly_hours_exceeded', array_column($projectionDedup['blockers'], 'code'));

        // 3. Pinned wrong-type/under-capacity/inactive room triggers pinned_slot_conflict.
        $badRoom = Room::factory()->create(['code' => 'RM-BAD-LAB', 'room_type' => Room::TypeLaboratory, 'capacity' => 5, 'is_active' => false]);
        SchedulingCommitment::query()->create([
            'term_id' => $term->id,
            'section_id' => $section->id,
            'faculty_user_id' => $faculty->id,
            'room_id' => $badRoom->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:00:00',
            'authority_reference' => 'PIN-ROOM-CHK',
            'reason' => 'Pin room suitability test',
            'recorded_by' => $registrar->id,
        ]);
        $projectionBadPin = app(ReadyTermPlanningProjection::class)->forTerm($term);
        $this->assertContains('pinned_slot_conflict', array_column($projectionBadPin['blockers'], 'code'));
        SchedulingCommitment::query()->where('term_id', $term->id)->delete();

        // 4. 100%-blocked active rooms trigger rooms_unsuitable (only $room and $room2 carry dedicated_sim_lab).
        foreach ([$room, $room2] as $r) {
            CalendarEvent::factory()->create([
                'term_id' => $term->id,
                'process_key' => CalendarEvent::ProcessMasterSchedule,
                'scope_type' => CalendarEvent::ScopeRoom,
                'room_id' => $r->id,
                'event_type' => CalendarEvent::TypeUnavailable,
                'state' => CalendarEvent::StateActive,
                'day_of_week' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '12:00:00',
                'blocks_scheduling' => true,
            ]);
        }
        $projectionBlockedRoom = app(ReadyTermPlanningProjection::class)->forTerm($term);
        $this->assertContains('rooms_unsuitable', array_column($projectionBlockedRoom['blockers'], 'code'));

        // 5. null term.default_max_units falls back to 24.0 and catches 27 exclusive units!
        CalendarEvent::query()->where('term_id', $term->id)->delete();
        $courseHeavy = Course::factory()->create(['code' => 'HVY-999', 'state' => Course::StateActive]);
        $specHeavy = CourseSpecification::factory()->for($courseHeavy)->create([
            'credit_units' => 27,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $compHeavy = CourseComponent::factory()->for($specHeavy)->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 1.00,
            'meeting_pattern' => '1x60',
            'room_type_default' => Room::TypeLectureRoom,
        ]);
        $entryHeavy = CurriculumEntry::factory()->for($curriculum)->for($specHeavy, 'courseSpecification')->create();
        $offHeavy = TermOffering::factory()->for($term)->for($entryHeavy, 'curriculumEntry')->create(['modality' => TermOffering::ModalityFaceToFace, 'state' => TermOffering::StatePendingScheduling]);
        $secHeavy = Section::factory()->for($offHeavy, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $specHeavy->id,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
        ]);
        $grpHeavy = SectionDeliveryGroup::factory()->for($secHeavy)->create(['expected_count' => 10, 'modality' => TermOffering::ModalityFaceToFace, 'state' => SectionDeliveryGroup::StateReady]);
        SchedulingDemand::factory()->for($offHeavy)->for($compHeavy)->for($grpHeavy)->create(['modality' => TermOffering::ModalityFaceToFace, 'meeting_count' => 1, 'required_duration_minutes' => 60]);
        FacultyQualification::factory()->create(['faculty_user_id' => $faculty->id, 'course_id' => $courseHeavy->id, 'is_active' => true]);

        $projectionCap = app(ReadyTermPlanningProjection::class)->forTerm($term);
        $this->assertContains('faculty_unit_capacity_exceeded', array_column($projectionCap['blockers'], 'code'));
    }

    public function test_mark_active_candidates_stale_for_term_stales_unpublished_candidates_and_preserves_terminal_or_published_runs(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);

        $acceptedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'Accepted',
        ]);
        $underReviewRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'PendingReview',
        ]);
        $preservedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'Accepted',
        ]);
        $rejectedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'Rejected',
        ]);
        $publishedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'candidate_state' => 'Accepted',
        ]);

        ScheduleGenerationRun::markActiveCandidatesStaleForTerm($term->id, $preservedRun->id);

        $this->assertSame('Stale', $acceptedRun->fresh()->candidate_state);
        $this->assertSame('Stale', $underReviewRun->fresh()->candidate_state);
        $this->assertSame('Accepted', $preservedRun->fresh()->candidate_state);
        $this->assertSame('Rejected', $rejectedRun->fresh()->candidate_state);
        $this->assertSame('Accepted', $publishedRun->fresh()->candidate_state);
    }

    public function test_faculty_my_availability_allows_pre_publish_self_revision_with_reason_and_locks_post_publish(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->set('availabilityMode', FacultyAvailabilityDeclaration::ModeAnyApproved)
            ->call('saveAvailability')
            ->assertHasNoErrors();

        // Pre-publish revision requires non-blank correctionReason and succeeds when provided.
        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertSee('What changed?')
            ->assertSee('Save changes')
            ->set('availabilityMode', FacultyAvailabilityDeclaration::ModeWindows)
            ->call('toggleDay', 1)
            ->set('dayWindows.1.0', ['start_time' => '08:00', 'end_time' => '12:00'])
            ->set('correctionReason', '   ')
            ->call('saveAvailability')
            ->assertHasErrors(['correctionReason'])
            ->set('correctionReason', '  Updated research office hours  ')
            ->call('saveAvailability')
            ->assertHasNoErrors();

        $latest = FacultyAvailabilityDeclaration::query()
            ->where('term_id', $term->id)
            ->where('faculty_user_id', $faculty->id)
            ->latest('version')
            ->firstOrFail();
        $this->assertSame(2, $latest->version);
        $this->assertSame('Updated research office hours', $latest->correction_reason);

        // Post-publish locks self-edits with HTTP 409.
        $publishedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);
        PublishedTimetableVersion::factory()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $publishedRun->id,
            'state' => PublishedTimetableVersion::StatePublished,
            'published_by' => $registrar->id,
        ]);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertSee('The official timetable is published, so the Registrar makes any change. Tell them what you need here.')
            ->assertDontSee('What changed?')
            ->call('saveAvailability')
            ->assertNotified('Your availability was not saved');
    }

    public function test_generate_scheduling_demand_updates_obsolete_demands_with_candidate_rows_even_when_offerings_cancelled(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $fixture = $this->createSchedulableClassFixture($registrar, [$faculty], 'OBS-501');
        $term = $fixture['term'];
        $room = $fixture['room'];
        $offering = $fixture['offering'];
        $demand = $fixture['demand'];

        $this->createAcceptedCandidateRun($term, $registrar, [
            [
                'demand' => $demand,
                'faculty' => $faculty,
                'room' => $room,
                'day' => 1,
                'starts_at' => '08:00:00',
                'ends_at' => '10:00:00',
            ],
        ]);

        // Cancel the sole offering in the term so offeringsForTerm() is empty, yet CandidateScheduleRow retains the demand.
        $offering->update(['state' => TermOffering::StateCancelled]);
        app(GenerateSchedulingDemand::class)->forTerm($registrar, $term);

        $refreshedDemand = $demand->fresh();
        $this->assertNotNull($refreshedDemand);
        $this->assertSame(SchedulingDemand::ValidationActionRequired, $refreshedDemand->validation_state);
        $this->assertContains('obsolete_scheduling_demand', array_column($refreshedDemand->readiness_findings ?? [], 'key'));
    }

    public function test_term_calendar_save_and_activate_enforces_concurrency_token_on_active_package_edits(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $v1 = TermCalendarPackage::factory()->for($term)->create([
            'version' => 1,
            'state' => TermCalendarPackage::StateActive,
            'administrative_starts_on' => $term->starts_on->toDateString(),
            'administrative_ends_on' => $term->ends_on->toDateString(),
            'classes_start_on' => $term->starts_on->addWeek()->toDateString(),
            'classes_end_on' => $term->ends_on->subWeek()->toDateString(),
        ]);
        $v1->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        $staleModal = Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id])
            ->mountAction('saveAndActivateCalendar');

        $v2 = TermCalendarPackage::factory()->for($term)->create([
            'version' => 2,
            'state' => TermCalendarPackage::StateDraft,
            'administrative_starts_on' => $term->starts_on->toDateString(),
            'administrative_ends_on' => $term->ends_on->toDateString(),
            'classes_start_on' => $term->starts_on->addWeek()->toDateString(),
            'classes_end_on' => $term->ends_on->subWeek()->toDateString(),
        ]);
        $v2->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);
        $freshV2 = $v2->fresh(['windows', 'teachingGridRows', 'datedExceptions']);
        app(ActivateTermCalendarPackage::class)->execute($freshV2, $registrar, $freshV2->concurrencyToken());

        $staleModal
            ->callMountedAction()
            ->assertHasErrors(['classes_start_on']);

        $this->assertSame(
            $freshV2->id,
            TermCalendarPackage::query()
                ->where('term_id', $term->id)
                ->where('state', TermCalendarPackage::StateActive)
                ->value('id'),
        );
    }

    /**
     * @param  list<User>  $facultyList
     * @param  list<array{day_of_week:int,start_time:string,end_time:string}>|null  $windows
     * @param  list<string>  $requiredRoomFeatures
     * @return array{
     *     term: Term,
     *     package: TermCalendarPackage,
     *     room: Room,
     *     course: Course,
     *     specification: CourseSpecification,
     *     offering: TermOffering,
     *     section: Section,
     *     demand: SchedulingDemand,
     *     demands: list<SchedulingDemand>
     * }
     */
    private function createSchedulableClassFixture(
        User $registrar,
        array $facultyList,
        string $courseCode,
        ?array $windows = null,
        int $componentCount = 1,
        array $requiredRoomFeatures = [],
        string $roomType = Room::TypeLectureRoom,
        int $capacity = 40,
    ): array {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);

        foreach ([1, 2, 3, 4, 5] as $day) {
            $package->teachingGridRows()->create([
                'day_of_week' => $day,
                'starts_at' => '07:00:00',
                'ends_at' => '18:00:00',
                'breaks' => [],
            ]);
        }

        $room = Room::factory()->create([
            'code' => 'RM-'.Str::upper(Str::random(5)),
            'room_type' => $roomType,
            'capacity' => $capacity,
            'is_active' => true,
        ]);

        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $cohort = TermCohort::factory()->for($term)->for($program)->for($curriculum)->create();

        $course = Course::factory()->create(['code' => $courseCode, 'state' => Course::StateActive]);
        $specification = CourseSpecification::factory()->for($course)->create([
            'credit_units' => 3.0,
            'scheduling_treatment' => CourseSpecification::SchedulingRecurring,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($specification, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $specification->id,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
        ]);
        $section->cohorts()->attach($cohort->id, ['expected_count' => 30]);
        $group = SectionDeliveryGroup::factory()->for($section)->create([
            'expected_count' => 30,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        $demands = [];
        for ($i = 1; $i <= $componentCount; $i++) {
            $component = CourseComponent::factory()->for($specification)->create([
                'component_type' => $i === 1 ? CourseComponent::TypeLecture : CourseComponent::TypeLaboratory,
                'weekly_contact_hours' => 2.00,
                'meeting_pattern' => '1x120',
                'room_type_default' => $roomType,
                'required_room_feature_keys' => $requiredRoomFeatures,
                'sequence' => $i,
            ]);
            $demands[] = SchedulingDemand::factory()
                ->for($offering)
                ->for($component)
                ->for($group)
                ->create([
                    'modality' => TermOffering::ModalityFaceToFace,
                    'meeting_count' => 1,
                    'required_duration_minutes' => 120,
                    'validation_state' => SchedulingDemand::ValidationReadyForReview,
                ]);
        }

        foreach ($facultyList as $teacher) {
            FacultyQualification::factory()->create([
                'faculty_user_id' => $teacher->id,
                'course_id' => $course->id,
                'is_active' => true,
            ]);
            app(RecordFacultyAvailabilityDeclaration::class)->execute(
                term: $term,
                faculty: $teacher,
                actor: $teacher,
                availabilityMode: $windows === null
                    ? FacultyAvailabilityDeclaration::ModeAnyApproved
                    : FacultyAvailabilityDeclaration::ModeWindows,
                teachingWindows: $windows ?? [],
            );
        }

        return [
            'term' => $term,
            'package' => $package,
            'room' => $room,
            'course' => $course,
            'specification' => $specification,
            'offering' => $offering,
            'section' => $section,
            'demand' => $demands[0],
            'demands' => $demands,
        ];
    }

    /**
     * @param  list<array{demand:SchedulingDemand,faculty:User,room:Room,day:int,starts_at:string,ends_at:string,sequence?:int}>  $rows
     */
    private function createAcceptedCandidateRun(Term $term, User $registrar, array $rows): ScheduleGenerationRun
    {
        $run = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'Accepted',
            'requested_by' => $registrar->id,
            'contract_version' => ScheduleGenerationRun::ContractVersion,
        ]);

        foreach ($rows as $row) {
            CandidateScheduleRow::query()->create([
                'schedule_run_id' => $run->id,
                'scheduling_demand_id' => $row['demand']->id,
                'meeting_sequence' => $row['sequence'] ?? 1,
                'faculty_user_id' => $row['faculty']->id,
                'room_id' => $row['room']->id,
                'day_of_week' => $row['day'],
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'],
                'time_block_key' => 'D'.$row['day'].'-'.str_replace(':', '', substr($row['starts_at'], 0, 5)),
                'status' => CandidateScheduleRow::StatusOk,
                'scores' => [],
                'warnings' => [],
                'violations' => [],
            ]);
        }

        return $run;
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }
}
