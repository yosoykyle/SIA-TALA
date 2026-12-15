<?php

namespace Tests\Feature\Scheduling;

use App\Actions\Scheduling\ScheduleSolverSnapshotService;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermTimetable;
use App\Models\AcademicYear;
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
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use App\Support\TimetablePresentation;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TermTimetableRedesignAndFiltersTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(config('database.test_database'), DB::connection()->getDatabaseName());

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function section_pivot_is_default_auto_selects_first_section_without_gate_and_resets_filters_on_pivot_switch(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();

        $component = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id]);

        $component
            ->assertOk()
            ->assertSet('timetableView', 'section')
            ->assertSet('timetableFormat', 'week')
            ->assertSee('Draft #'.$fixture['run']->id.' · Ready to publish')
            ->assertSee('tala-stage-bar--compact', false)
            ->assertSee('tala-timetable-filterbar', false)
            ->assertSee('tala-entity-combobox', false)
            ->assertSee('tala-inspector-drawer', false)
            ->assertDontSee('tala-timetable-studio-rail', false)
            ->assertDontSee('expandTimetable')
            ->assertActionDoesNotExist('expandTimetable');

        $selectedViewFilter = $component->get('viewFilter');
        $this->assertNotNull($selectedViewFilter);
        $this->assertNotEmpty($component->viewData('viewOptions'));

        // Program/Year can narrow Section optionally, then auto-reset cleanly when switching to Teacher or Room
        $component->set('programFilter', 'BS Information Technology')
            ->call('showTimetableView', 'faculty')
            ->assertSet('timetableView', 'faculty')
            ->assertSet('programFilter', null)
            ->assertSet('yearFilter', null)
            ->assertSet('viewFilter', null);

        // Switching to "All classes" defaults cleanly to List format; switching back to Section returns cleanly to Week
        $component->call('showTimetableView', 'whole')
            ->assertSet('timetableView', 'whole')
            ->assertSet('timetableFormat', 'list')
            ->call('showTimetableView', 'section')
            ->assertSet('timetableView', 'section')
            ->assertSet('timetableFormat', 'week');
        $this->assertNotNull($component->get('viewFilter'));
    }

    #[Test]
    public function timetable_presentation_normalizes_modality_code_and_mixed_components_only(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $rows = $fixture['run']->candidateRows()->with([
            'faculty',
            'room',
            'schedulingDemand.courseComponent.courseSpecification.course',
            'schedulingDemand.sectionDeliveryGroup.section',
            'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
        ])->get();
        $presentation = TimetablePresentation::forCandidate($fixture['run'], $rows);

        $meetings = collect($presentation['meetings']);
        $it101Meetings = $meetings->where('courseCode', 'IT 101')->values();
        $it201Meeting = $meetings->firstWhere('courseCode', 'IT 201');

        $this->assertCount(2, $it101Meetings);
        $this->assertTrue($it101Meetings->every(fn (array $m): bool => $m['hasMixedComponents'] === true));
        $this->assertSame('FACE_TO_FACE', $it101Meetings[0]['modalityCode']);
        $this->assertSame('Face-to-face', $it101Meetings[0]['modality']);

        $this->assertNotNull($it201Meeting);
        $this->assertFalse($it201Meeting['hasMixedComponents']);
        $this->assertSame('ONLINE', $it201Meeting['modalityCode']);
        $this->assertSame('Online', $it201Meeting['modality']);
    }

    #[Test]
    public function print_criteria_filters_section_directly_without_requiring_program_or_year(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $rows = $fixture['run']->candidateRows()->with([
            'faculty',
            'room',
            'schedulingDemand.courseComponent.courseSpecification.course',
            'schedulingDemand.sectionDeliveryGroup.section',
            'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
        ])->get();
        $presentation = TimetablePresentation::forCandidate($fixture['run'], $rows);
        $enriched = TermTimetable::enrichMeetingsWithScopeMetadata($presentation['meetings'], $fixture['term']->id);

        $firstSectionId = (string) $enriched[0]['sections'][0]['id'];
        $matchesFirst = array_values(array_filter(
            $enriched,
            fn (array $m): bool => TermTimetable::meetingMatchesCriteria($m, 'section', $firstSectionId, null, null, null),
        ));

        $this->assertNotEmpty($matchesFirst);
        $this->assertLessThan(count($enriched), count($matchesFirst));
    }

    #[Test]
    public function list_day_pills_follow_presentation_days_without_mutating_visible_count_and_mixed_badges_render_selectively(): void
    {
        $presentation = [
            'title' => 'Dynamic days test',
            'source' => 'Candidate #1',
            'synthetic' => false,
            'snapshotAvailable' => true,
            'days' => [
                ['number' => 1, 'label' => 'Monday', 'short' => 'Mon'],
                ['number' => 3, 'label' => 'Wednesday', 'short' => 'Wed'],
            ],
            'slots' => 2,
            'ticks' => [
                ['offset' => 0, 'label' => '8:00 AM'],
                ['offset' => 100, 'label' => '10:00 AM'],
            ],
            'gridSlots' => [],
            'blockedPeriods' => [],
            'filters' => [
                'faculty' => ['Dr. Cruz'],
                'room' => ['RM-101'],
                'class' => ['BSIT 1-A'],
                'modality' => ['Face-to-face'],
            ],
            'meetings' => [
                [
                    'id' => 'm-mixed-lec',
                    'courseCode' => 'CS 101',
                    'courseTitle' => 'Intro Computing',
                    'component' => 'Lecture',
                    'componentBadge' => 'LEC',
                    'modality' => 'Face-to-face',
                    'modalityCode' => 'FACE_TO_FACE',
                    'faculty' => 'Dr. Cruz',
                    'room' => 'RM-101',
                    'class' => 'CS 101 · BSIT 1-A',
                    'sectionDisplay' => 'BSIT 1-A',
                    'day' => 1,
                    'dayLabel' => 'Monday',
                    'start' => 480,
                    'end' => 540,
                    'top' => 0,
                    'height' => 50,
                    'lane' => 0,
                    'lanes' => 1,
                    'time' => '8:00 AM–9:00 AM',
                    'duration' => '1 hr',
                    'status' => 'Scheduled',
                    'plottable' => true,
                    'offGrid' => false,
                    'sections' => [['id' => '1', 'label' => 'BSIT 1-A', 'program' => 'BSIT', 'years' => ['First Year']]],
                ],
                [
                    'id' => 'm-mixed-lab',
                    'courseCode' => 'CS 101',
                    'courseTitle' => 'Intro Computing',
                    'component' => 'Laboratory',
                    'componentBadge' => 'LAB',
                    'modality' => 'Face-to-face',
                    'modalityCode' => 'FACE_TO_FACE',
                    'faculty' => 'Dr. Cruz',
                    'room' => 'LAB-1',
                    'class' => 'CS 101 · BSIT 1-A',
                    'sectionDisplay' => 'BSIT 1-A',
                    'day' => 3,
                    'dayLabel' => 'Wednesday',
                    'start' => 480,
                    'end' => 540,
                    'top' => 0,
                    'height' => 50,
                    'lane' => 0,
                    'lanes' => 1,
                    'time' => '8:00 AM–9:00 AM',
                    'duration' => '1 hr',
                    'status' => 'Scheduled',
                    'plottable' => true,
                    'offGrid' => false,
                    'sections' => [['id' => '1', 'label' => 'BSIT 1-A', 'program' => 'BSIT', 'years' => ['First Year']]],
                ],
            ],
        ];

        $html = Blade::render('<x-tala-timetable :presentation="$presentation" :interactive="true" initial-view="section" initial-format="list" />', [
            'presentation' => $presentation,
        ]);

        $dayPillsSection = strstr($html, 'tala-timetable-day-pills') ?: '';
        $dayPillsOnly = strstr($dayPillsSection, 'tala-timetable-list-meeting', true) ?: $dayPillsSection;
        $this->assertStringContainsString('All days', $dayPillsOnly);
        $this->assertStringContainsString('Mon', $dayPillsOnly);
        $this->assertStringContainsString('Wed', $dayPillsOnly);
        $this->assertStringNotContainsString('Tue', $dayPillsOnly);
        $this->assertStringNotContainsString('Sat', $dayPillsOnly);
        $this->assertStringNotContainsString('matchesListDay', $dayPillsOnly);
        $this->assertStringContainsString('matchesListDay(', $html);
        $this->assertStringContainsString('tala-inspector-drawer', $html);
        $this->assertStringNotContainsString('selectedStorageKey', $html);
    }

    #[Test]
    public function academic_head_gets_oversight_return_link_compact_header_and_read_only_inspector_drawer(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $academicHead = $this->staff(User::StaffRoleAcademicHead);

        Livewire::actingAs($academicHead)
            ->test(TermCalendar::class, ['termId' => $fixture['term']->id])
            ->assertDontSee('tala-stage-bar--compact', false)
            ->assertSee('Academic Oversight');

        Livewire::actingAs($academicHead)
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id])
            ->assertOk()
            ->assertSee('Academic Oversight')
            ->assertSee('Read-only · The Registrar maintains these records.')
            ->assertSee('tala-inspector-drawer', false)
            ->assertDontSee('Save schedule changes')
            ->assertDontSee('Lock slot')
            ->assertDontSee('Move on grid');
    }

    #[Test]
    public function official_workspace_bar_consolidates_revision_active_label_and_shares_inspector_drawer(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $run = $fixture['run'];
        $run->forceFill([
            'status' => ScheduleGenerationRun::StatusPublished,
            'candidate_state' => 'Accepted',
            'published_by' => $fixture['registrar']->id,
            'published_at' => now(),
            'publication_version' => 2,
        ])->save();

        $version = PublishedTimetableVersion::factory()->create([
            'term_id' => $fixture['term']->id,
            'schedule_run_id' => $run->id,
            'version' => 2,
            'state' => PublishedTimetableVersion::StatePublished,
            'published_by' => $fixture['registrar']->id,
            'published_at' => now(),
        ]);

        foreach ($run->candidateRows as $row) {
            PublishedTimetableMeeting::query()->create([
                'published_timetable_version_id' => $version->id,
                'schedule_run_id' => $run->id,
                'scheduling_demand_id' => $row->scheduling_demand_id,
                'section_id' => $row->schedulingDemand->sectionDeliveryGroup->section_id,
                'meeting_sequence' => $row->meeting_sequence,
                'faculty_user_id' => $row->faculty_user_id,
                'room_id' => $row->room_id,
                'day_of_week' => $row->day_of_week,
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'time_block_key' => $row->time_block_key ?? 'D1-0800',
                'modality' => $row->schedulingDemand->modality,
                'location_label' => $row->room?->code ?? 'Online',
                'state' => 'Active',
            ]);
        }

        Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'timetableState' => 'official'])
            ->assertOk()
            ->assertSee('Official Rev 2 · Active')
            ->assertSee('Revise this class')
            ->assertDontSee('Draft · Editable')
            ->assertDontSee('tala-timetable-studio-rail', false);
    }

    #[Test]
    public function poll_safe_solver_stage_decouples_wire_ignore_handles_settle_completion_in_place_error_and_locks_cancel(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $queuedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'candidate_state' => null,
            'requested_by' => $fixture['registrar']->id,
            'input_snapshot' => [],
        ]);

        // 1. Queued run renders decoupled sibling poller + wire:ignore on stage root inside unified stage
        $live = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'selectedRunId' => $queuedRun->id]);

        $live
            ->assertOk()
            ->assertSet('watchingPendingRunId', $queuedRun->id)
            ->assertSee('tala-studio-stage', false)
            ->assertSee('data-solver-poll-bridge', false)
            ->assertSee('wire:poll.5s.visible', false)
            ->assertSee('wire:ignore', false);

        // Ensure wire:poll is NOT attached directly onto [data-tala-solver-stage]
        $html = $live->html();
        $this->assertMatchesRegularExpression('/class="[^"]*tala-solver-poll-bridge[^"]*"[^>]*wire:poll\.5s\.visible/s', $html);

        // 2. When the watched run finishes to StatusUnderReview, transition render stacks grid + complete settle overlay cleanly
        $completedRun = $fixture['run'];
        $queuedRun->forceFill(['status' => ScheduleGenerationRun::StatusSuperseded])->save();

        $runForCompletion = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'requested_by' => $fixture['registrar']->id,
            'input_snapshot' => [],
        ]);

        $transitionTest = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'selectedRunId' => $runForCompletion->id])
            ->assertSet('watchingPendingRunId', $runForCompletion->id);

        foreach ($completedRun->candidateRows as $row) {
            CandidateScheduleRow::query()->create([
                'schedule_run_id' => $runForCompletion->id,
                'scheduling_demand_id' => $row->scheduling_demand_id,
                'meeting_sequence' => $row->meeting_sequence,
                'faculty_user_id' => $row->faculty_user_id,
                'room_id' => $row->room_id,
                'day_of_week' => $row->day_of_week,
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'status' => CandidateScheduleRow::StatusOk,
                'scores' => ['total' => 100],
            ]);
        }

        $runForCompletion->forceFill([
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ])->save();

        $transitionTest->call('$refresh')
            ->assertOk()
            ->assertSet('watchingPendingRunId', null)
            ->assertSee('data-solver-phase="complete"', false)
            ->assertSee('Verified · 3 meetings placed')
            ->assertDontSeeHtml('wire:poll.5s.visible');

        // 3. In-place error transition keeps ambient operation stage mounted with error health
        $failedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusFailed,
            'candidate_state' => null,
            'requested_by' => $fixture['registrar']->id,
            'diagnostics' => [
                'solver_dispatch' => [
                    'failure' => [
                        'code' => 'SOLVER_UNAVAILABLE',
                        'message' => 'Synthetic transport outage.',
                        'final' => true,
                    ],
                ],
            ],
        ]);

        Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'selectedRunId' => $failedRun->id])
            ->assertOk()
            ->assertSee('data-stage-mood="error"', false)
            ->assertSee('data-solver-health="error"', false)
            ->assertSee('No timetable was created')
            ->assertSee('Open solver report')
            ->assertDontSeeHtml('wire:poll.5s.visible');

        // 4. Cancel action uses transaction + lockForUpdate and ignores already-settled runs
        $cancellableRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'requested_by' => $fixture['registrar']->id,
            'input_snapshot' => [],
        ]);

        Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'selectedRunId' => $cancellableRun->id])
            ->callAction('cancelActiveRun')
            ->assertNotified('Timetable generation cancelled');

        $this->assertSame(ScheduleGenerationRun::StatusFailed, $cancellableRun->fresh()->status);

        // Dead views must remain deleted
        $this->assertFileDoesNotExist(resource_path('views/filament/pages/partials/term-expanded-timetable.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/components/tala-timetable-master.blade.php'));
    }

    #[Test]
    public function cancel_action_sits_inside_queue_card_footer_outlined_settling_acknowledges_cleanly_and_section_dropdown_avoids_raw_captured_labels(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();

        // 1. Section dropdown without explicit TermCohort rows falls back cleanly to Section code / delivery group name
        $draftPage = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id]);

        $viewOptions = $draftPage->viewData('viewOptions');
        $this->assertNotEmpty($viewOptions);
        $this->assertContains('BSIT 1-A', array_values($viewOptions));
        $this->assertContains('BSCS 2-A', array_values($viewOptions));
        foreach ($viewOptions as $label) {
            $this->assertStringNotContainsString('Captured student group #', (string) $label);
        }

        // Custom delivery-group name (e.g. DBM-1A) is preferred when non-generic and no TermCohort exists
        $customGroup = SectionDeliveryGroup::query()->create([
            'section_id' => $fixture['secBsit']->id,
            'name' => 'DBM-1A',
            'expected_count' => 30,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        $enriched = TermTimetable::enrichMeetingsWithScopeMetadata([[
            'id' => '999',
            'sectionId' => $fixture['secBsit']->id,
            'sectionDeliveryGroupId' => $customGroup->id,
            'courseCode' => 'IT 101',
            'class' => 'NEXT-DBM-1A-GE04',
            'sections' => [[
                'id' => (string) $customGroup->id,
                'label' => 'Captured student group #'.$customGroup->id,
                'program' => 'Program not associated',
                'years' => [],
                'year' => 'Year not associated',
            ]],
        ]], $fixture['term']->id);
        $this->assertSame('DBM-1A', $enriched[0]['sections'][0]['label']);

        // 2. Queued run renders outlined danger Cancel generation inside .tala-solver-surface-card footer (no .tala-operation-status__live-footer)
        $queuedRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'candidate_state' => null,
            'requested_by' => $fixture['registrar']->id,
            'input_snapshot' => [],
        ]);

        $queuedPage = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, ['termId' => $fixture['term']->id, 'selectedRunId' => $queuedRun->id]);

        $cancelAction = $queuedPage->instance()->cancelActiveRunAction();
        $this->assertSame('danger', $cancelAction->getColor());
        $this->assertTrue($cancelAction->isOutlined());

        $queuedHtml = $queuedPage->html();
        $this->assertStringNotContainsString('tala-operation-status__live-footer', $queuedHtml);
        $this->assertMatchesRegularExpression(
            '/tala-solver-surface-card.*tala-operation-status__footer.*tala-operation-status__actions.*(?=[^>]*fi-color-danger)(?=[^>]*fi-outlined)[^>]*>.*Cancel generation/s',
            $queuedHtml,
        );

        // 3. Settling completion renders pointer-safe .is-settling + settle listener and unmounts cleanly after acknowledgement
        foreach ($fixture['run']->candidateRows as $row) {
            CandidateScheduleRow::query()->create([
                'schedule_run_id' => $queuedRun->id,
                'scheduling_demand_id' => $row->scheduling_demand_id,
                'meeting_sequence' => $row->meeting_sequence,
                'faculty_user_id' => $row->faculty_user_id,
                'room_id' => $row->room_id,
                'day_of_week' => $row->day_of_week,
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'status' => CandidateScheduleRow::StatusOk,
                'scores' => ['total' => 100],
            ]);
        }
        $queuedRun->forceFill([
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ])->save();

        $queuedPage->call('$refresh')
            ->assertOk()
            ->assertSee('is-status tala-studio-canvas is-generating is-settling', false)
            ->assertSee('acknowledgeSolverSettled', false)
            ->call('acknowledgeSolverSettled', $queuedRun->id)
            ->assertOk()
            ->assertDontSee('is-settling', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function createMultiSectionDraftFixture(): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $facultyOne = $this->staff(User::StaffRoleFaculty, 'Dr. Elena Cruz');

        $academicYear = AcademicYear::factory()->create();
        $term = Term::factory()->for($academicYear, 'academicYear')->create([
            'state' => Term::StateActive,
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
            'recorded_by' => $registrar->id,
        ]);

        foreach ([1, 2, 3] as $day) {
            TermTeachingGridRow::query()->create([
                'term_calendar_package_id' => $package->id,
                'day_of_week' => $day,
                'starts_at' => '08:00:00',
                'ends_at' => '17:00:00',
            ]);
        }

        $bsit = Program::factory()->create(['code' => 'BSIT', 'name' => 'BS Information Technology']);
        $bscs = Program::factory()->create(['code' => 'BSCS', 'name' => 'BS Computer Science']);

        $cvBsit = CurriculumVersion::factory()->for($bsit)->create(['state' => CurriculumVersion::StateActive]);
        $cvBscs = CurriculumVersion::factory()->for($bscs)->create(['state' => CurriculumVersion::StateActive]);

        $mixedCourse = Course::factory()->create(['code' => 'IT 101']);
        $mixedSpec = CourseSpecification::factory()->for($mixedCourse)->create([
            'title' => 'Programming Fundamentals',
            'state' => CourseSpecification::StateActive,
            'allowed_modalities' => [TermOffering::ModalityFaceToFace],
        ]);
        $lecComp = CourseComponent::factory()->for($mixedSpec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 1,
            'room_type_default' => Room::TypeLectureRoom,
            'sequence' => 1,
        ]);
        $labComp = CourseComponent::factory()->for($mixedSpec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLaboratory,
            'weekly_contact_hours' => 2,
            'room_type_default' => Room::TypeComputerLaboratory,
            'sequence' => 2,
        ]);

        $singleCourse = Course::factory()->create(['code' => 'IT 201']);
        $singleSpec = CourseSpecification::factory()->for($singleCourse)->create([
            'title' => 'Software Ethics',
            'state' => CourseSpecification::StateActive,
            'allowed_modalities' => [TermOffering::ModalityOnline],
        ]);
        $singleComp = CourseComponent::factory()->for($singleSpec, 'courseSpecification')->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 1,
            'room_type_default' => Room::TypeLectureRoom,
            'sequence' => 1,
        ]);

        $entryBsit = CurriculumEntry::factory()->for($cvBsit, 'curriculumVersion')->for($mixedSpec, 'courseSpecification')->create([
            'year_level' => 1,
            'term_type' => $term->type,
        ]);
        $entryBscs = CurriculumEntry::factory()->for($cvBscs, 'curriculumVersion')->for($singleSpec, 'courseSpecification')->create([
            'year_level' => 2,
            'term_type' => $term->type,
        ]);

        $offBsit = TermOffering::factory()->for($term)->for($entryBsit, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StateScheduled,
        ]);
        $offBscs = TermOffering::factory()->for($term)->for($entryBscs, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityOnline,
            'state' => TermOffering::StateScheduled,
        ]);

        $secBsit = Section::factory()->for($offBsit, 'termOffering')->create([
            'code' => 'BSIT 1-A',
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $mixedSpec->id,
            'capacity' => 40,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
            'confirmed_by' => $registrar->id,
        ]);
        $secBscs = Section::factory()->for($offBscs, 'termOffering')->create([
            'code' => 'BSCS 2-A',
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $singleSpec->id,
            'capacity' => 40,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
            'confirmed_by' => $registrar->id,
        ]);

        $dgBsit = SectionDeliveryGroup::factory()->for($secBsit, 'section')->create([
            'expected_count' => 35,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        $dgBscs = SectionDeliveryGroup::factory()->for($secBscs, 'section')->create([
            'expected_count' => 35,
            'modality' => TermOffering::ModalityOnline,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        $roomLec = Room::factory()->create(['code' => 'RM-101', 'room_type' => Room::TypeLectureRoom, 'capacity' => 45, 'is_active' => true]);
        $roomLab = Room::factory()->create(['code' => 'LAB-101', 'room_type' => Room::TypeComputerLaboratory, 'capacity' => 40, 'is_active' => true]);

        FacultyQualification::factory()->for($facultyOne, 'faculty')->for($mixedCourse)->create(['recorded_by' => $registrar->id]);
        FacultyQualification::factory()->for($facultyOne, 'faculty')->for($singleCourse)->create(['recorded_by' => $registrar->id]);

        FacultyAvailabilityDeclaration::query()->create([
            'term_id' => $term->id,
            'faculty_user_id' => $facultyOne->id,
            'version' => 1,
            'declaration' => FacultyAvailabilityDeclaration::DeclarationAvailable,
            'availability_mode' => FacultyAvailabilityDeclaration::ModeAnyApproved,
            'teaching_windows' => [],
            'hard_unavailability' => [],
            'declared_at' => now(),
        ]);

        $demandLec = SchedulingDemand::factory()->for($offBsit, 'termOffering')->for($dgBsit, 'sectionDeliveryGroup')->for($lecComp, 'courseComponent')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'required_duration_minutes' => 60,
            'meeting_count' => 1,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'source_snapshot' => ['section_id' => $secBsit->id, 'section_code' => 'BSIT 1-A', 'course_id' => $mixedCourse->id, 'course_code' => 'IT 101', 'course_title' => 'Programming Fundamentals'],
        ]);
        $demandLab = SchedulingDemand::factory()->for($offBsit, 'termOffering')->for($dgBsit, 'sectionDeliveryGroup')->for($labComp, 'courseComponent')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'required_duration_minutes' => 120,
            'meeting_count' => 1,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'source_snapshot' => ['section_id' => $secBsit->id, 'section_code' => 'BSIT 1-A', 'course_id' => $mixedCourse->id, 'course_code' => 'IT 101', 'course_title' => 'Programming Fundamentals'],
        ]);
        $demandOnline = SchedulingDemand::factory()->for($offBscs, 'termOffering')->for($dgBscs, 'sectionDeliveryGroup')->for($singleComp, 'courseComponent')->create([
            'modality' => TermOffering::ModalityOnline,
            'required_duration_minutes' => 60,
            'meeting_count' => 1,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
            'source_snapshot' => ['section_id' => $secBscs->id, 'section_code' => 'BSCS 2-A', 'course_id' => $singleCourse->id, 'course_code' => 'IT 201', 'course_title' => 'Software Ethics'],
        ]);

        $run = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
            'requested_by' => $registrar->id,
            'input_snapshot' => [],
            'diagnostics' => ['summary' => ['assignments' => 3, 'conflicts' => 0]],
        ]);
        app(ScheduleSolverSnapshotService::class)->captureForRun($run);
        $run->refresh();

        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demandLec->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $facultyOne->id,
            'room_id' => $roomLec->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:00:00',
            'status' => CandidateScheduleRow::StatusOk,
            'scores' => ['total' => 100],
        ]);
        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demandLab->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $facultyOne->id,
            'room_id' => $roomLab->id,
            'day_of_week' => 2,
            'starts_at' => '10:00:00',
            'ends_at' => '12:00:00',
            'status' => CandidateScheduleRow::StatusOk,
            'scores' => ['total' => 100],
        ]);
        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demandOnline->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $facultyOne->id,
            'room_id' => null,
            'day_of_week' => 3,
            'starts_at' => '13:00:00',
            'ends_at' => '14:00:00',
            'status' => CandidateScheduleRow::StatusOk,
            'scores' => ['total' => 100],
        ]);

        return [
            'registrar' => $registrar,
            'term' => $term,
            'run' => $run,
            'secBsit' => $secBsit,
            'secBscs' => $secBscs,
            'facultyOne' => $facultyOne,
        ];
    }

    #[Test]
    public function draft_print_route_renders_watermarked_document_section_packets_and_enforces_access_guards(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $fixture['registrar']->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $fixture['registrar']->saveAppAuthenticationRecoveryCodes(['draft-print-reg']);
        $academicHead = $this->staff(User::StaffRoleAcademicHead, 'Dr. Academic Head');
        $academicHead->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $academicHead->saveAppAuthenticationRecoveryCodes(['draft-print-ah']);
        $facultyUser = $this->staff(User::StaffRoleFaculty, 'Prof. Unauthorized');
        $facultyUser->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $facultyUser->saveAppAuthenticationRecoveryCodes(['draft-print-fac']);

        // Registrar can print Draft All classes in List view (multi-page institutional table, no signatories)
        $listResponse = $this->actingAs($fixture['registrar'])
            ->get(route('timetable.draft.print', [
                'run' => $fixture['run'],
                'timetableView' => 'whole',
                'timetableFormat' => 'list',
                'applyFilters' => 1,
            ]));

        $listResponse->assertOk()
            ->assertSee('DRAFT TIMETABLE')
            ->assertSee('DRAFT · NOT OFFICIAL')
            ->assertSee('tt-draft-watermark', false)
            ->assertSee('IT 101')
            ->assertSee('IT 201')
            ->assertDontSee('Prepared by (Registrar)')
            ->assertDontSee('Reviewed &amp; Approved by (Academic Head)', false);

        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => 'TIMETABLE_DRAFT',
            'source_record_id' => $fixture['run']->id,
            'actor_user_id' => $fixture['registrar']->id,
            'copy_context' => 'DRAFT_REVIEW',
        ]);

        // All classes + Weekly grid prints Section-by-Section Weekly Grid Packets (Option 2A)
        $packetResponse = $this->actingAs($academicHead)
            ->get(route('timetable.draft.print', [
                'run' => $fixture['run'],
                'timetableView' => 'whole',
                'timetableFormat' => 'week',
                'applyFilters' => 1,
            ]));

        $packetResponse->assertOk()
            ->assertSee('tt-week-packet', false)
            ->assertSee('Section weekly packet (Landscape)')
            ->assertSee('Section 1 of 2')
            ->assertSee('Section 2 of 2')
            ->assertDontSee('<div class="tt-week-columns"', false);

        // Unauthorized role is blocked (403)
        $this->actingAs($facultyUser)
            ->get(route('timetable.draft.print', ['run' => $fixture['run']]))
            ->assertForbidden();

        // Empty draft run cannot be printed (409)
        $emptyRun = ScheduleGenerationRun::factory()->create([
            'term_id' => $fixture['term']->id,
            'status' => ScheduleGenerationRun::StatusFailed,
            'requested_by' => $fixture['registrar']->id,
        ]);

        $this->actingAs($fixture['registrar'])
            ->get(route('timetable.draft.print', ['run' => $emptyRun]))
            ->assertStatus(409);
    }

    #[Test]
    public function saving_or_moving_draft_meeting_preserves_teacher_filter_and_renders_clean_controls(): void
    {
        $fixture = $this->createMultiSectionDraftFixture();
        $row = $fixture['run']->candidateRows()->orderBy('id')->firstOrFail();
        $teacherName = (string) $fixture['facultyOne']->name;

        $component = Livewire::actingAs($fixture['registrar'])
            ->test(TermTimetable::class, [
                'termId' => $fixture['term']->id,
                'timetableView' => 'faculty',
                'viewFilter' => $teacherName,
            ]);

        $component
            ->assertOk()
            ->assertSee('Print draft')
            ->assertSee('Saving changes…')
            ->assertSee('tala-timetable-list-pagination', false)
            ->assertDontSee('persistSelectedMeeting', false)
            ->assertDontSee('tala-timetable-apply-print-filters', false);

        $initialSyncVersion = (int) $component->get('serverFilterSyncVersion');

        $component
            ->call('moveCandidateMeeting', $row->id, 1, '10:00')
            ->assertSet('timetableView', 'faculty')
            ->assertSet('viewFilter', $teacherName)
            ->assertSet('serverFilterSyncVersion', $initialSyncVersion);

        $latestRunId = (int) $component->get('selectedRunId');
        $this->assertGreaterThan(0, $latestRunId);
        $movedRow = CandidateScheduleRow::query()
            ->where('schedule_run_id', $latestRunId)
            ->where('scheduling_demand_id', $row->scheduling_demand_id)
            ->firstOrFail();

        $component
            ->call('updateCandidateMeeting', $movedRow->id, 3, '08:00', $movedRow->room_id, $movedRow->faculty_user_id)
            ->assertSet('timetableView', 'faculty')
            ->assertSet('viewFilter', $teacherName)
            ->assertSet('serverFilterSyncVersion', $initialSyncVersion);
    }

    private function staff(string $role, ?string $name = null): User
    {
        $roleRecord = Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        if ($role === User::StaffRoleRegistrar) {
            $roleRecord->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'manage-schedules', 'guard_name' => 'web']));
        }

        $attributes = ['status' => User::StatusActive];
        if ($name !== null) {
            $attributes['name'] = $name;
        }

        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }
}
