<?php

namespace Tests\Feature;

use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Actions\StudentLifecycle\StudentLifecycleService;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Resources\GradeRosters\Pages\ViewGradeRoster;
use App\Mail\AcademicRecordChangedMail;
use App\Models\CalendarEvent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\OperationalEvent;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\FacultyGradeWork;
use App\Support\NavigationBadgeCounts;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

class FacultyClassGradesFixesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleFaculty, User::StaffRoleAcademicHead] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function a_returned_class_that_becomes_overdue_keeps_only_returned_results_editable(): void
    {
        $class = $this->gradedClass(students: 2);
        [$returnedRow, $unchangedRow] = $class['roster']->rows()->orderBy('id')->get()->all();
        app(ReturnGradeRoster::class)->execute($class['submitted'], $class['registrar'], 'Recheck the final exam.', [$returnedRow->id]);

        $this->closeGradeEntry($class['term']);
        $this->artisan('grades:mark-late-rosters')->assertSuccessful();

        $roster = $class['roster']->fresh();
        $this->assertSame(GradeRoster::StateLateNotSubmitted, $roster->state);
        $this->assertTrue(FacultyGradeWork::hasChangesRequested($roster));
        $this->assertSame([FacultyGradeWork::ReasonChangesRequested], array_column(app(FacultyGradeWork::class)->itemsFor($class['faculty']), 'reason'));
        $this->assertTrue(app(FacultyGradeWork::class)->itemsFor($class['faculty'])[0]['waiting_on_registrar']);
        $this->assertBellTitles($class['faculty'], ['Class returned for changes', 'Class grades are overdue']);

        $this->authorizeLateEntry($roster, $class['registrar']);
        $this->assertBellTitles($class['faculty'], ['Class returned for changes', 'Class grades are overdue', 'Late grade entry approved']);

        try {
            $this->saveGradeRosterDraft($roster, $class['faculty'], [$unchangedRow->id => ['final_result' => '1.00', 'inc_completion_note' => null]]);
            $this->fail('An unreturned result should stay locked after the class becomes overdue.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Only named returned rows may be changed.', $exception->getMessage());
        }

        $this->saveGradeRosterDraft($roster, $class['faculty'], [$returnedRow->id => ['final_result' => '2.50', 'inc_completion_note' => null]]);
        $this->assertSame('2.50', $returnedRow->fresh()->final_result);

        Livewire::withQueryParams(['roster' => $roster->id])->actingAs($class['faculty'])->test(FacultyGradeRoster::class)
            ->assertSet('needsChangesOnly', true)
            ->assertSet('tableFilters.result_status.value', 'needs_changes')
            ->assertSeeHtml('fi-ta-table')
            ->assertSee('Filters')
            ->assertSee('Changes requested by Registrar');
    }

    #[Test]
    public function a_student_withdrawal_keeps_the_class_list_current_for_the_teacher(): void
    {
        $class = $this->openClass(students: 2);
        $leaving = CourseEnrollment::query()->where('section_id', $class['section']->id)->orderBy('id')->firstOrFail()->enrollment;
        CalendarEvent::factory()->create([
            'term_id' => $class['term']->id,
            'process_key' => 'withdrawal',
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        app(StudentLifecycleService::class)->record([
            'student_profile_id' => $leaving->student_profile_id,
            'term_id' => $class['term']->id,
            'enrollment_id' => $leaving->id,
            'type' => StudentLifecycleChange::TypeWithdrawal,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar Director',
            'private_source_reference' => 'WITHDRAW-001',
            'reason' => 'Approved withdrawal.',
        ], $class['registrar']);

        $this->assertSame(1, $class['roster']->rows()->where('is_current_membership', true)->count());
        Livewire::withQueryParams(['roster' => $class['roster']->id])->actingAs($class['faculty'])->test(FacultyGradeRoster::class)
            ->assertSet('rosterEditable', true)
            ->assertDontSee('Class membership needs an update')
            ->assertSee('Students (1)');
    }

    #[Test]
    public function the_badge_queue_and_overview_share_one_needs_action_list(): void
    {
        $designated = $this->openClass(students: 1);
        $faculty = $designated['faculty'];

        $coTaught = $this->openClass(students: 1, term: $designated['term']);
        app(ManageTeachingAssignment::class)->addCoFaculty($coTaught['section'], $faculty, $coTaught['registrar'], 'CO-1');

        $earlierTerm = Term::factory()->create([
            'starts_on' => $designated['term']->starts_on->copy()->subYear(),
            'ends_on' => $designated['term']->starts_on->copy()->subYear()->addMonths(4),
            'state' => Term::StateActive,
        ]);
        $overdue = $this->openClass(students: 1, term: $earlierTerm, faculty: $faculty);
        $this->closeGradeEntry($earlierTerm);
        $overdue['roster']->update(['state' => GradeRoster::StateLateNotSubmitted]);

        $work = app(FacultyGradeWork::class);
        $items = collect($work->itemsFor($faculty))->keyBy('roster_id');

        $this->assertEqualsCanonicalizing([$designated['roster']->id, $overdue['roster']->id], $items->keys()->all());
        $this->assertSame(FacultyGradeWork::ReasonReadyToEnter, $items[$designated['roster']->id]['reason']);
        $this->assertSame(FacultyGradeWork::ReasonOverdue, $items[$overdue['roster']->id]['reason']);
        $this->assertTrue($items[$overdue['roster']->id]['waiting_on_registrar']);
        $this->assertSame(2, app(NavigationBadgeCounts::class)->facultyGradeRosterActionCount($faculty));

        $summary = $work->summaryFor($faculty);
        $this->assertSame(2, $summary['needs_action']);
        $this->assertSame('open', $summary['grade_window']['state']);

        Livewire::withQueryParams(['queue' => 'needs-action'])->actingAs($faculty)->test(FacultyGradeRoster::class)
            ->assertSee($designated['section']->code)
            ->assertSee($overdue['section']->code)
            ->assertSee('Waiting on Registrar to reopen grade entry')
            ->assertDontSee($coTaught['section']->code);
    }

    #[Test]
    public function faculty_emails_use_class_list_wording_and_buttons(): void
    {
        Mail::fake();
        $class = $this->gradedClass(students: 1);

        app(ReturnGradeRoster::class)->execute($class['submitted'], $class['registrar'], 'Recheck the final exam result.', [$class['roster']->rows()->value('id')]);

        Mail::assertQueued(AcademicRecordChangedMail::class, function (AcademicRecordChangedMail $mail) use ($class): bool {
            if ($mail->operationalEventType !== OperationalEvent::TypeGradeRosterReturnedEmail) {
                return false;
            }

            $this->assertSame(AcademicRecordChangedMail::AudienceFaculty, $mail->audience);
            $this->assertStringEndsWith('— Class returned for changes', $mail->envelope()->subject);
            $mail->assertSeeInHtml('Open Class list & grades');
            $mail->assertDontSeeInHtml('Student Academics');

            return $mail->hasTo($class['faculty']->email);
        });
    }

    #[Test]
    public function the_submission_reminder_is_sent_once_per_class_and_only_when_actionable(): void
    {
        $closed = $this->openClass(students: 1, gradeEntryOpen: false);
        $this->assertSame(0, $this->submissionReminders($closed['roster']));

        $open = $this->openClass(students: 1);
        $this->addStudent($open['section'], $open['term']);
        app(SynchronizeOfficialGradeRoster::class)->execute($open['section'], $open['registrar']);
        $this->addStudent($open['section'], $open['term']);
        app(SynchronizeOfficialGradeRoster::class)->execute($open['section'], $open['registrar']);

        $this->assertSame(3, $open['roster']->rows()->where('is_current_membership', true)->count());
        $this->assertSame(1, $this->submissionReminders($open['roster']));
    }

    #[Test]
    public function reassignment_notifies_both_teachers_and_late_entry_can_open_a_closed_draft(): void
    {
        $class = $this->openClass(students: 1);
        $outgoing = $class['faculty'];
        $incoming = $this->staff(User::StaffRoleFaculty);
        $this->closeGradeEntry($class['term']);

        app(ManageTeachingAssignment::class)->designate($class['section'], $incoming, $class['registrar'], 'TAKEOVER-1');

        $this->assertBellTitles($incoming, ['You’re now teaching a class']);
        $this->assertBellTitles($outgoing, ['Class moved to another teacher']);

        $roster = $class['roster']->fresh();
        $this->assertSame(GradeRoster::StateDraft, $roster->state);
        $this->assertTrue(app(AuthorizeLateGradeEncoding::class)->eligible($roster));
        $this->authorizeLateEntry($roster, $class['registrar']);

        Livewire::withQueryParams(['roster' => $roster->id])->actingAs($incoming)->test(FacultyGradeRoster::class)
            ->assertSet('rosterEditable', true);
    }

    #[Test]
    public function a_save_after_grade_entry_closes_offers_reload_instead_of_retry(): void
    {
        $class = $this->openClass(students: 1);
        $page = Livewire::withQueryParams(['roster' => $class['roster']->id])->actingAs($class['faculty'])->test(FacultyGradeRoster::class);
        $key = array_key_first($page->get('data.rows'));

        $this->closeGradeEntry($class['term']);

        $page->set('data.rows.'.$key.'.final_result', '2.00')
            ->assertSet('draftSaveBlocked', true)
            ->assertSet('rosterEditable', false)
            ->assertSet('draftSaveError', 'Grade entry has closed, so your latest change wasn’t saved. Reload to see the class as it is now.')
            ->assertSee('Reload class')
            ->assertDontSee('Retry save');
        $this->assertNull($class['roster']->rows()->value('final_result'));
    }

    #[Test]
    public function submit_states_the_consequence_and_handles_repeat_and_invalid_submissions(): void
    {
        $class = $this->openClass(students: 1);
        $first = Livewire::withQueryParams(['roster' => $class['roster']->id])->actingAs($class['faculty'])->test(FacultyGradeRoster::class);
        $second = Livewire::withQueryParams(['roster' => $class['roster']->id])->actingAs($class['faculty'])->test(FacultyGradeRoster::class);
        $key = array_key_first($first->get('data.rows'));

        $first->set('data.rows.'.$key.'.final_result', 'INC')
            ->callAction('submit')
            ->assertNotified('Class grades were not submitted');
        $this->assertSame(GradeRoster::StateDraft, $class['roster']->fresh()->state);

        $first->set('data.rows.'.$key.'.final_result', '1.50')->mountAction('submit');
        $confirmation = (string) $first->instance()->getMountedAction()->getModalDescription();
        $this->assertStringContainsString(e('After you submit, you can’t change these results unless the Registrar returns the class.'), $confirmation);
        $this->assertStringContainsString(e('You’ll be notified if anything is returned.'), $confirmation);
        $first->callMountedAction()->assertNotified('Class grades submitted for Registrar review');

        $second->callAction('submit')->assertNotified('This class was already submitted');
        $this->assertSame(1, $class['roster']->fresh()->current_version_number);
    }

    #[Test]
    public function grade_entry_opening_is_announced_once_per_faculty_per_term(): void
    {
        $class = $this->openClass(students: 1);

        $this->artisan('grades:notify-grade-entry-open')->assertSuccessful();
        $this->artisan('grades:notify-grade-entry-open')->assertSuccessful();

        $this->assertBellTitles($class['faculty'], ['Grade entry is open']);
        $this->assertSame(1, $this->submissionReminders($class['roster']));
    }

    #[Test]
    public function faculty_opening_the_registrar_class_record_are_sent_to_class_list_and_grades(): void
    {
        $class = $this->openClass(students: 1);

        Livewire::actingAs($class['faculty'])->test(ViewGradeRoster::class, ['record' => $class['roster']->id])
            ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));
        Livewire::actingAs($class['registrar'])->test(ViewGradeRoster::class, ['record' => $class['roster']->id])
            ->assertSuccessful()
            ->assertNoRedirect();
    }

    /**
     * @return array{registrar: User, faculty: User, term: Term, section: Section, roster: GradeRoster}
     */
    private function openClass(int $students, ?Term $term = null, ?User $faculty = null, bool $gradeEntryOpen = true): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty ??= $this->staff(User::StaffRoleFaculty);
        $term ??= Term::factory()->create([
            'starts_on' => now()->subMonths(3)->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'state' => Term::StateActive,
        ]);
        $specification = CourseSpecification::factory()->create([
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => CurriculumEntry::factory()->create(['course_specification_id' => $specification->id])->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen]);

        for ($index = 0; $index < $students; $index++) {
            $this->addStudent($section, $term);
        }

        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        $package->windows()->firstOrCreate(['window_type' => TermCalendarWindow::TypeGradeEntry], [
            'opens_on' => $gradeEntryOpen ? now()->subDay()->toDateString() : now()->addWeek()->toDateString(),
            'closes_on' => $gradeEntryOpen ? now()->addWeek()->toDateString() : now()->addWeeks(2)->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'ASSIGN-'.$section->id);
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);

        return compact('registrar', 'faculty', 'term', 'section', 'roster');
    }

    /**
     * @return array{registrar: User, faculty: User, term: Term, section: Section, roster: GradeRoster, submitted: GradeRoster}
     */
    private function gradedClass(int $students): array
    {
        $class = $this->openClass($students);
        $results = $class['roster']->rows->mapWithKeys(fn ($row): array => [$row->id => ['final_result' => '2.00', 'inc_completion_note' => null]])->all();
        $this->saveGradeRosterDraft($class['roster'], $class['faculty'], $results);
        $class['submitted'] = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);

        return $class;
    }

    private function addStudent(Section $section, Term $term): void
    {
        $student = StudentProfile::factory()->create(['lifecycle_status' => StudentProfile::LifecycleActive]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
            'officially_enrolled_at' => now(),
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
    }

    private function closeGradeEntry(Term $term): void
    {
        TermCalendarWindow::query()
            ->where('window_type', TermCalendarWindow::TypeGradeEntry)
            ->whereHas('package', fn ($package) => $package->where('term_id', $term->id))
            ->update(['opens_on' => now()->subWeeks(2)->toDateString(), 'closes_on' => now()->subDays(2)->toDateString()]);
    }

    private function authorizeLateEntry(GradeRoster $roster, User $registrar): LateGradeAuthorization
    {
        return app(AuthorizeLateGradeEncoding::class)->execute(
            $roster,
            LateGradeAuthorization::PeriodFinal,
            Carbon::now()->subHour(),
            Carbon::now()->addDays(3),
            'Approved late entry.',
            $registrar,
        );
    }

    private function submissionReminders(GradeRoster $roster): int
    {
        return OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeGradeSubmissionRequiredEmail)
            ->where('related_record_id', $roster->id)
            ->count();
    }

    /** @param list<string> $titles */
    private function assertBellTitles(User $user, array $titles): void
    {
        $this->assertEqualsCanonicalizing($titles, $user->notifications()->get()->map(fn ($notification): string => (string) data_get($notification->data, 'title'))->all());
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['grade-fixes-code']);

        return $user;
    }
}
