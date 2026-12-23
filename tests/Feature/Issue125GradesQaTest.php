<?php

namespace Tests\Feature;

use App\Actions\Academics\AcademicAverageReadiness;
use App\Actions\Academics\CertificateOfGradesProjection;
use App\Actions\Academics\CumulativeGwaProjection;
use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\TermWeightedAverageProjection;
use App\Actions\Enrollment\AcademicProgressionService;
use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Grades\GradeChangeRequestService;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\RecordApprovedGradeCorrection;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\GradeRosters\Pages\ViewGradeRoster;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\GradeChangeRequest;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

class Issue125GradesQaTest extends TestCase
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
        OfficialCourseResultProjection::clearCache();
    }

    #[Test]
    public function failed_grade_still_reflects_on_records_and_cog_but_is_excluded_from_gpa_and_gwa(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $term = Term::factory()->create([
            'label' => 'First Semester',
            'starts_on' => now()->subMonths(3)->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'state' => Term::StateActive,
        ]);
        $this->ensureGradeEntryWindow($term, open: true);

        $student = StudentProfile::factory()->create(['lifecycle_status' => StudentProfile::LifecycleActive]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
            'officially_enrolled_at' => now(),
        ]);

        $subjects = [
            ['code' => 'QA8-PASS1', 'units' => 3.0, 'grade' => '1.00'],
            ['code' => 'QA8-PASS2', 'units' => 3.0, 'grade' => '1.50'],
            ['code' => 'QA8-FAIL1', 'units' => 2.0, 'grade' => '5.00'],
        ];

        foreach ($subjects as $index => $item) {
            $course = Course::factory()->create(['code' => $item['code'].'-'.$student->id]);
            $spec = CourseSpecification::factory()->create([
                'course_id' => $course->id,
                'credit_units' => $item['units'],
                'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
                'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            ]);
            $entry = CurriculumEntry::factory()->create([
                'curriculum_version_id' => $student->curriculum_version_id,
                'course_specification_id' => $spec->id,
                'year_level' => '2',
                'term_label' => 'First Semester',
            ]);
            $offering = TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
                'state' => TermOffering::StateScheduled,
            ]);
            $section = Section::factory()->create([
                'term_offering_id' => $offering->id,
                'code' => $course->code.'-DHM21',
                'state' => Section::StateOpen,
            ]);

            CourseEnrollment::query()->create([
                'enrollment_id' => $enrollment->id,
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'status' => CourseEnrollment::StatusActive,
                'is_current' => true,
                'units_snapshot' => $item['units'],
                'added_at' => now(),
            ]);

            app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'QA8-ASSIGN-'.$index);
            $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);
            $row = $roster->rows()->firstOrFail();
            $this->saveGradeRosterDraft($roster, $faculty, [
                $row->id => ['final_result' => $item['grade'], 'inc_completion_note' => null],
            ]);
            $submitted = app(SubmitGradeRoster::class)->execute($roster->fresh(), $faculty);
            app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar);
        }

        OfficialCourseResultProjection::clearCache($student->id);

        $results = app(OfficialCourseResultProjection::class)->forStudent($student, $term);
        $this->assertCount(3, $results);
        $failedRow = $results->firstWhere('result', '5.00');
        $this->assertNotNull($failedRow);
        $this->assertStringContainsString('failed grade (5.00) excluded', (string) $failedRow['average_exclusion']);

        // Passing subjects only: (3 * 1.00 + 3 * 1.50) / 6 = 7.50 / 6 = 1.25 (NOT (7.50 + 10.00) / 8 = 2.19)
        $termAverage = app(TermWeightedAverageProjection::class)->forStudentAndTerm($student, $term);
        $this->assertSame(AcademicAverageReadiness::Available, $termAverage['state']);
        $this->assertSame('1.25', $termAverage['value']);

        $cumulative = app(CumulativeGwaProjection::class)->forStudent($student);
        $this->assertSame('1.25', $cumulative['value']);

        $cog = app(CertificateOfGradesProjection::class)->forStudentAndTerm($student, $term);
        $this->assertTrue($cog['available']);
        $this->assertSame('1.25', $cog['term_gpa']);
        $this->assertSame('8.00', $cog['total_units']);
        $this->assertSame('6.00', $cog['earned_units']);
        $this->assertTrue(collect($cog['rows'])->contains(fn (array $row): bool => $row['grade'] === '5.00' && $row['remarks'] === 'Failed'));

        $progression = app(AcademicProgressionService::class)->evaluate($student, $term);
        $this->assertSame('1.25', $progression['gwa']);

        $evaluation = app(CurriculumEvaluation::class)->forStudent($student);
        $this->assertGreaterThanOrEqual(1, (int) $evaluation['deficiency_count']);
    }

    #[Test]
    public function designated_faculty_can_request_reopening_and_registrar_return_resolves_it(): void
    {
        $class = $this->gradedClass(students: 1);
        $coFaculty = $this->staff(User::StaffRoleFaculty);
        app(ManageTeachingAssignment::class)->addCoFaculty($class['section'], $coFaculty, $class['registrar'], 'CO-FAC-1');

        $service = app(GradeChangeRequestService::class);
        $this->assertTrue($service->canRequestReopening($class['submitted'], $class['faculty']));
        $this->assertFalse($service->canRequestReopening($class['submitted'], $coFaculty));

        try {
            $service->submitReopeningRequest($class['submitted'], $coFaculty, 'Co-faculty should not be allowed to request reopening.');
            $this->fail('Co-faculty must not be allowed to submit a reopening request.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        Livewire::withQueryParams(['roster' => $class['submitted']->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->callAction('requestGradeReopening', data: [
                'reason' => 'Student submitted a verified lab project before cutoff and needs grade re-encoding.',
            ])
            ->assertHasNoActionErrors();

        $openRequest = $service->openReopeningRequest($class['submitted']);
        $this->assertInstanceOf(GradeChangeRequest::class, $openRequest);
        $this->assertSame(GradeChangeRequest::TypeReopen, $openRequest->request_type);
        $this->assertTrue(
            $class['registrar']->notifications()->get()->contains(
                fn ($notification): bool => str_contains((string) data_get($notification->data, 'title'), 'requested grade reopening'),
            ),
        );

        // Duplicate open reopening request is blocked
        try {
            $service->submitReopeningRequest($class['submitted'], $class['faculty'], 'Duplicate reopening request should be rejected.');
            $this->fail('Duplicate open reopening request must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already pending', $exception->getMessage());
        }

        // Registrar sees pending request banner on ViewGradeRoster and pending request indicator on Class grades
        Livewire::actingAs($class['registrar'])
            ->test(ViewGradeRoster::class, ['record' => $class['submitted']->id])
            ->assertSee('Faculty requested grade reopening')
            ->assertSee('verified lab project');

        // Returning the roster resolves the open request automatically
        $rowId = (int) $class['submitted']->rows()->value('id');
        app(ReturnGradeRoster::class)->execute($class['submitted']->fresh(), $class['registrar'], 'Returned as requested for re-encoding.', [$rowId]);

        $openRequest->refresh();
        $this->assertFalse($openRequest->isOpen());
        $this->assertSame(GradeChangeRequest::OutcomeResolved, $openRequest->outcome);
        $this->assertSame($class['registrar']->id, $openRequest->closed_by);
    }

    #[Test]
    public function registrar_late_reopen_resolves_closed_window_request_and_decline_notifies_faculty(): void
    {
        $class = $this->openClass(students: 1, gradeEntryOpen: false);
        $this->closeGradeEntry($class['term']);

        $service = app(GradeChangeRequestService::class);
        $request = $service->submitReopeningRequest(
            $class['roster']->fresh(),
            $class['faculty'],
            'Window closed before final project scores were encoded.',
        );

        // First test declining notifies Faculty
        $service->decline($request, $class['registrar'], 'Please coordinate with Academic Head first before reopening.');
        $request->refresh();
        $this->assertSame(GradeChangeRequest::OutcomeDeclined, $request->outcome);
        $this->assertTrue(
            $class['faculty']->notifications()->get()->contains(
                fn ($notification): bool => (string) data_get($notification->data, 'title') === 'Grade reopening request declined',
            ),
        );

        // Faculty submits a follow-up request after coordination; Registrar approves late entry and resolves it
        $second = $service->submitReopeningRequest(
            $class['roster']->fresh(),
            $class['faculty'],
            'Academic Head approved late encoding for remaining student.',
        );
        app(AuthorizeLateGradeEncoding::class)->execute(
            $class['roster']->fresh(),
            LateGradeAuthorization::PeriodFinal,
            Carbon::now()->subHour(),
            Carbon::now()->addDays(2),
            'Late entry reopened per Faculty request.',
            $class['registrar'],
        );

        $second->refresh();
        $this->assertSame(GradeChangeRequest::OutcomeResolved, $second->outcome);
    }

    #[Test]
    public function faculty_post_release_correction_request_surfaces_in_registrar_and_resolves_append_only(): void
    {
        $class = $this->gradedClass(students: 1);
        $released = app(PostAndReleaseGradeRoster::class)->execute($class['submitted'], $class['registrar']);
        $row = $released->rows()->firstOrFail();

        $service = app(GradeChangeRequestService::class);
        $this->assertTrue($service->canRequestCorrection($row, $class['faculty']));

        // Rejects requesting the same grade
        try {
            $service->submitCorrectionRequest($row, $class['faculty'], '2.00', 'Same grade should not be accepted as a correction.');
            $this->fail('Requesting the exact current grade must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different final result', $exception->getMessage());
        }

        // Submit correction request via FacultyGradeRoster Livewire flow
        Livewire::withQueryParams(['roster' => $released->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->call('selectStudent', $row->id)
            ->callAction('requestGradeCorrection', data: [
                'proposed_result' => '1.50',
                'reason' => 'Final exam score was transposed during encoding; verified grade is 1.50.',
            ])
            ->assertHasNoActionErrors()
            ->assertSee('Correction requested · 2.00 → 1.50');

        $openRequest = $service->openCorrectionRequest($row);
        $this->assertInstanceOf(GradeChangeRequest::class, $openRequest);
        $this->assertSame('2.00', $openRequest->current_result);
        $this->assertSame('1.50', $openRequest->proposed_result);

        // Registrar filters Faculty correction requests in INC & Corrections
        Livewire::withQueryParams(['viewTab' => 'inc-corrections'])
            ->actingAs($class['registrar'])
            ->test(GradesAndCompletion::class)
            ->set('tableFilters.result_scope.value', 'correction_requests')
            ->assertSee('Correction requested (2.00 → 1.50)');

        // Recording authorized correction preserves append-only events, resolves request, and notifies Faculty
        app(RecordApprovedGradeCorrection::class)->execute($row->fresh(), '1.50', 'Verified transposition error.', $class['registrar']);

        $row->refresh();
        $openRequest->refresh();
        $this->assertSame('1.50', $row->current_outcome_code);
        $this->assertSame(2, $row->outcomeEvents()->count());
        $this->assertSame(GradeChangeRequest::OutcomeResolved, $openRequest->outcome);
        $this->assertTrue(
            $class['faculty']->notifications()->get()->contains(
                fn ($notification): bool => (string) data_get($notification->data, 'title') === 'Grade correction recorded',
            ),
        );

        // Closed term blocks new correction requests
        $class['term']->update(['state' => Term::StateClosed]);
        $this->assertFalse($service->canRequestCorrection($row->fresh(), $class['faculty']));
    }

    #[Test]
    public function faculty_long_inc_remarks_use_wrapped_column_and_registrar_class_grades_uses_compact_layout(): void
    {
        $class = $this->openClass(students: 1, courseCode: 'HMX1102', sectionCode: 'HMX1102-DHM11');
        $row = $class['roster']->rows()->firstOrFail();
        $longNote = 'DID NOT TAKE THE FINAL EXAM. CONTACT YOUR PROF TO SCHED YOUR EXAMINATION AND COMPLETE YOUR GRADE REQUIREMENT BEFORE THE REGISTRAR DEADLINE.';

        $this->saveGradeRosterDraft($class['roster'], $class['faculty'], [
            $row->id => ['final_result' => 'INC', 'inc_completion_note' => $longNote],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);

        // QA 9B: Faculty grading sheet applies wrapping column/note classes and keeps Filters toolbar
        Livewire::withQueryParams(['roster' => $submitted->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->assertSeeHtml('faculty-grade-sheet-col--remarks')
            ->assertSeeHtml('faculty-grade-sheet-note')
            ->assertSee($longNote)
            ->assertSee('Filters');

        // QA 10: Registrar Class grades uses compact table class, deduplicated subject/section subtitle, and Open action
        Livewire::withQueryParams(['viewTab' => 'grade-review'])
            ->actingAs($class['registrar'])
            ->test(GradesAndCompletion::class)
            ->assertSeeHtml('tala-registrar-class-grades-table')
            ->assertSee('HMX1102-DHM11')
            ->assertDontSee('HMX1102 · HMX1102-DHM11')
            ->assertSee('Open');
    }

    #[Test]
    public function faculty_released_inc_remarks_render_compact_stacked_follow_up_handoff(): void
    {
        $class = $this->openClass(students: 1, courseCode: 'HMX1103', sectionCode: 'HMX1103-DHM11');
        $row = $class['roster']->rows()->firstOrFail();
        $longNote = 'DID NOT TAKE THE FINAL EXAM. COMPLETE_REQUIREMENT_WITH_LONG_UNSPACED_REFERENCE_TOKEN_BEFORE_DEADLINE.';

        $this->saveGradeRosterDraft($class['roster'], $class['faculty'], [
            $row->id => ['final_result' => 'INC', 'inc_completion_note' => $longNote],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);
        $released = app(PostAndReleaseGradeRoster::class)->execute($submitted, $class['registrar']);

        Livewire::withQueryParams(['roster' => $released->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->assertSeeHtml('faculty-grade-sheet-col--remarks')
            ->assertSeeHtml('faculty-grade-sheet-inc-follow-up')
            ->assertSeeHtml('tala-inc-follow-up--compact')
            ->assertSeeHtml('tala-workflow-handoff--compact')
            ->assertSeeHtml('tala-workflow-handoff--stacked')
            ->assertSee($longNote)
            ->assertSee('INC completion')
            ->assertSee('INC review and release');
    }

    /**
     * @return array{registrar: User, faculty: User, term: Term, section: Section, roster: GradeRoster}
     */
    private function openClass(
        int $students,
        ?Term $term = null,
        ?User $faculty = null,
        bool $gradeEntryOpen = true,
        ?string $courseCode = null,
        ?string $sectionCode = null,
    ): array {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty ??= $this->staff(User::StaffRoleFaculty);
        $term ??= Term::factory()->create([
            'label' => 'First Semester',
            'starts_on' => now()->subMonths(3)->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'state' => Term::StateActive,
        ]);
        $course = $courseCode !== null
            ? Course::factory()->create(['code' => $courseCode])
            : Course::factory()->create();
        $specification = CourseSpecification::factory()->create([
            'course_id' => $course->id,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => CurriculumEntry::factory()->create(['course_specification_id' => $specification->id])->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->create([
            'term_offering_id' => $offering->id,
            'code' => $sectionCode ?? 'SEC-'.$offering->id,
            'state' => Section::StateOpen,
        ]);

        for ($index = 0; $index < $students; $index++) {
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

        $this->ensureGradeEntryWindow($term, open: $gradeEntryOpen);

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

    private function ensureGradeEntryWindow(Term $term, bool $open): void
    {
        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        $package->windows()->firstOrCreate(['window_type' => TermCalendarWindow::TypeGradeEntry], [
            'opens_on' => $open ? now()->subDay()->toDateString() : now()->addWeek()->toDateString(),
            'closes_on' => $open ? now()->addWeek()->toDateString() : now()->addWeeks(2)->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
    }

    private function closeGradeEntry(Term $term): void
    {
        TermCalendarWindow::query()
            ->where('window_type', TermCalendarWindow::TypeGradeEntry)
            ->whereHas('package', fn ($package) => $package->where('term_id', $term->id))
            ->update(['opens_on' => now()->subWeeks(2)->toDateString(), 'closes_on' => now()->subDays(2)->toDateString()]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['issue-125-code']);

        return $user;
    }
}
