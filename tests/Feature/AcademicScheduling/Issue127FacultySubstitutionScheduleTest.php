<?php

namespace Tests\Feature\AcademicScheduling;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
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
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Issue127FacultySubstitutionScheduleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame(config('database.test_database'), DB::connection()->getDatabaseName());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function leaving_faculty_sees_temporary_substitution_on_week_tiles_list_rows_modal_overview_and_print(): void
    {
        $fixture = $this->createPublishedScheduleFixture();
        $leavingFaculty = $fixture['leavingFaculty'];
        $substituteFaculty = $fixture['substituteFaculty'];
        $term = $fixture['term'];
        $timetable = $fixture['timetable'];
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));

        $sub = FacultySubstitution::query()->create([
            'term_id' => $term->id,
            'published_timetable_version_id' => $timetable->id,
            'section_id' => $fixture['sectionA']->id,
            'original_faculty_user_id' => $leavingFaculty->id,
            'substitute_faculty_user_id' => $substituteFaculty->id,
            'starts_on' => $today->toDateString(),
            'ends_on' => $today->toDateString(),
            'reason' => 'Approved medical leave',
            'status' => FacultySubstitution::StatusActive,
            'created_by' => $fixture['registrar']->id,
        ]);

        $shortDate = FacultySchedule::shortSubstitutionDateRange($sub);
        $fullDate = $sub->dateRangeLabel();
        $subName = (string) $substituteFaculty->name;

        // FAC-002 Week view (even with hide-faculty enabled): substituted tile gets distinct class + badge + Sub line,
        // while non-substituted class keeps regular non-substitution tile markup.
        $weekPage = Livewire::actingAs($leavingFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'week'])
            ->assertSee('Covered by sub')
            ->assertSee('Sub: '.$subName.' · '.$shortDate)
            ->assertSeeHtml('is-substitution')
            ->assertSeeHtml('data-substitution="true"')
            ->assertSeeHtml('data-substitution-role="leaving"')
            ->assertSeeHtml('tala-timetable-sub-badge');

        // Confirm Section B tile has no substitution attribute on its button.
        $weekHtml = $weekPage->html();
        $this->assertMatchesRegularExpression(
            '/data-meeting-id="'.preg_quote((string) $fixture['meetingA']->id, '/').'"[^>]*data-substitution="true"/',
            $weekHtml,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/data-meeting-id="'.preg_quote((string) $fixture['meetingB']->id, '/').'"[^>]*data-substitution="true"/',
            $weekHtml,
        );

        // FAC-002 List view: shows Covered by sub badge, Sub summary line, and row highlight class.
        Livewire::actingAs($leavingFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'list'])
            ->assertSee('Covered by sub')
            ->assertSee('Sub: '.$subName.' · '.$shortDate)
            ->assertSeeHtml('tala-faculty-list-substitution');

        // FAC-002 Meeting Details modal: shows substitute name, dates, and reason.
        $weekPage->call('mountAction', 'viewMeeting', [], ['table' => true, 'recordKey' => (string) $fixture['meetingA']->id])
            ->assertSet('mountedActions.0.name', 'viewMeeting');
        $modalHtml = $weekPage->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('tala-meeting-substitution-callout', $modalHtml);
        $this->assertStringContainsString('Covered by sub', $modalHtml);
        $this->assertStringContainsString($subName, $modalHtml);
        $this->assertStringContainsString($fullDate, $modalHtml);
        $this->assertStringContainsString('Approved medical leave', $modalHtml);

        // FAC-000 Overview: enriched weekly tile shows substitution badge and Sub line.
        Livewire::actingAs($leavingFaculty)
            ->test(FacultyOverview::class, ['termId' => $term->id])
            ->assertSee('Covered by sub')
            ->assertSee('Sub: '.$subName.' · '.$shortDate)
            ->assertSeeHtml('is-substitution');

        // Official Schedule Print: includes Notes column with leaving-faculty substitution details.
        $this->actingAs($leavingFaculty)
            ->get(route('faculty.schedule.print', ['timetable_version' => $timetable->id]))
            ->assertOk()
            ->assertSee('Notes')
            ->assertSee('Covered by sub: '.$subName.' ('.$fullDate.')');
    }

    #[Test]
    public function substitute_faculty_with_zero_base_classes_sees_substituted_classes_and_cannot_file_leave_on_them(): void
    {
        $fixture = $this->createPublishedScheduleFixture();
        $leavingFaculty = $fixture['leavingFaculty'];
        $substituteFaculty = $fixture['substituteFaculty'];
        $term = $fixture['term'];
        $timetable = $fixture['timetable'];
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));

        $sub = FacultySubstitution::query()->create([
            'term_id' => $term->id,
            'published_timetable_version_id' => $timetable->id,
            'section_id' => $fixture['sectionA']->id,
            'original_faculty_user_id' => $leavingFaculty->id,
            'substitute_faculty_user_id' => $substituteFaculty->id,
            'starts_on' => $today->addDay()->toDateString(),
            'ends_on' => $today->addDays(2)->toDateString(),
            'reason' => 'Official seminar attendance',
            'status' => FacultySubstitution::StatusActive,
            'created_by' => $fixture['registrar']->id,
        ]);

        $shortDate = FacultySchedule::shortSubstitutionDateRange($sub);
        $fullDate = $sub->dateRangeLabel();
        $leavingName = (string) $leavingFaculty->name;

        // Substitute has 0 regular base classes — must NOT see "No classes for you this term".
        $weekPage = Livewire::actingAs($substituteFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'week'])
            ->assertDontSee('No classes for you this term')
            ->assertSee($fixture['courseA']->code)
            ->assertSee('Substituting')
            ->assertSee('Substituting for '.$leavingName.' · '.$shortDate)
            ->assertSeeHtml('is-substitution')
            ->assertSeeHtml('data-substitution="true"')
            ->assertSeeHtml('data-substitution-role="substitute"')
            ->assertActionHidden('reportUnavailable');

        // Substitute can inspect substituted meeting details modal.
        $weekPage->call('mountAction', 'viewMeeting', [], ['table' => true, 'recordKey' => (string) $fixture['meetingA']->id])
            ->assertSet('mountedActions.0.name', 'viewMeeting');
        $modalHtml = $weekPage->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Substituting', $modalHtml);
        $this->assertStringContainsString($leavingName, $modalHtml);
        $this->assertStringContainsString('Original teacher', $modalHtml);
        $this->assertStringContainsString($fullDate, $modalHtml);

        // Substitute List view includes substituted meeting with coverage badge & row class.
        Livewire::actingAs($substituteFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'list'])
            ->assertDontSee('No classes for you this term')
            ->assertSee('Substituting')
            ->assertSee('Substituting for '.$leavingName.' · '.$shortDate)
            ->assertSeeHtml('tala-faculty-list-substitution');

        // Substitute FAC-000 Overview includes substituted meeting and does NOT show empty state.
        Livewire::actingAs($substituteFaculty)
            ->test(FacultyOverview::class, ['termId' => $term->id])
            ->assertDontSee('No classes for you this term')
            ->assertSee($fixture['courseA']->code)
            ->assertSee('Substituting')
            ->assertSee('Substituting for '.$leavingName.' · '.$shortDate)
            ->assertSeeHtml('is-substitution');

        // Official Schedule Print works even without regular base classes (with and without explicit timetable_version).
        $this->actingAs($substituteFaculty)
            ->get(route('faculty.schedule.print', ['timetable_version' => $timetable->id]))
            ->assertOk()
            ->assertSee($fixture['courseA']->code)
            ->assertSee('Substituting for '.$leavingName.' ('.$fullDate.')');

        $this->actingAs($substituteFaculty)
            ->get(route('faculty.schedule.print'))
            ->assertOk()
            ->assertSee($fixture['courseA']->code)
            ->assertSee('Substituting for '.$leavingName.' ('.$fullDate.')');

        // When the substitute DOES have 1 own base class, Report unable to teach ONLY lists their own base class.
        $ownSection = $this->addBaseClassForFaculty($fixture, $substituteFaculty, 'SUB-OWN-1', 'Own Substitute Subject', 'BSIT-2A', 3, '13:00:00', '14:30:00');
        $pageWithOwnClass = Livewire::actingAs($substituteFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'week'])
            ->assertActionVisible('reportUnavailable');

        $pageWithOwnClass->call('mountAction', 'reportUnavailable');
        $actionFormData = $pageWithOwnClass->get('mountedActions.0.data');
        $selectedSectionIds = array_values(array_map('intval', $actionFormData['section_ids'] ?? []));
        $this->assertSame([$ownSection->id], $selectedSectionIds);
        $this->assertNotContains($fixture['sectionA']->id, $selectedSectionIds);
    }

    #[Test]
    public function ended_or_expired_substitutions_disappear_from_substitute_schedule_and_clear_leaving_styling(): void
    {
        $fixture = $this->createPublishedScheduleFixture();
        $leavingFaculty = $fixture['leavingFaculty'];
        $substituteFaculty = $fixture['substituteFaculty'];
        $term = $fixture['term'];
        $timetable = $fixture['timetable'];
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));

        $sub = FacultySubstitution::query()->create([
            'term_id' => $term->id,
            'published_timetable_version_id' => $timetable->id,
            'section_id' => $fixture['sectionA']->id,
            'original_faculty_user_id' => $leavingFaculty->id,
            'substitute_faculty_user_id' => $substituteFaculty->id,
            'starts_on' => $today->subDays(3)->toDateString(),
            'ends_on' => $today->subDay()->toDateString(),
            'reason' => 'Past leave',
            'status' => FacultySubstitution::StatusActive,
            'created_by' => $fixture['registrar']->id,
        ]);

        // Expired substitution: substitute sees empty state, leaving sees normal non-substitution tile.
        Livewire::actingAs($substituteFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee('No classes for you this term')
            ->assertDontSee($fixture['courseA']->code);

        Livewire::actingAs($substituteFaculty)
            ->test(FacultyOverview::class, ['termId' => $term->id])
            ->assertSee('No classes for you this term')
            ->assertDontSee($fixture['courseA']->code);

        $this->actingAs($substituteFaculty)
            ->get(route('faculty.schedule.print', ['timetable_version' => $timetable->id]))
            ->assertOk()
            ->assertDontSee($fixture['courseA']->code);

        Livewire::actingAs($leavingFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee($fixture['courseA']->code)
            ->assertDontSee('Covered by sub')
            ->assertDontSeeHtml('data-substitution="true"');

        // Active date range but manually ended early: also cleared immediately.
        $sub->update([
            'starts_on' => $today->toDateString(),
            'ends_on' => $today->addDays(2)->toDateString(),
            'status' => FacultySubstitution::StatusEnded,
            'ended_early_at' => now(),
            'ended_by' => $fixture['registrar']->id,
        ]);

        Livewire::actingAs($substituteFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee('No classes for you this term')
            ->assertDontSee($fixture['courseA']->code);

        Livewire::actingAs($leavingFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertDontSee('Covered by sub')
            ->assertDontSeeHtml('data-substitution="true"');
    }

    #[Test]
    public function permanent_takeover_is_removed_from_leaving_faculty_and_uses_normal_styling_for_new_teacher(): void
    {
        $fixture = $this->createPublishedScheduleFixture();
        $leavingFaculty = $fixture['leavingFaculty'];
        $newFaculty = $fixture['substituteFaculty'];
        $term = $fixture['term'];
        $timetable = $fixture['timetable'];

        // Simulate permanent takeover of Section A (no active FacultySubstitution row).
        $fixture['meetingA']->update(['faculty_user_id' => $newFaculty->id]);
        PublishedTimetableMeeting::query()
            ->where('published_timetable_version_id', $timetable->id)
            ->where('section_id', $fixture['sectionA']->id)
            ->update(['faculty_user_id' => $newFaculty->id]);

        // Leaving faculty no longer has Section A on schedule or print.
        Livewire::actingAs($leavingFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertDontSee($fixture['courseA']->code)
            ->assertSee($fixture['courseB']->code);

        $this->actingAs($leavingFaculty)
            ->get(route('faculty.schedule.print', ['timetable_version' => $timetable->id]))
            ->assertOk()
            ->assertDontSee($fixture['courseA']->code)
            ->assertSee($fixture['courseB']->code);

        // New teacher sees Section A with normal LEC styling (no is-substitution class or badge).
        Livewire::actingAs($newFaculty)
            ->test(FacultySchedule::class, ['termId' => $term->id, 'scheduleView' => 'week'])
            ->assertSee($fixture['courseA']->code)
            ->assertDontSee('Substituting')
            ->assertDontSeeHtml('data-substitution="true"')
            ->assertDontSeeHtml('is-substitution');
    }

    #[Test]
    public function timetable_stylesheet_defines_zero_blue_substitution_tokens_for_light_dark_weekly_and_list_views(): void
    {
        $css = file_get_contents(resource_path('css/tala-timetable.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('--tala-meeting-accent-sub:', $css);
        $this->assertStringContainsString('.tala-timetable-meeting.is-substitution', $css);
        $this->assertStringContainsString('.dark .tala-timetable-meeting.is-substitution', $css);
        $this->assertStringContainsString('.tala-timetable-mobile-meeting.is-substitution', $css);
        $this->assertStringContainsString('.tala-timetable-sub-badge', $css);
        $this->assertStringContainsString('border: 1.5px dashed', $css);
    }

    private function staff(string $role, ?string $name = null): User
    {
        $roleRecord = Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        if ($role === User::StaffRoleRegistrar) {
            $roleRecord->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'manage-schedules', 'guard_name' => 'web']));
        }

        $attributes = ['status' => User::StatusActive];
        if ($name !== null) {
            $parts = explode(' ', trim($name));
            $attributes['first_name'] = $parts[0];
            $attributes['last_name'] = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : $parts[0];
            $attributes['middle_name'] = null;
        }

        $user = User::factory()->create($attributes);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['issue127-sub-code']);

        return $user;
    }

    /** @return array<string, mixed> */
    private function createPublishedScheduleFixture(): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar, 'Registrar QA');
        $leavingFaculty = $this->staff(User::StaffRoleFaculty, 'Cecille V. Olimberio');
        $substituteFaculty = $this->staff(User::StaffRoleFaculty, 'Angie G. Remogat');

        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $term = Term::factory()->create([
            'state' => Term::StateActive,
            'starts_on' => $today->subMonth()->toDateString(),
            'ends_on' => $today->addMonths(3)->toDateString(),
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create();
        foreach ([1, 2, 3, 4, 5] as $day) {
            $package->teachingGridRows()->create([
                'day_of_week' => $day,
                'starts_at' => '08:00:00',
                'ends_at' => '17:00:00',
                'breaks' => [['starts_at' => '12:00:00', 'ends_at' => '13:00:00']],
            ]);
        }
        $package = app(ActivateTermCalendarPackage::class)->execute($package, $registrar);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $room = Room::factory()->create(['code' => 'RM-201']);

        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => $registrar->id,
            'input_snapshot' => ['scheduling_demands' => []],
            'input_hash' => hash('sha256', 'issue127-sub-'.uniqid()),
            'solver_version' => 'issue127-test',
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);

        $timetable = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'authority_reference' => 'ISSUE127-SUB-OFFICIAL',
            'publication_reason' => 'Issue 127 substitution schedule visibility test.',
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'issue127-timetable-'.$run->id),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);

        $fixture = compact('registrar', 'leavingFaculty', 'substituteFaculty', 'term', 'package', 'program', 'curriculum', 'room', 'run', 'timetable');

        $classA = $this->createPublishedClass($fixture, $leavingFaculty, 'HMX1206', 'Food and Beverage Operations', 'BSHM-1A', 1, '08:00:00', '10:00:00');
        $classB = $this->createPublishedClass($fixture, $leavingFaculty, 'ACCT103', 'Financial Accounting', 'BSA-1A', 2, '10:00:00', '11:30:00');

        FacultyQualification::factory()->for($substituteFaculty, 'faculty')->for($classA['course'])->create();

        return [
            ...$fixture,
            'courseA' => $classA['course'],
            'sectionA' => $classA['section'],
            'meetingA' => $classA['meeting'],
            'courseB' => $classB['course'],
            'sectionB' => $classB['section'],
            'meetingB' => $classB['meeting'],
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{course: Course, section: Section, meeting: SectionMeeting}
     */
    private function createPublishedClass(
        array $fixture,
        User $faculty,
        string $courseCode,
        string $courseTitle,
        string $sectionCode,
        int $dayOfWeek,
        string $startsAt,
        string $endsAt,
    ): array {
        $course = Course::factory()->create(['code' => $courseCode]);
        $specification = CourseSpecification::factory()->for($course)->create([
            'title' => $courseTitle,
            'state' => CourseSpecification::StateActive,
            'allowed_modalities' => [TermOffering::ModalityFaceToFace],
        ]);
        $component = CourseComponent::factory()->for($specification)->create();
        $entry = CurriculumEntry::factory()->for($fixture['curriculum'])->for($specification, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($fixture['term'])->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StateScheduled,
            'expected_count' => 30,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'code' => $sectionCode,
            'capacity' => 30,
            'state' => Section::StateOpen,
        ]);
        $group = SectionDeliveryGroup::factory()->for($section)->create([
            'expected_count' => 30,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        FacultyQualification::factory()->for($faculty, 'faculty')->for($course)->create();
        $demand = SchedulingDemand::factory()->for($offering)->for($component)->for($group)->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'validation_state' => SchedulingDemand::ValidationReadyForReview,
        ]);

        $meeting = SectionMeeting::query()->create([
            'schedule_run_id' => $fixture['run']->id,
            'published_timetable_version_id' => $fixture['timetable']->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => $fixture['room']->id,
            'day_of_week' => $dayOfWeek,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
            'published_at' => now(),
        ]);

        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $fixture['timetable']->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'faculty_user_id' => $faculty->id,
            'room_id' => $fixture['room']->id,
            'meeting_sequence' => 1,
            'day_of_week' => $dayOfWeek,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $fixture['room']->code,
        ]);

        return compact('course', 'section', 'meeting');
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function addBaseClassForFaculty(
        array $fixture,
        User $faculty,
        string $courseCode,
        string $courseTitle,
        string $sectionCode,
        int $dayOfWeek,
        string $startsAt,
        string $endsAt,
    ): Section {
        return $this->createPublishedClass(
            $fixture,
            $faculty,
            $courseCode,
            $courseTitle,
            $sectionCode,
            $dayOfWeek,
            $startsAt,
            $endsAt,
        )['section'];
    }
}
