<?php

namespace Tests\Feature\AcademicScheduling;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Scheduling\FacultyAvailabilityChangeRequestService;
use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\MyAvailability;
use App\Filament\Pages\TermPlanningWorkbench;
use App\Models\FacultyAvailabilityChangeRequest;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FacultyAvailabilityRefinementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function one_click_day_presets_fill_school_hours_and_save_as_teaching_windows(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = $this->activePackage($registrar);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $package->term_id])
            ->set('availabilityMode', FacultyAvailabilityDeclaration::ModeWindows)
            ->call('setDayPreset', 1, 'morning')
            ->assertSet('dayWindows.1', [['start_time' => '08:00', 'end_time' => '12:00']])
            ->call('setDayPreset', 1, 'afternoon')
            ->assertSet('dayWindows.1', [['start_time' => '12:00', 'end_time' => '17:00']])
            ->call('setDayPreset', 3, 'all')
            ->assertSet('dayWindows.3', [['start_time' => '08:00', 'end_time' => '17:00']])
            ->call('setDayPreset', 3, 'off')
            ->assertNotSet('enabledDays.3', true)
            ->call('setDayPreset', 3, 'custom')
            ->assertSee('Add another time')
            ->call('saveAvailability')
            ->assertHasNoErrors();

        $saved = FacultyAvailabilityDeclaration::query()
            ->where('term_id', $package->term_id)
            ->where('faculty_user_id', $faculty->id)
            ->sole();

        $this->assertSame([
            ['day_of_week' => 1, 'start_time' => '12:00', 'end_time' => '17:00'],
            ['day_of_week' => 3, 'start_time' => '08:00', 'end_time' => '17:00'],
        ], $saved->normalizedTeachingWindows());
    }

    #[Test]
    public function after_publication_a_teacher_sends_a_change_request_that_registrars_are_notified_about(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = $this->activePackage($registrar);
        $term = Term::query()->findOrFail($package->term_id);
        $this->declareAnyTime($term, $faculty);
        $this->publishTimetable($term, $registrar);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertSee('Need a change?')
            ->assertDontSee('Save changes')
            ->set('changeRequestMessage', 'no')
            ->call('submitChangeRequest')
            ->assertHasErrors('changeRequestMessage')
            ->set('changeRequestMessage', 'I can no longer teach on Saturdays from January.')
            ->call('submitChangeRequest')
            ->assertHasNoErrors()
            ->assertSee('Waiting for the Registrar');

        $request = FacultyAvailabilityChangeRequest::query()->sole();
        $this->assertTrue($request->isOpen());
        $this->assertSame('I can no longer teach on Saturdays from January.', $request->message);
        $this->assertTrue($registrar->notifications()->get()->contains(
            fn ($notification): bool => str_contains((string) ($notification->data['title'] ?? ''), 'asked to change their availability'),
        ));
        $this->assertSame((int) $request->id, (int) app(FacultyAvailabilityStatusProjection::class)
            ->forTerm($term)['all_faculty_rows'][$faculty->id]['change_request']->id);
    }

    #[Test]
    public function a_registrar_availability_update_closes_the_open_request(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = $this->activePackage($registrar);
        $term = Term::query()->findOrFail($package->term_id);
        $this->declareAnyTime($term, $faculty);
        $this->publishTimetable($term, $registrar);
        app(FacultyAvailabilityChangeRequestService::class)->submit($term, $faculty, 'Please remove Monday mornings.');

        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            term: $term,
            faculty: $faculty,
            actor: $registrar,
            correctionReason: 'Teacher asked to drop Monday mornings.',
            availabilityMode: FacultyAvailabilityDeclaration::ModeWindows,
            teachingWindows: [['day_of_week' => 1, 'start_time' => '13:00', 'end_time' => '17:00']],
        );

        $request = FacultyAvailabilityChangeRequest::query()->sole();
        $this->assertFalse($request->isOpen());
        $this->assertSame(FacultyAvailabilityChangeRequest::OutcomeUpdated, $request->outcome);
        $this->assertSame((int) $registrar->id, (int) $request->closed_by);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertSee('Change request resolved')
            ->assertSee('Updated by the Registrar');
    }

    #[Test]
    public function declining_needs_a_reply_and_the_teacher_is_notified(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = $this->activePackage($registrar);
        $term = Term::query()->findOrFail($package->term_id);
        $service = app(FacultyAvailabilityChangeRequestService::class);
        $service->submit($term, $faculty, 'Please free my Fridays.');

        try {
            $service->close($term, $faculty, $registrar, FacultyAvailabilityChangeRequest::OutcomeDeclined, '  ');
            $this->fail('A decline without a reply should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reply', $exception->errors());
        }

        $service->close($term, $faculty, $registrar, FacultyAvailabilityChangeRequest::OutcomeDeclined, 'Your Friday classes cannot move this term.');

        $this->assertNull($service->openRequest($term, $faculty));
        $this->assertTrue($faculty->notifications()->get()->contains(
            fn ($notification): bool => str_contains((string) ($notification->data['body'] ?? ''), 'Your Friday classes cannot move this term.'),
        ));

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertDontSee('Waiting for the Registrar');

        // Post-publication locked page also surfaces the declined reply explicitly.
        $this->declareAnyTime($term, $faculty);
        $this->publishTimetable($term, $registrar);

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertDontSee('Waiting for the Registrar')
            ->assertSee('Request declined')
            ->assertSee('Your Friday classes cannot move this term.');
    }

    #[Test]
    public function a_teacher_without_classes_is_told_the_timetable_is_already_published(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = $this->activePackage($registrar);
        $term = Term::query()->findOrFail($package->term_id);

        Livewire::actingAs($faculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee('Your schedule is not published yet')
            ->assertDontSee('No classes for you this term');

        $this->publishTimetable($term, $registrar);

        Livewire::actingAs($faculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee('No classes for you this term')
            ->assertDontSee('Your schedule is not published yet');

        Livewire::actingAs($faculty)
            ->test(FacultyOverview::class, ['termId' => $term->id])
            ->assertSee('No classes for you this term')
            ->assertDontSee('Schedule not published yet');
    }

    #[Test]
    public function publishing_warns_only_about_teachers_who_never_replied(): void
    {
        $names = TermPlanningWorkbench::unresponsiveFacultyNames([
            1 => ['name' => 'Ana Silent', 'in_term' => true, 'declaration' => null, 'registrar_not_teaching' => false],
            2 => ['name' => 'Ben Replied', 'in_term' => true, 'declaration' => new FacultyAvailabilityDeclaration, 'registrar_not_teaching' => false],
            3 => ['name' => 'Cara Excluded', 'in_term' => true, 'declaration' => null, 'registrar_not_teaching' => true],
            4 => ['name' => 'Dan Unqualified', 'in_term' => false, 'declaration' => null, 'registrar_not_teaching' => false],
        ]);

        $this->assertSame(['Ana Silent'], $names);
    }

    private function declareAnyTime(Term $term, User $faculty): void
    {
        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            term: $term,
            faculty: $faculty,
            actor: $faculty,
            availabilityMode: FacultyAvailabilityDeclaration::ModeAnyApproved,
        );
    }

    private function publishTimetable(Term $term, User $registrar): void
    {
        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => $registrar->id,
            'input_snapshot' => [],
            'input_hash' => hash('sha256', 'refinement-'.uniqid()),
            'solver_version' => 'test',
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);

        PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'authority_reference' => 'REFINEMENT',
            'publication_reason' => 'Change request test',
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'refinement-version-'.uniqid()),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
    }

    private function staff(string $role): User
    {
        $roleRecord = Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        if ($role === User::StaffRoleRegistrar) {
            $roleRecord->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'manage-schedules', 'guard_name' => 'web']));
        }

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['refinement-code']);

        return $user;
    }

    private function activePackage(User $registrar): TermCalendarPackage
    {
        $package = TermCalendarPackage::factory()->create();
        foreach ([1, 3] as $day) {
            $package->teachingGridRows()->create([
                'day_of_week' => $day,
                'starts_at' => '08:00:00',
                'ends_at' => '17:00:00',
                'breaks' => [],
            ]);
        }

        return app(ActivateTermCalendarPackage::class)->execute($package, $registrar);
    }
}
