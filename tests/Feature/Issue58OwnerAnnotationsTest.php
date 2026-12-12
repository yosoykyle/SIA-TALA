<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\SchoolResources;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermPlanningWorkbench;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\CalendarEvents\Pages\CreateCalendarEvent;
use App\Filament\Resources\CalendarEvents\Pages\ListCalendarEvents;
use App\Filament\Resources\Courses\Pages\ViewCourse;
use App\Filament\Resources\Rooms\Pages\CreateRoom;
use App\Filament\Resources\Rooms\Pages\EditRoom;
use App\Filament\Resources\Rooms\Pages\ViewRoom;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\Terms\Pages\EditTerm;
use App\Filament\Resources\Terms\Pages\ViewTerm;
use App\Models\CalendarEvent;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\FacultyQualification;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\RoomFeature;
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
use App\Support\RoomEquipment;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Issue58OwnerAnnotationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_room_projection_search_sort_page_and_view_reset_preserve_record_keys(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        foreach (range(1, 13) as $number) {
            Room::factory()->create(['code' => sprintf('ANNOTATION-%02d', $number), 'is_active' => true]);
        }
        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])->test(TermResources::class)
            ->searchTable('ANNOTATION-')->sortTable('code')->set('tableRecordsPerPage', 10);
        $records = $page->instance()->getTableRecords();
        $this->assertSame(13, $records->total());
        $this->assertCount(10, $records->items());
        $this->assertInstanceOf(Room::class, collect($records->items())->first());
        $this->assertSame('ANNOTATION-01', collect($records->items())->first()->code);
        $page->call('gotoPage', 2);
        $this->assertCount(3, $page->instance()->getTableRecords()->items());
        $page->searchTable('ANNOTATION-13');
        $this->assertSame(1, $page->instance()->getTableRecords()->total());
        $page->call('chooseResourceView', 'faculty');
        $this->assertSame(1, $page->instance()->getTablePage());
        $this->assertSame('', $page->instance()->tableSearch);
        $page->call('chooseResourceView', 'rooms')->searchTable('ANNOTATION-')->sortTable('code', 'desc');
        $this->assertSame('ANNOTATION-13', collect($page->instance()->getTableRecords()->items())->first()->code);
    }

    public function test_room_inspection_opens_native_exact_term_details_and_preserves_head_read_only_access(): void
    {
        $this->staff(User::StaffRoleAcademicHead);
        $term = Term::factory()->create(['label' => 'Room inspection Term']);
        $room = Room::factory()->create(['code' => 'ANNOTATION-DIALOG', 'is_active' => true]);
        RoomFeature::factory()->for($room)->create(['feature_key' => 'COMPUTER_UNITS']);
        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])->test(TermResources::class)
            ->searchTable('ANNOTATION-DIALOG');
        $page->assertTableActionHidden('roomClosures', $room)
            ->mountTableAction('inspectRoom', $room)
            ->assertMountedActionModalSee('ANNOTATION-DIALOG')
            ->assertMountedActionModalSee('Computers')
            ->assertMountedActionModalSee('Room inspection Term')
            ->assertMountedActionModalDontSee('Back to rooms')
            ->assertMountedActionModalDontSee('Manage room');
        $action = $page->instance()->getMountedAction();
        $this->assertNull($action->getUrl());
        $page->call('unmountAction')->assertSet('resourceView', 'rooms')->assertSet('tableSearch', 'ANNOTATION-DIALOG');
        Livewire::withQueryParams(['termId' => $term->id, 'returnToResources' => true])->test(ViewRoom::class, ['record' => $room->id])
            ->assertSee('Computers')->assertDontSee('Back to Faculty & rooms')
            ->assertSee(TermPlanningWorkbench::getUrl(['termId' => $term->id, 'viewTab' => 'resources', 'resourceView' => 'rooms']))
            ->assertActionHidden('edit');
        Livewire::withQueryParams(['tab' => 'rooms'])->test(SchoolResources::class)
            ->searchTable('ANNOTATION-DIALOG')
            ->assertTableActionHidden('editRoom', $room);
        Livewire::test(EditRoom::class, ['record' => $room->id])->assertForbidden();
    }

    public function test_registrar_room_inspection_retains_context_and_has_owned_maintenance_destination(): void
    {
        $this->staff();
        $term = Term::factory()->create(['label' => 'Registrar room Term']);
        $room = Room::factory()->create(['code' => 'ROOM-MAINTENANCE', 'is_active' => true]);
        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])->test(TermResources::class)
            ->searchTable('ROOM-MAINTENANCE')->sortTable('code', 'desc');

        $page->assertTableActionVisible('roomClosures', $room)
            ->mountTableAction('inspectRoom', $room)
            ->assertMountedActionModalSee('ROOM-MAINTENANCE')->assertMountedActionModalSee('Registrar room Term');

        $this->assertSame(['cancel'], array_keys($page->instance()->getMountedAction()->getModalFooterActions()));
        $page->call('unmountAction')->assertSet('tableSearch', 'ROOM-MAINTENANCE')->assertSet('tableSort', 'code:desc')->assertSet('resourceView', 'rooms')->assertSet('termId', $term->id);
    }

    public function test_faculty_resource_summary_counts_actual_courses_and_keeps_full_sources_optional_and_searchable(): void
    {
        $this->staff();
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $faculty = User::factory()->create([...User::staffNamePayload('Faculty', null, 'source count'), 'status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);
        foreach (['Design, research and analysis', 'Applied methods'] as $title) {
            $qualification = FacultyQualification::factory()->create(['faculty_user_id' => $faculty->id]);
            CourseSpecification::factory()->create(['course_id' => $qualification->course_id, 'state' => CourseSpecification::StateActive, 'title' => $title]);
        }
        $term = Term::factory()->create();
        $this->unlockResourcesStep($term);

        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'faculty'])->test(TermResources::class)
            ->filterTable('faculty_scope', 'all');

        $record = $page->instance()->getTableRecords()->items()['faculty-'.$faculty->id];
        $this->assertSame('Faculty source count', $record['name']);
        $this->assertSame(2, $record['eligible_course_count']);
        $this->assertStringContainsString('Design, research and analysis', $record['detail']);
        $this->assertFalse($page->instance()->getTable()->getColumn('eligible_courses')->isToggledHidden());
        $this->assertFalse($page->instance()->getTable()->getColumn('load')->isToggledHidden());
        $this->assertTrue($page->instance()->getTable()->getColumn('evidence')->isToggledHidden());
        $page->assertSee('Faculty source count')->assertSee('2 subjects · Not in term')->assertSee('No response')->assertSee('Not sent');
        $page->searchTable('Design, research and analysis')->assertSee('Faculty source count');
    }

    public function test_room_column_preferences_do_not_expand_faculty_courses_and_each_view_keeps_its_choices(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        $this->unlockResourcesStep($term);
        $page = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])->test(TermResources::class);
        $this->assertTrue($page->instance()->getTable()->getColumn('capacity')->isVisible());

        $page->call('chooseResourceView', 'faculty');

        $this->assertFalse($page->instance()->getTable()->getColumn('eligible_courses')->isToggledHidden());
        $this->assertFalse($page->instance()->getTable()->getColumn('load')->isToggledHidden());
        $this->assertTrue($page->instance()->getTable()->getColumn('evidence')->isToggledHidden());

        $page->call('chooseResourceView', 'rooms');
        $this->assertTrue($page->instance()->getTable()->getColumn('capacity')->isVisible());
        $page->call('chooseResourceView', 'faculty');
        $this->assertFalse($page->instance()->getTable()->getColumn('eligible_courses')->isToggledHidden());
        $this->assertFalse($page->instance()->getTable()->getColumn('load')->isToggledHidden());
        $this->assertTrue($page->instance()->getTable()->getColumn('evidence')->isToggledHidden());
    }

    public function test_empty_coverage_prepares_complete_term_classes_while_head_keeps_read_only_scope(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['state' => CurriculumVersion::StateActive]);
        CurriculumEntry::factory()->for($curriculum, 'curriculumVersion')->create(['term_type' => $term->type]);
        Livewire::withQueryParams(['termId' => $term->id])->test(TermOverview::class)
            ->assertRedirect(TermCalendar::getUrl(['termId' => $term->id]));

        TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);

        Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class)
            ->assertSee(TermClasses::getUrl(['termId' => $term->id]));
        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'classes'])->test(TermClasses::class)
            ->assertActionVisible(TestAction::make('loadCurriculumSubjects')->table());

        $this->staff(User::StaffRoleAcademicHead);
        $headCalendar = Livewire::withQueryParams(['termId' => $term->id])->test(TermCalendar::class)
            ->assertSee('The Registrar maintains these records.');
        $this->assertTrue(collect($headCalendar->instance()->getWorkspaceNavigation())->contains(
            fn ($item): bool => $item->getUrl() === TermClasses::getUrl(['termId' => $term->id])
        ));
        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'classes'])->test(TermClasses::class)
            ->assertActionHidden(TestAction::make('loadCurriculumSubjects')->table());
    }

    public function test_unified_room_save_preserves_feature_ids_and_unknown_keys_and_cancel_writes_nothing(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        $room = Room::factory()->create();
        $feature = RoomFeature::factory()->for($room)->create(['feature_key' => 'EXISTING_CUSTOM_KEY']);
        $this->get(RoomResource::getUrl('edit', ['record' => $room, 'termId' => $term->id, 'returnToResources' => true]))
            ->assertOk()->assertSee('Edit room')->assertSee('Equipment')->assertSee('Existing Custom Key');
        $page = Livewire::withQueryParams(['termId' => $term->id, 'returnToResources' => true])->test(EditRoom::class, ['record' => $room->id]);
        $page->set('data.name', 'Unsaved name')->set('data.features', ['PROJECTOR']);
        $this->assertSame($room->name, $room->fresh()->name);
        $this->assertSame(['EXISTING_CUSTOM_KEY'], $room->features()->pluck('feature_key')->all());
        $page->set('data.name', 'Saved unified room')
            ->set('data.features', ['EXISTING_CUSTOM_KEY', 'COMPUTER_UNITS'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(TermPlanningWorkbench::getUrl(['termId' => $term->id, 'viewTab' => 'resources', 'resourceView' => 'rooms']));
        $this->assertSame('Saved unified room', $room->fresh()->name);
        $this->assertSame('EXISTING_CUSTOM_KEY', $feature->fresh()->feature_key);
        $this->assertDatabaseHas('room_features', ['room_id' => $room->id, 'feature_key' => 'COMPUTER_UNITS']);
        $this->assertSame('Existing Custom Key', RoomEquipment::options()['EXISTING_CUSTOM_KEY']);
    }

    public function test_room_equipment_allows_unused_removal_and_blocks_removal_when_required_by_active_official_meeting(): void
    {
        $this->staff();
        $unusedRoom = Room::factory()->create();
        $unusedFeature = RoomFeature::factory()->for($unusedRoom)->create(['feature_key' => 'PROJECTOR']);

        Livewire::test(EditRoom::class, ['record' => $unusedRoom->id])
            ->set('data.features', [])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertModelMissing($unusedFeature);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $publishedRoom = Room::factory()->create([
            'code' => 'RM-REQ-EQ',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 35,
            'is_active' => true,
        ]);
        $requiredFeature = RoomFeature::factory()->for($publishedRoom)->create(['feature_key' => 'PROJECTOR']);
        $demand = SchedulingDemand::factory()->create([
            'source_snapshot' => [
                'room_type_requirement' => Room::TypeLectureRoom,
                'required_room_feature_keys' => ['PROJECTOR'],
            ],
        ]);
        $version = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);
        PublishedTimetableMeeting::factory()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $demand->sectionDeliveryGroup->section_id,
            'scheduling_demand_id' => $demand->id,
            'room_id' => $publishedRoom->id,
        ]);

        Livewire::test(EditRoom::class, ['record' => $publishedRoom->id])
            ->set('data.name', 'Must not save')
            ->set('data.features', [])
            ->call('save')
            ->assertHasErrors(['data.features']);

        $this->assertSame($publishedRoom->name, $publishedRoom->fresh()->name);
        $this->assertModelExists($requiredFeature);
    }

    public function test_room_create_saves_equipment_with_room_in_one_form(): void
    {
        $this->staff();
        Livewire::test(CreateRoom::class)->fillForm([
            'code' => 'ANNOTATION-CREATE',
            'name' => 'Unified room',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 30,
            'is_active' => true,
            'features' => ['PROJECTOR'],
            'custom_equipment' => 'LECTURE_MICROPHONE, Projector, lecture_microphone',
        ])->call('create')->assertHasNoFormErrors();
        $room = Room::query()->where('code', 'ANNOTATION-CREATE')->sole();
        $this->assertSame(['LECTURE_MICROPHONE', 'PROJECTOR'], $room->features()->orderBy('feature_key')->pluck('feature_key')->all());
    }

    public function test_weekly_unavailable_time_drill_in_keeps_room_origin_and_defaults_room_scope(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        $list = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])
            ->test(ListCalendarEvents::class)->instance();
        $url = $list->getResourceUrl('create');
        $this->assertStringContainsString('resourceView=rooms', $url);
        $this->assertSame(TermPlanningWorkbench::getUrl(['termId' => $term->id, 'viewTab' => 'resources', 'resourceView' => 'rooms']), $list->termPlanningReturnUrl());
        $create = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])
            ->test(CreateCalendarEvent::class)->instance();
        $this->assertSame(CalendarEvent::ScopeRoom, $create->data['scope_type']);
        $this->assertSame((string) $term->id, $create->data['term_id']);
    }

    public function test_room_type_options_exclude_online_room_while_preserving_legacy_display_fallback(): void
    {
        $this->staff();
        $this->assertArrayNotHasKey(Room::TypeOnlineNoPhysicalRoom, Room::typeOptions());
        $this->assertArrayNotHasKey(Room::TypeOnlineNoPhysicalRoom, Room::formTypeOptions());

        $legacyRoom = Room::factory()->create([
            'room_type' => Room::TypeOnlineNoPhysicalRoom,
        ]);

        $this->assertSame('Online / No Physical Room Required (legacy)', Room::typeLabel($legacyRoom->room_type));
        $this->assertArrayHasKey(Room::TypeOnlineNoPhysicalRoom, Room::formTypeOptions($legacyRoom));

        Livewire::test(CreateRoom::class)
            ->fillForm([
                'code' => 'NO-ONLINE-ROOM',
                'name' => 'Rejected online room',
                'room_type' => Room::TypeOnlineNoPhysicalRoom,
                'capacity' => 30,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['room_type']);
    }

    public function test_course_equipment_requirements_keep_custom_keys_and_validate_each_identifier(): void
    {
        $this->staff();
        $specification = CourseSpecification::factory()->create(['state' => CourseSpecification::StateDraft]);
        $component = CourseComponent::factory()->for($specification)->create();
        $page = Livewire::test(ViewCourse::class, ['record' => $specification->course_id])
            ->mountAction('editRevision');
        $itemKey = array_key_first($page->get('mountedActions.0.data.components'));
        $path = 'mountedActions.0.data.components.'.$itemKey.'.required_room_feature_keys';
        $page->set($path, ['LECTURE_MICROPHONE', 'PROJECTOR'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(['LECTURE_MICROPHONE', 'PROJECTOR'], $component->fresh()->required_room_feature_keys);
        $page = Livewire::test(ViewCourse::class, ['record' => $specification->course_id])
            ->mountAction('editRevision');
        $itemKey = array_key_first($page->get('mountedActions.0.data.components'));
        $path = 'mountedActions.0.data.components.'.$itemKey.'.required_room_feature_keys';
        $page->set($path, [str_repeat('X', 256)])->callMountedAction()->assertHasErrors([$path.'.0']);
        $this->assertSame(['LECTURE_MICROPHONE', 'PROJECTOR'], $component->fresh()->required_room_feature_keys);
    }

    public function test_room_create_rolls_back_when_equipment_persistence_fails(): void
    {
        $this->staff();
        $dispatcher = RoomFeature::getEventDispatcher();
        RoomFeature::setEventDispatcher(clone $dispatcher);
        RoomFeature::creating(function (): void {
            throw new \RuntimeException('Synthetic equipment persistence failure');
        });

        try {
            Livewire::test(CreateRoom::class)->fillForm([
                'code' => 'ANNOTATION-ROLLBACK', 'name' => 'Failed room', 'room_type' => Room::TypeLectureRoom,
                'capacity' => 30, 'is_active' => true, 'features' => ['PROJECTOR'],
            ])->call('create');
            $this->fail('Equipment persistence failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic equipment persistence failure', $exception->getMessage());
        } finally {
            RoomFeature::setEventDispatcher($dispatcher);
        }

        $this->assertDatabaseMissing('rooms', ['code' => 'ANNOTATION-ROLLBACK']);
    }

    public function test_school_and_term_room_modals_use_flat_card_picker_and_draft_stale_warnings(): void
    {
        $this->staff();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->unlockResourcesStep($term);

        $school = Livewire::withQueryParams(['tab' => 'rooms'])
            ->test(SchoolResources::class)
            ->mountAction(TestAction::make('addRoom')->table())
            ->assertMountedActionModalSee('Select equipment available in this room. Seat capacity is managed separately above.')
            ->assertMountedActionModalSee('Notes (optional)')
            ->assertMountedActionModalSee('Building (optional)')
            ->assertMountedActionModalDontSee('Room details')
            ->assertMountedActionModalDontSee('Existing equipment can be corrected.');

        $modalHtml = $school->getMountedActionModalHtml();
        $this->assertStringContainsString('tala-card-picker', $modalHtml);

        $school
            ->setActionData([
                'code' => 'MODAL-RM-01',
                'name' => 'Modal Room 1',
                'building' => 'Annex',
                'room_type' => Room::TypeLectureRoom,
                'capacity' => 40,
                'is_active' => true,
                'features' => ['PROJECTOR'],
                'custom_equipment' => 'Smart TV, projector',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $room = Room::query()->where('code', 'MODAL-RM-01')->sole();
        $this->assertSame(['PROJECTOR', 'SMART TV'], $room->features()->orderBy('feature_key')->pluck('feature_key')->all());

        Livewire::withQueryParams(['tab' => 'rooms'])
            ->test(SchoolResources::class)
            ->callTableAction('editRoom', $room, data: [
                'code' => 'MODAL-RM-01',
                'name' => 'Modal Room 1',
                'building' => 'Annex',
                'room_type' => Room::TypeLectureRoom,
                'capacity' => 40,
                'is_active' => true,
                'features' => [],
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame([], $room->features()->pluck('feature_key')->all());

        ScheduleGenerationRun::factory()->for($term)->create([
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ]);

        Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])
            ->test(TermResources::class)
            ->mountTableAction('editRoom', $room)
            ->assertMountedActionModalSee('Changing this will mark active draft timetables outdated.');

        CalendarEvent::factory()->for($term)->create([
            'scope_type' => CalendarEvent::ScopeRoom,
            'event_type' => CalendarEvent::TypeUnavailable,
            'process_key' => CalendarEvent::ProcessMasterSchedule,
            'blocks_scheduling' => true,
            'room_id' => $room->id,
            'start_at' => null,
            'end_at' => null,
            'day_of_week' => 1,
            'starts_at' => '10:00:00',
            'ends_at' => '12:00:00',
            'state' => CalendarEvent::StateActive,
        ]);

        $closurePage = Livewire::withQueryParams(['termId' => $term->id, 'resourceView' => 'rooms'])
            ->test(TermResources::class)
            ->mountTableAction('roomClosures', $room);

        $this->assertStringContainsString('step="1800"', $closurePage->getMountedActionModalHtml());
    }

    public function test_meeting_list_controls_preserve_complete_visual_and_print_scope(): void
    {
        $this->staff();
        $version = PublishedTimetableVersion::factory()->create();
        $first = PublishedTimetableMeeting::factory()->create([
            'published_timetable_version_id' => $version->id, 'room_id' => null, 'location_label' => 'ANNOTATION-MEETING-01',
        ]);
        foreach (range(2, 33) as $number) {
            PublishedTimetableMeeting::factory()->create([
                'published_timetable_version_id' => $version->id, 'section_id' => $first->section_id,
                'faculty_user_id' => $first->faculty_user_id, 'room_id' => null,
                'meeting_sequence' => $number, 'location_label' => sprintf('ANNOTATION-MEETING-%02d', $number),
            ]);
        }
        $page = Livewire::withQueryParams(['termId' => $version->term_id, 'timetableState' => 'official', 'timetableView' => 'list'])
            ->test(TermTimetable::class)->searchTable('ANNOTATION-MEETING-')->sortTable('room');
        $this->assertSame(33, $page->instance()->getTableRecords()->total());
        $this->assertCount(15, $page->instance()->getTableRecords()->items());
        $page->call('gotoPage', 2);
        $this->assertCount(15, $page->instance()->getTableRecords()->items());
        $page->call('gotoPage', 3);
        $this->assertCount(3, $page->instance()->getTableRecords()->items());
        $page->set('programFilter', 'No matching program');
        $this->assertSame(1, $page->instance()->getTablePage());
        $this->assertSame(0, $page->instance()->getTableRecords()->total());
        $page->call('clearViewFilters');
        $this->assertSame(33, $page->instance()->getTableRecords()->total());
        $page->searchTable('ANNOTATION-MEETING-33')->sortTable('room', 'desc');
        $this->assertSame('ANNOTATION-MEETING-33', collect($page->instance()->getTableRecords()->items())->sole()['room']);
        $page->assertViewHas('scopeMeetingCount', 33)
            ->assertViewHas('timetablePresentation', fn (array $presentation): bool => count($presentation['meetings']) === 1)
            ->call('showTimetableView', 'whole')
            ->assertViewHas('timetablePresentation', fn (array $presentation): bool => count($presentation['meetings']) === 1)
            ->call('clearViewFilters')
            ->assertViewHas('timetablePresentation', fn (array $presentation): bool => count($presentation['meetings']) === 33);
        $this->get(route('timetable.version.print', ['version' => $version]))
            ->assertOk()->assertSee('ANNOTATION-MEETING-01')->assertSee('ANNOTATION-MEETING-33');
        $this->assertSame(33, $version->meetings()->count());
    }

    public function test_student_sections_use_exact_term_search_pagination_and_switch_reset(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        $cohort = TermCohort::factory()->for($term)->create(['reference' => 'ANNOTATION-SECTION']);
        $other = TermCohort::factory()->create(['reference' => 'ANNOTATION-OTHER']);
        $page = Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'cohorts'])->test(TermClasses::class)
            ->searchTable('ANNOTATION-')->assertCanSeeTableRecords([$cohort])->assertCanNotSeeTableRecords([$other]);
        $page->call('chooseClassesView', 'classes');
        $this->assertSame('', $page->instance()->tableSearch);
        $this->assertSame(1, $page->instance()->getTablePage());
    }

    public function test_active_term_edit_exposes_load_default_and_preserves_protected_identity_and_origin(): void
    {
        $this->staff();
        $term = Term::factory()->create(['default_max_units' => 18]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        TermTeachingGridRow::factory()->create([
            'term_calendar_package_id' => $package->id,
            'day_of_week' => 1, 'starts_at' => '08:00:00', 'ends_at' => '17:00:00',
            'breaks' => [['starts_at' => '10:00:00', 'ends_at' => '10:30:00'], ['starts_at' => '12:00:00', 'ends_at' => '13:00:00']],
        ]);
        TermTeachingGridRow::factory()->create([
            'term_calendar_package_id' => $package->id,
            'day_of_week' => 4, 'starts_at' => '09:00:00', 'ends_at' => '15:00:00', 'breaks' => [],
        ]);
        $page = Livewire::withQueryParams(['viewTab' => 'resources', 'resourceView' => 'rooms'])->test(EditTerm::class, ['record' => $term->id])
            ->assertSee('Protected Term identity')->assertSee('Faculty teaching-load default');
        $this->assertSame('Faculty teaching-load default', $page->instance()->getTitle());
        $page->fillForm(['default_max_units' => -1])->call('save')->assertHasFormErrors(['default_max_units']);
        $page->fillForm(['default_max_units' => 21.5])->call('save')->assertHasNoFormErrors()
            ->assertRedirect(TermPlanningWorkbench::getUrl(['termId' => $term->id, 'viewTab' => 'resources', 'resourceView' => 'rooms']));
        $this->assertSame('21.50', $term->fresh()->default_max_units);
        $this->assertSame($term->label, $term->fresh()->label);
        $method = new \ReflectionMethod(EditTerm::class, 'handleRecordUpdate');
        try {
            $method->invoke($page->instance(), $term, ['label' => 'Tampered identity']);
            $this->fail('Activated identity update must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('label', $exception->errors());
        }
        $view = Livewire::withQueryParams(['viewTab' => 'resources', 'resourceView' => 'rooms'])->test(ViewTerm::class, ['record' => $term->id])
            ->assertSee('Monday')->assertSee('Thursday')
            ->assertSee('8:00 AM–10:00 AM')->assertSee('10:00 AM–10:30 AM')
            ->assertSee('10:30 AM–12:00 PM')->assertSee('12:00 PM–1:00 PM')
            ->assertSee('1:00 PM–5:00 PM')->assertSee('9:00 AM–3:00 PM');
        $this->assertArrayHasKey(
            TermPlanningWorkbench::getUrl(['termId' => $term->id, 'viewTab' => 'resources', 'resourceView' => 'rooms']),
            $view->instance()->getBreadcrumbs(),
        );
    }

    public function test_availability_request_names_missing_core_or_deadline_and_recording_is_separate(): void
    {
        $this->staff();
        $term = Term::factory()->create();
        Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
            ->assertSee('Activate the term calendar first before assigning faculty and rooms.')
            ->assertDontSee('Send reminder & due date');
        $this->unlockResourcesStep($term);
        $page = Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
            ->assertSee('Reply by:')
            ->assertSee('No due date set')
            ->assertSee('Load limit:')
            ->assertDontSee('Teaching calendar not active.')
            ->assertDontSee('Set a reply deadline')
            ->assertActionEnabled('sendAvailabilityReminder');
        Mail::fake();
        $page->callAction('sendAvailabilityReminder', ['faculty_user_ids' => [], 'due_at' => now()->addDays(3)->format('Y-m-d H:i:s')])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('faculty_availability_deadlines', ['term_id' => $term->id, 'authority_reference' => null]);
        Mail::assertNothingOutgoing();
        Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)->assertActionEnabled('sendAvailabilityReminder')->mountAction('sendAvailabilityReminder')
            ->assertMountedActionModalSee('Reply by')->assertMountedActionModalSee('Recipients');
    }

    #[TestWith([User::StaffRoleRegistrar])]
    #[TestWith([User::StaffRoleAcademicHead])]
    public function test_planning_empty_states_distinguish_missing_sources_from_search_and_respect_the_record_owner(string $role): void
    {
        $this->staff($role);
        $term = Term::factory()->create();
        $readOnly = $role === User::StaffRoleAcademicHead;

        if (! $readOnly) {
            TermCalendarPackage::factory()->for($term)->create([
                'state' => TermCalendarPackage::StateActive,
                'activated_at' => now(),
            ]);
        }

        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'classes'])->test(TermClasses::class)
            ->assertSee('No classes added for this term')
            ->assertSee($readOnly ? 'The Registrar adds student sections and loads classes for this term.' : 'Add student sections first, then load subjects from curriculum or add a class.')
            ->searchTable('zz-no-matching-course')
            ->assertSee('No matching classes')
            ->assertSee('Try another subject or clear the search and filters.')
            ->assertDontSee('No classes added for this term');

        Livewire::withQueryParams(['termId' => $term->id, 'classesView' => 'cohorts'])->test(TermClasses::class)
            ->assertSee('No student sections added for this term')
            ->assertSee($readOnly ? 'The Registrar adds student sections before linking classes.' : 'Add a student section before linking classes.')
            ->searchTable('zz-no-matching-section')
            ->assertSee('No matching student sections');

        $resourcesTerm = Term::factory()->create();
        if (! $readOnly) {
            $this->unlockResourcesStep($resourcesTerm);
        }

        foreach (['faculty' => ['No matching faculty', 'Try another name or clear the search.'], 'rooms' => ['No matching rooms', 'Try another code, name, or building, or clear the search.']] as $view => [$heading, $description]) {
            Livewire::withQueryParams(['termId' => $resourcesTerm->id, 'resourceView' => $view])->test(TermResources::class)
                ->searchTable('zz-no-matching-resource')
                ->assertSee($heading)->assertSee($description)
                ->assertDontSee('No teaching resources recorded');
        }

        if ($readOnly) {
            Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
                ->assertSee('The Registrar must activate the teaching calendar before faculty can submit availability.');
            TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
            Livewire::withQueryParams(['termId' => $term->id])->test(TermResources::class)
                ->assertSee('Reply by:')
                ->assertSee('No due date set')
                ->assertSee('Load limit:')
                ->assertDontSee('Teaching calendar not active.')
                ->assertDontSee('Send reminder & due date');
        }
    }

    private function unlockResourcesStep(Term $term): void
    {
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCohort::factory()->for($term)->create(['confirmed_at' => now()]);
        $offering = TermOffering::factory()->for($term)->create();
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'state' => Section::StateOpen,
            'confirmed_at' => now(),
        ]);
        $group = SectionDeliveryGroup::factory()->for($section, 'section')->create();
        SchedulingDemand::factory()->for($offering, 'termOffering')->for($group, 'sectionDeliveryGroup')->create();
    }

    private function staff(string $name = User::StaffRoleRegistrar): void
    {
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        $role = Role::findOrCreate($name, 'web');
        if ($name === User::StaffRoleRegistrar) {
            $role->givePermissionTo(Permission::findOrCreate('manage-schedules', 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->forceFill(['two_factor_recovery_codes_acknowledged_at' => now()])->save();
        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => $name]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
