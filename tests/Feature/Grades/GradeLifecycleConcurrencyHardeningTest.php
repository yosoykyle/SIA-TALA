<?php

namespace Tests\Feature\Grades;

use App\Actions\Enrollment\ApplyRegistrationAdjustment;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\FinalizeOfficialEnrollment;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordRegistrationAdjustmentFinanceConfirmation;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Grades\AmendIncDeadline;
use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Grades\CurrentClassRosterOutput;
use App\Actions\Grades\GradeRosterLockedException;
use App\Actions\Grades\IncDeadlineService;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Actions\StudentLifecycle\StudentLifecycleService;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\ImportClassGrades;
use App\Filament\Resources\GradeRosters\Pages\ViewGradeRoster;
use App\Filament\Resources\GradeRosters\RelationManagers\RowsRelationManager;
use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\CorVersion;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentAdjustment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\GradeRosterVersion;
use App\Models\IncDeadlineAmendment;
use App\Models\LateGradeAuthorization;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationAdjustmentFinanceConfirmation;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

final class GradeLifecycleConcurrencyHardeningTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleFaculty, User::StaffRoleAcademicHead] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function late_enrollment_finalization_rejects_sections_whose_grade_roster_is_already_released(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $releasedSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $draftSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);

        // Seed Student 1 in releasedSection and release official grades.
        $existingStudent = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($existingStudent, $term, $releasedSection, $timetable);
        $releasedRoster = app(SynchronizeOfficialGradeRoster::class)->execute($releasedSection, $registrar);
        $row = $releasedRoster->rows()->sole();
        $this->saveGradeRosterDraft($releasedRoster, $faculty, [
            $row->id => ['final_result' => '1.75', 'inc_completion_note' => null],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($releasedRoster->fresh(), $faculty);
        app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar);
        $this->assertSame(GradeRoster::StateReleased, $releasedRoster->fresh()->state);

        // Prepare Student 2 (ready, confirmed, paid) targeting both draftSection and releasedSection.
        $lateStudent = $this->studentProfile($program, $curriculum);
        $lateCase = $this->startedContinuingCase($lateStudent, $term, $lateStudent->user);
        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $lateCase,
            $registrar,
            [$draftSection->id, $releasedSection->id],
            $lateCase->lock_version,
        );
        app(PlaceRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        $this->recordZeroFeeAssessment($lateCase, $accounting);
        app(IssueRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        app(ConfirmRegistrationProposal::class)->execute($proposal->fresh(), $lateStudent->user);

        try {
            app(FinalizeOfficialEnrollment::class)->execute($lateCase->fresh(), $registrar);
            $this->fail('Finalizing enrollment into a section with released grades must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('section', $exception->errors());
            $this->assertStringContainsString('already been released', $exception->errors()['section'][0]);
        }

        // Atomic rollback: neither CourseEnrollment nor COR nor new GradeRosterRow was created.
        $this->assertSame(Enrollment::OutcomeInProgress, $lateCase->fresh()->canonical_outcome);
        $this->assertSame(0, CourseEnrollment::query()->where('enrollment_id', $lateCase->id)->count());
        $this->assertSame(0, CorVersion::query()->where('enrollment_id', $lateCase->id)->count());
        $this->assertSame(1, $releasedRoster->fresh()->rows()->count());
        $this->assertSame(0, GradeRoster::query()->where('section_id', $draftSection->id)->count());
    }

    #[Test]
    public function registration_adjustment_blocks_adding_into_a_released_section_and_replacing_a_released_course(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $sourceSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $releasedSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);

        $peer = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($peer, $term, $releasedSection, $timetable);
        $releasedRoster = app(SynchronizeOfficialGradeRoster::class)->execute($releasedSection, $registrar);
        $peerRow = $releasedRoster->rows()->sole();
        $this->saveGradeRosterDraft($releasedRoster, $faculty, [
            $peerRow->id => ['final_result' => '1.50', 'inc_completion_note' => null],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($releasedRoster->fresh(), $faculty);
        app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar);

        $student = $this->studentProfile($program, $curriculum);
        [$enrollment, $sourceCourse] = $this->enrollStudentOfficially($student, $term, $sourceSection, $timetable, $registrar);
        $draftRoster = app(SynchronizeOfficialGradeRoster::class)->execute($sourceSection, $registrar);

        // Attempt adjustment Add into releasedSection.
        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $enrollment->fresh(),
            $registrar,
            [$sourceSection->id, $releasedSection->id],
            $enrollment->fresh()->lock_version,
            RegistrationProposalVersion::PurposeAdjustment,
        );
        app(IssueRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        app(ConfirmRegistrationProposal::class)->execute($proposal->fresh(), $student->user);

        $confirmation = app(RecordRegistrationAdjustmentFinanceConfirmation::class)->execute(
            $enrollment->fresh(),
            null,
            $releasedSection,
            $accounting,
            'ADJ-RELEASED-BLOCK-001',
            proposalVersionId: $proposal->id,
        );

        try {
            app(ApplyRegistrationAdjustment::class)->execute(
                $enrollment->fresh(),
                $proposal->fresh(),
                $registrar,
                RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
                $confirmation->authority_reference,
                financialConfirmation: $confirmation,
            );
            $this->fail('Adjustment adding into a section with released grades must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('section', $exception->errors());
            $this->assertStringContainsString('already been released', $exception->errors()['section'][0]);
        }

        $this->assertSame(1, $enrollment->fresh()->courseEnrollments()->where('is_current', true)->count());
        $this->assertSame(1, $enrollment->fresh()->corVersions()->count());
        $this->assertNull($confirmation->fresh()->consumed_at);
        $this->assertSame(0, EnrollmentAdjustment::query()->where('enrollment_id', $enrollment->id)->count());
        $this->assertSame(1, $releasedRoster->fresh()->rows()->count());

        // Also block replacing a source course whose official grade has already been released.
        $freshOpenTarget = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $sourceRow = $draftRoster->rows()->sole();
        $this->saveGradeRosterDraft($draftRoster->fresh(), $faculty, [
            $sourceRow->id => ['final_result' => '2.00', 'inc_completion_note' => null],
        ]);
        $submittedSource = app(SubmitGradeRoster::class)->execute($draftRoster->fresh(), $faculty);
        app(PostAndReleaseGradeRoster::class)->execute($submittedSource, $registrar);

        $replaceProposal = app(PrepareRegistrationProposal::class)->execute(
            $enrollment->fresh(),
            $registrar,
            [$freshOpenTarget->id],
            $enrollment->fresh()->lock_version,
            RegistrationProposalVersion::PurposeAdjustment,
        );
        app(IssueRegistrationProposal::class)->execute($replaceProposal->fresh(), $registrar);
        app(ConfirmRegistrationProposal::class)->execute($replaceProposal->fresh(), $student->user);
        $replaceConfirmation = app(RecordRegistrationAdjustmentFinanceConfirmation::class)->execute(
            $enrollment->fresh(),
            $sourceCourse,
            $freshOpenTarget,
            $accounting,
            'ADJ-RELEASED-SOURCE-001',
            proposalVersionId: $replaceProposal->id,
        );

        try {
            app(ApplyRegistrationAdjustment::class)->execute(
                $enrollment->fresh(),
                $replaceProposal->fresh(),
                $registrar,
                RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
                $replaceConfirmation->authority_reference,
                financialConfirmation: $replaceConfirmation,
            );
            $this->fail('Replacing a course with released official grades must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('adjustment', $exception->errors());
        }

        $this->assertTrue($sourceCourse->fresh()->is_current);
        $this->assertNull($replaceConfirmation->fresh()->consumed_at);
    }

    #[Test]
    public function synchronize_handles_null_membership_signature_and_preserves_post_release_drops(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $section = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $assignment = $section->teachingAssignments()->where('role', 'DESIGNATED')->firstOrFail();

        $studentOne = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($studentOne, $term, $section, $timetable);

        // Legacy/factory roster starting with null membership_signature and lock_version = 0.
        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $section->term_offering_id,
            'section_id' => $section->id,
            'faculty_user_id' => $faculty->id,
            'teaching_assignment_id' => $assignment->id,
            'state' => GradeRoster::StateDraft,
            'membership_signature' => null,
            'lock_version' => 0,
        ]);

        $synced = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);

        $this->assertNotNull($synced->membership_signature);
        $this->assertSame(1, $synced->lock_version);
        $this->assertCount(1, $synced->rows()->where('is_current_membership', true)->get());

        // Second sync with unchanged membership is idempotent (no further lock_version bump).
        $syncedAgain = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
        $this->assertSame(1, $syncedAgain->lock_version);
        $this->assertSame($synced->membership_signature, $syncedAgain->membership_signature);

        // Legitimate post-release drop on an INC subject works cleanly and updates membership.
        $studentTwo = $this->studentProfile($program, $curriculum);
        [, $courseTwo] = $this->enrollStudentOfficially($studentTwo, $term, $section, $timetable);
        $syncedWithTwo = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
        $rows = $syncedWithTwo->rows()->where('is_current_membership', true)->orderBy('id')->get();
        $this->saveGradeRosterDraft($syncedWithTwo, $faculty, [
            $rows[0]->id => ['final_result' => '1.50', 'inc_completion_note' => null],
            $rows[1]->id => ['final_result' => 'INC', 'inc_completion_note' => 'Submit final project.'],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($syncedWithTwo->fresh(), $faculty);
        $released = app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar);

        CalendarEvent::factory()->create([
            'term_id' => $term->id,
            'process_key' => 'subject_drop',
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        // Add a second active subject for studentTwo so SubjectDrop is allowed.
        $otherSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $this->enrollStudentOfficially($studentTwo, $term, $otherSection, $timetable, enrollment: $courseTwo->enrollment);

        app(StudentLifecycleService::class)->record([
            'student_profile_id' => $studentTwo->id,
            'term_id' => $term->id,
            'enrollment_id' => $courseTwo->enrollment_id,
            'type' => StudentLifecycleChange::TypeSubjectDrop,
            'course_enrollment_id' => $courseTwo->id,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar',
            'private_source_reference' => 'DROP-INC-001',
            'reason' => 'Student dropped INC subject within period.',
        ], $registrar);

        $postDropRoster = $released->fresh();
        $this->assertSame(GradeRoster::StateReleased, $postDropRoster->state);
        $this->assertSame(1, $postDropRoster->rows()->where('is_current_membership', true)->count());
        $this->assertFalse((bool) $rows[1]->fresh()->is_current_membership);
        $this->assertSame('DRP', $rows[1]->fresh()->current_outcome_code);
    }

    #[Test]
    public function submit_return_and_mark_late_increment_lock_version_and_catch_stale_open_tabs(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $section = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $s1 = $this->studentProfile($program, $curriculum);
        $s2 = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($s1, $term, $section, $timetable);
        $this->enrollStudentOfficially($s2, $term, $section, $timetable);

        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
        [$rowOne, $rowTwo] = $roster->rows()->orderBy('id')->get()->all();

        $saved = $this->saveGradeRosterDraft($roster, $faculty, [
            $rowOne->id => ['final_result' => '1.50', 'inc_completion_note' => null],
            $rowTwo->id => ['final_result' => '2.00', 'inc_completion_note' => null],
        ]);
        $draftLockVersion = (int) $saved->lock_version;

        // Tab 2 (FacultyGradeRoster & ImportClassGrades) opens on Draft with all rows autosaved at $draftLockVersion.
        $staleTab = Livewire::withQueryParams(['roster' => $saved->id])
            ->actingAs($faculty)
            ->test(FacultyGradeRoster::class);
        $staleTabKeyOne = $this->rowKeyForId($staleTab->get('data.rows'), $rowOne->id);

        $numTwo = (string) $rowTwo->courseEnrollment->enrollment->studentProfile->student_number;
        $csv = UploadedFile::fake()->createWithContent(
            'stale-tab.csv',
            "Student Number,Final Result\n{$numTwo},2.25\n",
        );
        $staleImportWizard = Livewire::withQueryParams(['roster' => $saved->id])
            ->actingAs($faculty)
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $csv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSet('expectedLockVersion', $draftLockVersion);

        // Tab 1 submits and Registrar returns ONLY rowTwo.
        $submitted = app(SubmitGradeRoster::class)->execute($saved, $faculty);
        $this->assertSame($draftLockVersion + 1, (int) $submitted->lock_version);

        $returned = app(ReturnGradeRoster::class)->execute($submitted, $registrar, 'Verify student two score.', [$rowTwo->id]);
        $this->assertSame($draftLockVersion + 2, (int) $returned->lock_version);

        // Tab 2 (FacultyGradeRoster) tries to edit rowOne or rowTwo using its stale mount lock_version: blocked!
        $staleTab->set('data.rows.'.$staleTabKeyOne.'.final_result', '1.25')
            ->assertSet('draftSaveBlocked', true)
            ->assertSee('Reload class');
        $this->assertSame('1.50', $rowOne->fresh()->final_result);

        // Tab 2 (ImportClassGrades) tries to commit rowTwo using its stale mount lock_version: blocked cleanly!
        $staleImportWizard->call('commitImport')
            ->assertNotified('Imported grades were not saved')
            ->assertSet('importLockBlocked', true)
            ->assertSee('Refresh class & re-check');
        $this->assertSame('2.00', $rowTwo->fresh()->final_result);

        // Open a fresh tab on Returned, then close grade entry and mark late -> lock_version increments again.
        $returnedLockVersion = (int) $returned->lock_version;
        $returnedTab = Livewire::withQueryParams(['roster' => $returned->id])
            ->actingAs($faculty)
            ->test(FacultyGradeRoster::class);
        $returnedKeyTwo = $this->rowKeyForId($returnedTab->get('data.rows'), $rowTwo->id);

        TermCalendarWindow::query()
            ->where('window_type', TermCalendarWindow::TypeGradeEntry)
            ->whereHas('package', fn ($package) => $package->where('term_id', $term->id))
            ->update([
                'opens_on' => now()->subWeeks(2)->toDateString(),
                'closes_on' => now()->subDay()->toDateString(),
            ]);

        $this->artisan('grades:mark-late-rosters')->assertSuccessful();
        $late = $returned->fresh();
        $this->assertSame(GradeRoster::StateLateNotSubmitted, $late->state);
        $this->assertSame($returnedLockVersion + 1, (int) $late->lock_version);

        // Reopen via late authorization so the window is open, yet stale $returnedTab still fails on lock_version!
        app(AuthorizeLateGradeEncoding::class)->execute(
            $late,
            LateGradeAuthorization::PeriodFinal,
            Carbon::now()->subHour(),
            Carbon::now()->addDays(2),
            'Approved late revision.',
            $registrar,
        );

        try {
            app(SaveGradeRosterDraft::class)->execute(
                $late,
                [
                    ['id' => $rowOne->id, 'final_result' => '1.50', 'inc_completion_note' => null],
                    ['id' => $rowTwo->id, 'final_result' => '2.50', 'inc_completion_note' => null],
                ],
                $returnedLockVersion,
                $late->membership_signature,
                $faculty,
            );
            $this->fail('A stale lock_version from before MarkLateGradeRosters must be rejected.');
        } catch (GradeRosterLockedException $exception) {
            $this->assertSame(GradeRosterLockedException::ReasonStale, $exception->reason);
        }

        $returnedTab->set('data.rows.'.$returnedKeyTwo.'.final_result', '2.50')
            ->assertSet('draftSaveBlocked', true);
        $this->assertSame('2.00', $rowTwo->fresh()->final_result);
    }

    #[Test]
    public function registrar_can_manually_refresh_out_of_sync_class_list_on_view_grade_roster(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $head = $this->staff(User::StaffRoleAcademicHead);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $section = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $s1 = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($s1, $term, $section, $timetable);

        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
        $rowOne = $roster->rows()->sole();
        $this->saveGradeRosterDraft($roster, $faculty, [
            $rowOne->id => ['final_result' => '1.75', 'inc_completion_note' => null],
        ]);

        // Introduce unsynced enrollment drift (Student 2 added without SynchronizeOfficialGradeRoster).
        $s2 = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($s2, $term, $section, $timetable);

        $this->assertFalse(app(CurrentClassRosterOutput::class)->membershipSnapshot($roster->fresh(), $registrar)['isCurrent']);

        // Academic Head cannot see or trigger refreshMembership.
        Livewire::actingAs($head)->test(ViewGradeRoster::class, ['record' => $roster->id])
            ->assertActionHidden('refreshMembership');

        // Export modal uses non-misleading "Reload preview" label instead of "Refresh roster".
        Livewire::actingAs($registrar)->test(ViewGradeRoster::class, ['record' => $roster->id])
            ->mountAction('exportRoster')
            ->assertMountedActionModalSee('Reload preview')
            ->assertMountedActionModalDontSee('Refresh roster');

        // Registrar sees refreshMembership emphasized when out of sync, executes it, and preserves saved draft grades.
        $page = Livewire::actingAs($registrar)->test(ViewGradeRoster::class, ['record' => $roster->id])
            ->assertActionVisible('refreshMembership')
            ->assertActionHasColor('refreshMembership', 'warning')
            ->assertSee('Out of sync')
            ->callAction('refreshMembership')
            ->assertHasNoActionErrors()
            ->assertNotified('Class list refreshed')
            ->assertActionHasColor('refreshMembership', 'gray')
            ->assertDontSee('Out of sync');

        $refreshed = $roster->fresh();
        $this->assertSame(2, $refreshed->rows()->where('is_current_membership', true)->count());
        $this->assertSame('1.75', $rowOne->fresh()->final_result);
        $this->assertTrue(app(CurrentClassRosterOutput::class)->membershipSnapshot($refreshed, $registrar)['isCurrent']);

        // When submitted roster drifts and Registrar refreshes, it returns to Draft and invalidates submitted version.
        $this->saveGradeRosterDraft($refreshed, $faculty, [
            $refreshed->rows()->where('id', '!=', $rowOne->id)->sole()->id => ['final_result' => '2.00', 'inc_completion_note' => null],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($refreshed->fresh(), $faculty);

        $s3 = $this->studentProfile($program, $curriculum);
        $this->enrollStudentOfficially($s3, $term, $section, $timetable);

        Livewire::actingAs($registrar)->test(ViewGradeRoster::class, ['record' => $submitted->id])
            ->callAction('refreshMembership')
            ->assertNotified('Class list refreshed');

        $afterSubmittedSync = $submitted->fresh();
        $this->assertSame(GradeRoster::StateDraft, $afterSubmittedSync->state);
        $this->assertSame(GradeRosterVersion::StateInvalidated, $afterSubmittedSync->versions()->sole()->state);
        $this->assertSame(3, $afterSubmittedSync->rows()->where('is_current_membership', true)->count());

        // Closed term hides refreshMembership; released roster also hides refreshMembership.
        $term->update(['state' => Term::StateClosed]);
        Livewire::actingAs($registrar)->test(ViewGradeRoster::class, ['record' => $afterSubmittedSync->id])
            ->assertActionHidden('refreshMembership');

        $term->update(['state' => Term::StateActive]);
        $rowThree = $afterSubmittedSync->rows()->whereNull('final_result')->sole();
        $this->saveGradeRosterDraft($afterSubmittedSync, $faculty, [
            $rowThree->id => ['final_result' => '2.25', 'inc_completion_note' => null],
        ]);
        $resubmitted = app(SubmitGradeRoster::class)->execute($afterSubmittedSync->fresh(), $faculty);
        $released = app(PostAndReleaseGradeRoster::class)->execute($resubmitted, $registrar);

        Livewire::actingAs($registrar)->test(ViewGradeRoster::class, ['record' => $released->id])
            ->assertActionHidden('refreshMembership');
    }

    #[Test]
    public function dropping_a_released_inc_links_predecessor_event_and_blocks_stale_deadline_amendment(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create([
            'starts_on' => now()->subMonths(3)->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'state' => Term::StateActive,
        ]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);

        $incSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $otherSection = $this->createOpenSection($term, $curriculum, $faculty, $registrar);
        $student = $this->studentProfile($program, $curriculum);
        [$enrollment, $incCourse] = $this->enrollStudentOfficially($student, $term, $incSection, $timetable);
        $this->enrollStudentOfficially($student, $term, $otherSection, $timetable, enrollment: $enrollment);

        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($incSection, $registrar);
        $row = $roster->rows()->sole();
        $this->saveGradeRosterDraft($roster, $faculty, [
            $row->id => ['final_result' => 'INC', 'inc_completion_note' => 'Complete laboratory notebook.'],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($roster->fresh(), $faculty);
        $released = app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar);
        $incEvent = $row->fresh()->outcomeEvents()->sole();
        $originalDeadline = app(IncDeadlineService::class)->currentDeadline($incEvent)->toDateString();

        // Mount the amendIncDeadline modal BEFORE the drop happens.
        $staleModal = Livewire::actingAs($registrar)
            ->test(RowsRelationManager::class, ['ownerRecord' => $released, 'pageClass' => ViewGradeRoster::class])
            ->mountTableAction('amendIncDeadline', $row)
            ->setTableActionData([
                'new_deadline' => today()->addYears(2)->toDateString(),
                'reason' => 'Stale modal prepared before subject drop.',
            ]);

        CalendarEvent::factory()->create([
            'term_id' => $term->id,
            'process_key' => 'subject_drop',
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        app(StudentLifecycleService::class)->record([
            'student_profile_id' => $student->id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'type' => StudentLifecycleChange::TypeSubjectDrop,
            'course_enrollment_id' => $incCourse->id,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar',
            'private_source_reference' => 'DROP-INC-002',
            'reason' => 'Approved subject drop of INC course.',
        ], $registrar);

        $dropEvent = GradeOutcomeEvent::query()
            ->where('grade_roster_row_id', $row->id)
            ->where('result_code', 'DRP')
            ->sole();

        $this->assertSame($incEvent->id, $dropEvent->predecessor_event_id);
        $this->assertSame(GradeRosterRow::CategoryIncomplete, $dropEvent->previous_category);
        $this->assertSame(IncDeadlineService::StateResolved, app(IncDeadlineService::class)->state($incEvent->fresh()));

        // Submitting the stale open modal must not record any amendment.
        $staleModal->callMountedTableAction();
        $this->assertSame(0, IncDeadlineAmendment::query()->where('grade_outcome_event_id', $incEvent->id)->count());

        try {
            app(AmendIncDeadline::class)->execute(
                $incEvent->fresh(),
                today()->addYears(2),
                'Direct stale call after subject drop.',
                $registrar,
                $originalDeadline,
                expectedIncEventId: $incEvent->id,
            );
            $this->fail('Amending a dropped INC event must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A resolved INC deadline cannot be amended.', $exception->getMessage());
        }

        // Defense-in-depth: even if a legacy successor released event lacked predecessor_event_id, AmendIncDeadline still rejects.
        $dropEvent->update(['predecessor_event_id' => null]);

        try {
            app(AmendIncDeadline::class)->execute(
                $incEvent->fresh(),
                today()->addYears(2),
                'Legacy orphan drop must still block amendment.',
                $registrar,
            );
            $this->fail('Non-latest released INC outcome must not allow deadline amendment.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A resolved INC deadline cannot be amended.', $exception->getMessage());
        }

        $this->assertSame(0, IncDeadlineAmendment::query()->count());
    }

    private function createOpenSection(Term $term, CurriculumVersion $curriculum, User $faculty, User $registrar): Section
    {
        $specification = CourseSpecification::factory()->create([
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'credit_units' => '3.00',
        ]);
        $entry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $specification->id,
        ]);
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => $entry->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->create([
            'term_offering_id' => $offering->id,
            'state' => Section::StateOpen,
            'capacity' => 10,
        ]);
        app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'ASSIGN-'.$section->id);

        return $section;
    }

    private function studentProfile(Program $program, CurriculumVersion $curriculum): StudentProfile
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('student');

        return StudentProfile::factory()->create([
            'user_id' => $user->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
    }

    /** @return array{0: Enrollment, 1: CourseEnrollment} */
    private function enrollStudentOfficially(
        StudentProfile $profile,
        Term $term,
        Section $section,
        PublishedTimetableVersion $timetable,
        ?User $registrar = null,
        ?Enrollment $enrollment = null,
    ): array {
        if (! $enrollment instanceof Enrollment) {
            $enrollment = Enrollment::factory()->create([
                'student_profile_id' => $profile->id,
                'credential_user_id' => $profile->user_id,
                'term_id' => $term->id,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'status' => 'officially_enrolled',
                'officially_enrolled_at' => now(),
                'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            ]);
            TermAccount::factory()->create([
                'enrollment_id' => $enrollment->id,
                'credential_user_id' => $profile->user_id,
                'term_id' => $term->id,
            ]);
        }

        $course = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $section->term_offering_id,
            'section_id' => $section->id,
            'published_timetable_version_id' => $timetable->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);

        if ($enrollment->current_cor_version_id === null) {
            $termAccount = $enrollment->termAccount ?? TermAccount::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
            $assessment = Assessment::factory()->create([
                'enrollment_id' => $enrollment->id,
                'term_account_id' => $termAccount->id,
                'version' => 1,
                'activated_by' => $registrar?->id ?? $profile->user_id,
            ]);
            $proposal = RegistrationProposalVersion::factory()->create([
                'enrollment_id' => $enrollment->id,
                'version' => 1,
                'state' => RegistrationProposalVersion::StateConfirmed,
                'published_timetable_version_id' => $timetable->id,
                'curriculum_version_id' => $profile->curriculum_version_id,
                'prepared_by' => $registrar?->id ?? $profile->user_id,
            ]);
            $snapshot = [
                'case_reference' => $enrollment->case_reference,
                'student_number' => $profile->student_number,
                'courses' => [[
                    'course_enrollment_id' => $course->id,
                    'section_id' => $section->id,
                    'section_code' => $section->code,
                    'course_code' => $section->termOffering->curriculumEntry->courseSpecification->course->code,
                    'course_title' => $section->termOffering->curriculumEntry->courseSpecification->title,
                    'units' => '3.00',
                ]],
            ];
            $cor = CorVersion::query()->create([
                'enrollment_id' => $enrollment->id,
                'version' => 1,
                'registration_proposal_version_id' => $proposal->id,
                'assessment_id' => $assessment->id,
                'published_timetable_version_id' => $timetable->id,
                'snapshot' => $snapshot,
                'content_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
                'issued_by' => $registrar?->id,
                'issued_at' => now(),
            ]);
            $enrollment->update(['current_cor_version_id' => $cor->id, 'current_proposal_version_id' => $proposal->id]);
        }

        return [$enrollment->fresh(), $course];
    }

    private function startedContinuingCase(StudentProfile $profile, Term $term, User $actor): Enrollment
    {
        $case = Enrollment::query()->create([
            'credential_user_id' => $profile->user_id,
            'admission_application_id' => null,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_review',
            'started_by' => $actor->id,
            'start_method' => Enrollment::StartSelfService,
            'started_at' => now(),
            'status_reason' => 'Continuing case created for concurrency test.',
        ]);

        RegistrationCaseEvent::query()->create([
            'enrollment_id' => $case->id,
            'sequence' => 1,
            'event_type' => 'Started',
            'from_outcome' => null,
            'to_outcome' => Enrollment::OutcomeInProgress,
            'reason' => Enrollment::StartSelfService,
            'actor_id' => $actor->id,
            'recorded_at' => now(),
        ]);

        return $case->refresh();
    }

    private function recordZeroFeeAssessment(Enrollment $enrollment, User $accounting): void
    {
        $charges = [['code' => 'NO-PAYMENT', 'label' => 'Zero-fee assessment', 'amount' => '0.00']];
        app(RecordAuthorizedIndividualAssessment::class)->execute(
            $enrollment->fresh(),
            $accounting,
            Assessment::CategoryIndividuallyAdvised,
            'ZERO-AUTH-'.$enrollment->id,
            CarbonImmutable::parse('2026-08-01', config('app.timezone')),
            $charges,
            [[
                'code' => 'NO-PAYMENT',
                'label' => 'Zero-fee assessment',
                'purpose' => 'Enrollment',
                'amount' => '0.00',
                'due_at' => now()->subMinute()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
            'ZERO-RATIONALE',
        );
    }

    private function openRegistrationWindows(Term $term): void
    {
        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);

        foreach ([TermCalendarWindow::TypeEnrollment, TermCalendarWindow::TypeEnrollmentAdjustment, TermCalendarWindow::TypeCourseDrop] as $type) {
            TermCalendarWindow::query()->firstOrCreate([
                'term_calendar_package_id' => $package->id,
                'window_type' => $type,
            ], [
                'opens_on' => now()->subDay()->toDateString(),
                'closes_on' => now()->addMonth()->toDateString(),
                'cutoff_at' => '23:59:59',
            ]);
        }
    }

    private function openGradeEntryWindow(Term $term): void
    {
        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);

        TermCalendarWindow::query()->firstOrCreate([
            'term_calendar_package_id' => $package->id,
            'window_type' => TermCalendarWindow::TypeGradeEntry,
        ], [
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addMonth()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function rowKeyForId(array $rows, int $rowId): int
    {
        foreach ($rows as $key => $row) {
            if ((int) ($row['id'] ?? 0) === $rowId) {
                return (int) $key;
            }
        }

        $this->fail("Unable to find row key for GradeRosterRow #{$rowId}.");
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['grade-lock-code']);

        return $user;
    }
}
