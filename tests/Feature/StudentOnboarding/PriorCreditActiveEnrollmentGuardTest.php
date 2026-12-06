<?php

namespace Tests\Feature\StudentOnboarding;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\StudentProfiles\CohortGradeMatrixService;
use App\Actions\StudentProfiles\RecordPriorAcademicCredits;
use App\Filament\Resources\StudentProfiles\Pages\ImportOngoingStudentsSpreadsheet;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\Enrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class PriorCreditActiveEnrollmentGuardTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $tempPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->tempPaths = [];

        parent::tearDown();
    }

    public function test_matrix_preview_and_commit_block_active_open_term_subject_while_preserving_continuing_prior_backfill(): void
    {
        $registrar = $this->registrar();
        $fixture = $this->createCurriculumAndStudentFixture();

        $activeTerm = Term::factory()->for($fixture['ay2024'])->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);

        $section2A = TermCohort::factory()->create([
            'term_id' => $activeTerm->id,
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'reference' => 'BSIT-2A',
        ]);

        $this->enrollStudentInEntry(
            student: $fixture['student'],
            term: $activeTerm,
            entry: $fixture['entryY2S1'],
            studentSection: $section2A,
        );

        // Selecting an active 2nd-year section filter must still work for continuing-student prior 1st-year backfill.
        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixture['program']->id)
            ->set('matrixEntryAcademicYearId', $fixture['ay2023']->id)
            ->set('matrixStudentSectionId', $section2A->id)
            ->assertViewHas('matrixCohortCount', 1);

        $workbookPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => [
                ['Period', 'Year 1 · 1st Semester', 'Academic Year', 'AY 2023-2024'],
                ['Program / Curriculum', 'BSIT-GRD · BSIT-GRD-2023', 'Period Key (do not edit)', '1|'.Term::TypeFirstSemester],
                ['', '', '', ''],
                ['Student Number', 'Student Name', 'Status', 'GRD-101'],
                [$fixture['student']->student_number, 'Dela Cruz, Juan', 'Regular', '1.75'],
            ],
            'Y2 1st Sem' => [
                ['Period', 'Year 2 · 1st Semester', 'Academic Year', 'AY 2024-2025'],
                ['Program / Curriculum', 'BSIT-GRD · BSIT-GRD-2023', 'Period Key (do not edit)', '2|'.Term::TypeFirstSemester],
                ['', '', '', ''],
                ['Student Number', 'Student Name', 'Status', 'GRD-201'],
                [$fixture['student']->student_number, 'Dela Cruz, Juan', 'Regular', 'CREDIT'],
            ],
        ]);

        $service = app(CohortGradeMatrixService::class);
        $preview = $service->previewMatrix(
            path: $workbookPath,
            program: $fixture['program'],
            curriculum: $fixture['curriculum'],
            yearLevel: 2,
            termType: Term::TypeFirstSemester,
            extension: 'xlsx',
            entryAcademicYear: $fixture['ay2023'],
        );

        // GRD-201 (active open-term CourseEnrollment) is flagged as a blocking error and excluded from changes,
        // while GRD-101 (prior 1st-year subject) remains ready to apply!
        $this->assertSame(1, $preview['summary']['error_count']);
        $this->assertSame(1, $preview['summary']['changes_total']);
        $this->assertSame('GRD-201', $preview['errors'][0]['subject_code']);
        $this->assertSame('CREDIT', $preview['errors'][0]['raw_value']);
        $this->assertStringContainsString('currently enrolled', $preview['errors'][0]['message']);
        $this->assertStringContainsString('class grade sheet', $preview['errors'][0]['message']);
        $this->assertSame('GRD-101', $preview['changes'][0]['subject_code']);

        // Committing the validated preview changes records GRD-101 cleanly and never creates GRD-201 prior credit.
        $commitResult = $service->commitMatrix($registrar, $preview['changes'], $fixture['program']);
        $this->assertSame(1, $commitResult['total_applied']);
        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $fixture['student']->id,
            'course_specification_id' => $fixture['specY1S1']->id,
            'final_grade' => '1.75',
            'state' => PriorAcademicCredit::StateActive,
        ]);
        $this->assertDatabaseMissing('prior_academic_credits', [
            'student_profile_id' => $fixture['student']->id,
            'course_specification_id' => $fixture['specY2S1']->id,
        ]);

        // Direct commitMatrix() with a colliding cell must fail atomically and roll back earlier valid cells too.
        try {
            $service->commitMatrix($registrar, [
                [
                    'student_profile_id' => $fixture['student']->id,
                    'course_specification_id' => $fixture['specY1S2']->id,
                    'curriculum_entry_id' => $fixture['entryY1S2']->id,
                    'subject_code' => 'GRD-102',
                    'academic_year_label' => 'AY 2023-2024',
                    'term_label' => '2nd Semester',
                    'year_level' => 1,
                    'final_grade' => '2.00',
                    'result_status' => PriorAcademicCredit::ResultPassed,
                    'is_external_transfer' => false,
                ],
                [
                    'student_profile_id' => $fixture['student']->id,
                    'course_specification_id' => $fixture['specY2S1']->id,
                    'curriculum_entry_id' => $fixture['entryY2S1']->id,
                    'subject_code' => 'GRD-201',
                    'academic_year_label' => 'AY 2024-2025',
                    'term_label' => '1st Semester',
                    'year_level' => 2,
                    'final_grade' => 'TC',
                    'result_status' => PriorAcademicCredit::ResultCredited,
                    'is_external_transfer' => true,
                ],
            ], $fixture['program']);

            $this->fail('Expected commitMatrix() to block active-enrollment collision atomically.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('GRD-201', collect($exception->errors())->flatten()->implode(' '));
        }

        $this->assertDatabaseMissing('prior_academic_credits', [
            'student_profile_id' => $fixture['student']->id,
            'course_specification_id' => $fixture['specY1S2']->id,
        ]);
    }

    public function test_concurrent_enrollment_between_preview_and_commit_blocks_livewire_commit_and_refreshes_preview(): void
    {
        Notification::fake();

        $this->registrar();
        $fixture = $this->createCurriculumAndStudentFixture();

        $workbookPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => [
                ['Period', 'Year 1 · 1st Semester', 'Academic Year', 'AY 2023-2024'],
                ['Program / Curriculum', 'BSIT-GRD · BSIT-GRD-2023', 'Period Key (do not edit)', '1|'.Term::TypeFirstSemester],
                ['', '', '', ''],
                ['Student Number', 'Student Name', 'Status', 'GRD-101', 'GRD-102'],
                [$fixture['student']->student_number, 'Dela Cruz, Juan', 'Regular', '1.75', '2.00'],
            ],
        ]);
        $upload = UploadedFile::fake()->createWithContent(
            'concurrent-collision.xlsx',
            (string) file_get_contents($workbookPath),
        );

        // Preview runs while student is not yet enrolled in GRD-102 (cached preview shows 2 valid changes, 0 errors).
        $component = Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixture['program']->id)
            ->set('matrixEntryAcademicYearId', $fixture['ay2023']->id)
            ->set('matrixUploadedFile', $upload)
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['chip_counts']['all'] === 2
                && $view['chip_counts']['errors'] === 0);

        // Student is concurrently enrolled in GRD-102 in an active open term before Registrar clicks Apply.
        $activeTerm = Term::factory()->for($fixture['ay2024'])->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);
        $this->enrollStudentInEntry($fixture['student'], $activeTerm, $fixture['entryY1S2']);

        // Commit must fail atomically (neither GRD-101 nor GRD-102 saved) and invalidate stale preview cache!
        $component->call('commitGradeMatrix')
            ->assertSet('lastMatrixSummary', null)
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['chip_counts']['all'] === 1
                && $view['chip_counts']['errors'] === 1
                && $view['error_items'][0]['subject_code'] === 'GRD-102');

        $this->assertSame(0, PriorAcademicCredit::query()->where('student_profile_id', $fixture['student']->id)->count());
    }

    public function test_record_prior_academic_credits_entrypoints_block_open_term_course_id_and_unreleased_roster_collisions(): void
    {
        $registrar = $this->registrar();
        $fixture = $this->createCurriculumAndStudentFixture();
        $service = app(RecordPriorAcademicCredits::class);

        $activeTerm = Term::factory()->for($fixture['ay2024'])->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);

        // Enroll student in GRD-201 in an active open term.
        $this->enrollStudentInEntry($fixture['student'], $activeTerm, $fixture['entryY2S1']);

        // Also create an alternate CourseSpecification revision for the same Course (GRD-201) to verify course_id matching.
        $altSpecY2S1 = CourseSpecification::factory()->for($fixture['courseY2S1'])->create([
            'revision_code' => 'REV-2',
            'title' => 'GRD-201 Revised',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);

        // 1. upsertPriorCredit blocks both exact spec and alternate spec sharing course_id.
        foreach ([$fixture['specY2S1'], $altSpecY2S1] as $targetSpec) {
            try {
                $service->upsertPriorCredit($fixture['student'], [
                    'course_specification_id' => $targetSpec->id,
                    'final_grade' => '1.50',
                    'result_status' => PriorAcademicCredit::ResultPassed,
                ], $registrar);
                $this->fail('Expected upsertPriorCredit to reject active open-term course collision.');
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->implode(' ');
                $this->assertStringContainsString('currently enrolled', $message);
                $this->assertStringContainsString('GRD-201', $message);
            }
        }

        // 2. appendCredits rolls back atomically if any item collides.
        try {
            $service->appendCredits($fixture['student'], [
                [
                    'course_specification_id' => $fixture['specY1S1']->id,
                    'final_grade' => '1.75',
                    'result_status' => PriorAcademicCredit::ResultPassed,
                ],
                [
                    'course_specification_id' => $fixture['specY2S1']->id,
                    'final_grade' => 'CREDIT',
                    'result_status' => PriorAcademicCredit::ResultCredited,
                ],
            ], $registrar);
            $this->fail('Expected appendCredits to reject active open-term collision.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('prior_credits.1.course_specification_id', $exception->errors());
        }
        $this->assertSame(0, PriorAcademicCredit::query()->where('student_profile_id', $fixture['student']->id)->count());

        // 3. applyCompletedThroughTerm through Year 2 Sem 1 is blocked (unless GRD-201 is marked not_taken),
        //    while Year 1 Sem 2 succeeds cleanly!
        try {
            $service->applyCompletedThroughTerm($fixture['student'], 2, Term::TypeFirstSemester, $registrar);
            $this->fail('Expected applyCompletedThroughTerm through active Y2S1 to be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('completed_through_term_type', $exception->errors());
        }

        $y1Result = $service->applyCompletedThroughTerm($fixture['student'], 1, Term::TypeSecondSemester, $registrar);
        $this->assertSame(2, $y1Result['created']);

        // 4. syncChecklistCredits & syncChecklistWithOutcomes & applyCurriculumExceptions block GRD-201.
        try {
            $service->syncChecklistCredits(
                profile: $fixture['student'],
                selectedEntryIds: [$fixture['entryY1S1']->id, $fixture['entryY1S2']->id, $fixture['entryY2S1']->id],
                actor: $registrar,
            );
            $this->fail('Expected syncChecklistCredits to reject active open-term course.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('selected_entry_ids', $exception->errors());
        }

        try {
            $service->syncChecklistWithOutcomes(
                profile: $fixture['student'],
                outcomesByEntryId: [
                    $fixture['entryY2S1']->id => ['status' => 'passed', 'passed_grade' => '1.50'],
                ],
                actor: $registrar,
            );
            $this->fail('Expected syncChecklistWithOutcomes to reject active open-term course.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("entry_outcomes.e{$fixture['entryY2S1']->id}.passed_grade", $exception->errors());
        }

        try {
            $service->applyCurriculumExceptions(
                profile: $fixture['student'],
                exceptions: [
                    ['curriculum_entry_id' => $fixture['entryY2S1']->id, 'status' => 'failed', 'final_grade' => '5.00'],
                ],
                actor: $registrar,
            );
            $this->fail('Expected applyCurriculumExceptions to reject active open-term course.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('prior_exceptions', $exception->errors());
        }

        // 5. Unreleased active GradeRosterRow in a closed term also blocks prior-credit import.
        $closedTerm = Term::factory()->for($fixture['ay2023'])->create([
            'label' => 'Second Semester',
            'type' => Term::TypeSecondSemester,
            'state' => Term::StateClosed,
        ]);
        $extraCourse = Course::factory()->create(['code' => 'GRD-301']);
        $extraSpec = CourseSpecification::factory()->for($extraCourse)->create(['state' => CourseSpecification::StateActive]);
        $extraEntry = CurriculumEntry::factory()->for($fixture['curriculum'])->for($extraSpec, 'courseSpecification')->create([
            'year_level' => '3',
            'term_type' => Term::TypeFirstSemester,
            'term_label' => 'First Semester',
        ]);
        $closedCourseEnrollment = $this->enrollStudentInEntry($fixture['student'], $closedTerm, $extraEntry);
        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $closedCourseEnrollment->term_offering_id,
            'section_id' => $closedCourseEnrollment->section_id,
            'state' => GradeRoster::StateDraft,
        ]);
        GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $closedCourseEnrollment->id,
            'is_current_membership' => true,
            'released_at' => null,
        ]);

        try {
            $service->upsertPriorCredit($fixture['student'], [
                'course_specification_id' => $extraSpec->id,
                'final_grade' => '1.25',
                'result_status' => PriorAcademicCredit::ResultPassed,
            ], $registrar);
            $this->fail('Expected unreleased active GradeRosterRow to block prior-credit import.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('unreleased grade sheet', collect($exception->errors())->flatten()->implode(' '));
        }
    }

    public function test_dropped_withdrawn_superseded_and_closed_released_enrollments_do_not_block_prior_credit_import(): void
    {
        $registrar = $this->registrar();
        $fixture = $this->createCurriculumAndStudentFixture();
        $service = app(RecordPriorAcademicCredits::class);

        $activeTerm = Term::factory()->for($fixture['ay2024'])->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);
        $closedTerm = Term::factory()->for($fixture['ay2023'])->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateClosed,
        ]);

        // 1. Dropped enrollment in an active open term does NOT block.
        $droppedCe = $this->enrollStudentInEntry($fixture['student'], $activeTerm, $fixture['entryY1S1']);
        $droppedCe->update([
            'status' => CourseEnrollment::StatusDropped,
            'is_current' => false,
            'dropped_at' => now(),
        ]);

        // 2. Withdrawn enrollment in an active open term does NOT block.
        $withdrawnCe = $this->enrollStudentInEntry($fixture['student'], $activeTerm, $fixture['entryY1S2']);
        $withdrawnCe->update([
            'status' => CourseEnrollment::StatusWithdrawn,
            'is_current' => false,
            'withdrawn_at' => now(),
        ]);

        // 3. Closed term with a released GradeRosterRow does NOT block historical import.
        $closedCe = $this->enrollStudentInEntry($fixture['student'], $closedTerm, $fixture['entryY2S1']);
        $releasedRoster = GradeRoster::factory()->create([
            'term_offering_id' => $closedCe->term_offering_id,
            'section_id' => $closedCe->section_id,
            'state' => GradeRoster::StateReleased,
            'released_at' => now(),
        ]);
        $releasedRow = GradeRosterRow::factory()->create([
            'grade_roster_id' => $releasedRoster->id,
            'course_enrollment_id' => $closedCe->id,
            'is_current_membership' => true,
            'current_outcome_code' => '5.00',
            'current_outcome_category' => GradeRosterRow::CategoryFailed,
            'released_at' => now(),
        ]);
        GradeOutcomeEvent::factory()->for($releasedRow, 'row')->create([
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => '5.00',
            'new_value' => '5.00',
            'released_at' => now(),
        ]);

        $c1 = $service->upsertPriorCredit($fixture['student'], [
            'course_specification_id' => $fixture['specY1S1']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'final_grade' => '1.75',
            'result_status' => PriorAcademicCredit::ResultPassed,
        ], $registrar);

        $c2 = $service->upsertPriorCredit($fixture['student'], [
            'course_specification_id' => $fixture['specY1S2']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => 'Second Semester',
            'year_level' => 1,
            'final_grade' => 'TC',
            'result_status' => PriorAcademicCredit::ResultCredited,
            'is_external_transfer' => true,
        ], $registrar);

        $c3 = $service->upsertPriorCredit($fixture['student'], [
            'course_specification_id' => $fixture['specY2S1']->id,
            'academic_year_label' => 'AY 2022-2023',
            'term_label' => 'First Semester',
            'year_level' => 2,
            'final_grade' => 'CREDIT',
            'result_status' => PriorAcademicCredit::ResultCredited,
        ], $registrar);

        $this->assertSame('1.75', $c1->final_grade);
        $this->assertSame('TC', $c2->final_grade);
        $this->assertSame('CREDIT', $c3->final_grade);
    }

    /**
     * @return array{
     *     ay2023: AcademicYear,
     *     ay2024: AcademicYear,
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     courseY2S1: Course,
     *     specY1S1: CourseSpecification,
     *     specY1S2: CourseSpecification,
     *     specY2S1: CourseSpecification,
     *     entryY1S1: CurriculumEntry,
     *     entryY1S2: CurriculumEntry,
     *     entryY2S1: CurriculumEntry,
     *     student: StudentProfile
     * }
     */
    private function createCurriculumAndStudentFixture(): array
    {
        $ay2023 = AcademicYear::factory()->create([
            'label' => 'AY 2023-2024',
            'starts_on' => '2023-08-01',
            'ends_on' => '2024-06-30',
            'state' => AcademicYear::StateClosed,
        ]);
        $ay2024 = AcademicYear::factory()->create([
            'label' => 'AY 2024-2025',
            'starts_on' => '2024-08-01',
            'ends_on' => '2025-06-30',
            'state' => AcademicYear::StateActive,
        ]);

        $program = Program::factory()->create([
            'code' => 'BSIT-GRD',
            'name' => 'BS Information Technology (Guard Test)',
            'duration_years' => 4,
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'version_code' => 'BSIT-GRD-2023',
            'state' => CurriculumVersion::StateActive,
        ]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_year_id' => $ay2023->id,
        ]);

        [$specY1S1, $entryY1S1] = $this->attachSubject($curriculum, 'GRD-101', 1, Term::TypeFirstSemester);
        [$specY1S2, $entryY1S2] = $this->attachSubject($curriculum, 'GRD-102', 1, Term::TypeSecondSemester);
        [$specY2S1, $entryY2S1, $courseY2S1] = $this->attachSubject($curriculum, 'GRD-201', 2, Term::TypeFirstSemester);

        $student = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-9901',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'entry_academic_year_id' => $ay2023->id,
        ]);

        return [
            'ay2023' => $ay2023,
            'ay2024' => $ay2024,
            'program' => $program,
            'curriculum' => $curriculum,
            'courseY2S1' => $courseY2S1,
            'specY1S1' => $specY1S1,
            'specY1S2' => $specY1S2,
            'specY2S1' => $specY2S1,
            'entryY1S1' => $entryY1S1,
            'entryY1S2' => $entryY1S2,
            'entryY2S1' => $entryY2S1,
            'student' => $student,
        ];
    }

    /**
     * @return array{0: CourseSpecification, 1: CurriculumEntry, 2: Course}
     */
    private function attachSubject(CurriculumVersion $curriculum, string $code, int $yearLevel, string $termType): array
    {
        $course = Course::factory()->create(['code' => $code]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => $code.' Subject',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'year_level' => (string) $yearLevel,
            'term_type' => $termType,
            'term_label' => match ($termType) {
                Term::TypeSecondSemester => 'Second Semester',
                Term::TypeSpecialTerm => 'Summer',
                default => 'First Semester',
            },
            'sequence' => 1,
        ]);

        return [$spec, $entry, $course];
    }

    private function enrollStudentInEntry(
        StudentProfile $student,
        Term $term,
        CurriculumEntry $entry,
        ?TermCohort $studentSection = null,
    ): CourseEnrollment {
        $enrollment = Enrollment::query()
            ->where('student_profile_id', $student->id)
            ->where('term_id', $term->id)
            ->first();

        if (! $enrollment instanceof Enrollment) {
            $enrollment = Enrollment::factory()->for($student)->for($term)->create([
                'student_section_id' => $studentSection?->id,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'status' => 'officially_enrolled',
                'officially_enrolled_at' => now(),
            ]);
        }

        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create();
        $timetable = PublishedTimetableVersion::query()->where('term_id', $term->id)->first()
            ?? PublishedTimetableVersion::factory()->for($term)->create();

        return CourseEnrollment::factory()
            ->for($enrollment)
            ->for($offering, 'termOffering')
            ->for($section)
            ->for($timetable, 'publishedTimetableVersion')
            ->create([
                'status' => CourseEnrollment::StatusActive,
                'is_current' => true,
            ]);
    }

    /**
     * @param  array<string, list<list<float|int|string>>>  $sheets
     */
    private function createSyntheticWorkbook(array $sheets): string
    {
        $dir = storage_path('app/private/exports');
        File::ensureDirectoryExists($dir);
        $path = $dir.DIRECTORY_SEPARATOR.'test-guard-workbook-'.uniqid('', true).'.xlsx';
        $this->tempPaths[] = $path;

        $writer = new XlsxWriter;
        $writer->openToFile($path);

        try {
            $first = true;
            foreach ($sheets as $name => $rows) {
                $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $first = false;
                $sheet->setName($name);
                foreach ($rows as $values) {
                    $writer->addRow(Row::fromValues($values));
                }
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    private function registrar(): User
    {
        Role::query()->where('name', 'student')->where('guard_name', 'web')->first()
            ?? Role::query()->firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

        $role = Role::query()->where('name', User::StaffRoleRegistrar)->where('guard_name', 'web')->first()
            ?? Role::query()->firstOrCreate(['name' => User::StaffRoleRegistrar, 'guard_name' => 'web']);

        foreach (['manage-schedules', 'approve-documents'] as $permName) {
            $perm = Permission::query()->where('name', $permName)->where('guard_name', 'web')->first()
                ?? Permission::findOrCreate($permName, 'web');
            if (! $role->hasPermissionTo($perm)) {
                $role->givePermissionTo($perm);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);

        return $user;
    }
}
