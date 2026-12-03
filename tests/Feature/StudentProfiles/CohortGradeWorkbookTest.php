<?php

namespace Tests\Feature\StudentProfiles;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\StudentProfiles\CohortGradeMatrixService;
use App\Actions\StudentProfiles\RecordPriorAcademicCredits;
use App\Filament\Resources\StudentProfiles\Pages\ImportOngoingStudentsSpreadsheet;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class CohortGradeWorkbookTest extends TestCase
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

    public function test_auto_locked_curriculum_from_program_and_batch_with_shifter_override_toggle(): void
    {
        $this->staff(User::StaffRoleRegistrar);

        $ay2023 = AcademicYear::factory()->create([
            'label' => 'AY 2023-2024',
            'starts_on' => '2023-08-01',
            'ends_on' => '2024-06-30',
            'state' => AcademicYear::StateClosed,
        ]);
        $ay2025 = AcademicYear::factory()->create([
            'label' => 'AY 2025-2026',
            'starts_on' => '2025-08-01',
            'ends_on' => '2026-06-30',
            'state' => AcademicYear::StateActive,
        ]);

        $program = Program::factory()->create([
            'code' => 'BSIT-WB',
            'name' => 'BS Information Technology (Workbook)',
            'duration_years' => 4,
            'is_active' => true,
        ]);

        $curr2023 = CurriculumVersion::factory()->for($program)->create([
            'version_code' => 'BSIT-2023',
            'state' => CurriculumVersion::StateSuperseded,
        ]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curr2023->id,
            'academic_year_id' => $ay2023->id,
        ]);

        $curr2025 = CurriculumVersion::factory()->for($program)->create([
            'version_code' => 'BSIT-2025',
            'state' => CurriculumVersion::StateActive,
        ]);
        CurriculumVersionBatch::query()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curr2025->id,
            'academic_year_id' => $ay2025->id,
        ]);

        $this->attachSampleSubject($curr2023, 'WBGE 1', 1, Term::TypeFirstSemester);
        $this->attachSampleSubject($curr2025, 'WBGE 2', 1, Term::TypeFirstSemester);

        $component = Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $program->id)
            // Defaults to latest batch (AY 2025-2026 -> BSIT-2025) and locks curriculum.
            ->assertSet('matrixEntryAcademicYearId', $ay2025->id)
            ->assertSet('matrixCurriculumVersionId', $curr2025->id)
            ->assertSet('matrixOverrideCurriculum', false)
            ->assertSee('Change curriculum (shifters/unmapped)')
            // Switching Batch to AY 2023-2024 auto-resolves & locks retired BSIT-2023!
            ->set('matrixEntryAcademicYearId', $ay2023->id)
            ->assertSet('matrixCurriculumVersionId', $curr2023->id)
            ->assertSet('matrixOverrideCurriculum', false)
            ->assertSee('BSIT-2023')
            // Clicking override unlocks dropdown so shifters can select BSIT-2025.
            ->call('toggleMatrixCurriculumOverride')
            ->assertSet('matrixOverrideCurriculum', true)
            ->set('matrixCurriculumVersionId', $curr2025->id)
            ->assertSet('matrixCurriculumVersionId', $curr2025->id)
            ->assertSee('Use batch default (BSIT-2023)')
            // Toggling back restores locked batch default BSIT-2023.
            ->call('toggleMatrixCurriculumOverride')
            ->assertSet('matrixOverrideCurriculum', false)
            ->assertSet('matrixCurriculumVersionId', $curr2023->id);

        $this->assertNotNull($component);
    }

    public function test_optional_section_filter_hidden_for_pre_enrollment_batch_and_scopes_when_enrolled(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $studentA = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-7101',
            'first_name' => 'Alpha',
            'last_name' => 'Uno',
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);
        $studentB = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-7102',
            'first_name' => 'Beta',
            'last_name' => 'Dos',
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        // Pre-enrollment cohort: zero Enrollment rows -> Section filter is completely hidden!
        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->assertSet('matrixStudentSectionId', null)
            ->assertDontSee('Filter by enrolled Section')
            ->assertViewHas('matrixCohortCount', 2);

        // Now enroll students into an active term with sections BSIT-2A and BSIT-2B.
        $activeAy = AcademicYear::factory()->create([
            'label' => 'AY 2024-2025',
            'starts_on' => '2024-08-01',
            'ends_on' => '2025-06-30',
            'state' => AcademicYear::StateActive,
        ]);
        $activeTerm = Term::factory()->for($activeAy)->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
        ]);

        $section2A = TermCohort::factory()->create([
            'term_id' => $activeTerm->id,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'reference' => 'BSIT-2A',
        ]);
        $section2B = TermCohort::factory()->create([
            'term_id' => $activeTerm->id,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'reference' => 'BSIT-2B',
        ]);

        Enrollment::factory()->for($studentA)->for($activeTerm)->create([
            'student_section_id' => $section2A->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
        ]);
        Enrollment::factory()->for($studentB)->for($activeTerm)->create([
            'student_section_id' => $section2B->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
        ]);

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->assertSee('Filter by enrolled Section')
            ->assertSee('All students in batch')
            ->assertSee('BSIT-2A')
            ->assertViewHas('matrixCohortCount', 2)
            ->set('matrixStudentSectionId', $section2A->id)
            ->assertViewHas('matrixCohortCount', 1);

        // Exported workbook scoped to section2A includes only studentA.
        $service = app(CohortGradeMatrixService::class);
        $path = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [['year_level' => 1, 'term_type' => Term::TypeFirstSemester]],
            entryAcademicYear: $fixtures['ay2023'],
            studentSectionId: $section2A->id,
        );
        $this->tempPaths[] = $path;

        $rows = $this->readWorkbookSheets($path)['Y1 1st Sem'] ?? [];
        $headerIdx = $this->findHeaderRowIndex($rows);
        $studentNumbers = array_column(array_slice($rows, $headerIdx + 1), 0);
        $this->assertSame(['SIA-2023-7101'], $studentNumbers);
    }

    public function test_one_click_roster_to_matrix_handoff_prepopulates_exact_imported_batch(): void
    {
        Notification::fake();

        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $rosterPath = $this->createSyntheticWorkbook([
            'Students' => [
                ['Student Number', 'First Name', 'Middle Name', 'Last Name', 'Email', 'Academic Standing'],
                ['SIA-2023-7201', 'Clara', '', 'Mendoza', 'clara.mendoza@example.test', 'Regular'],
            ],
        ]);

        $upload = UploadedFile::fake()->createWithContent(
            'roster-handoff.xlsx',
            (string) file_get_contents($rosterPath),
        );

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->set('programId', $fixtures['program']->id)
            ->set('curriculumVersionId', $fixtures['curriculum']->id)
            ->set('entryAcademicYearId', $fixtures['ay2023']->id)
            ->set('completedThroughKey', '1|'.Term::TypeSecondSemester)
            ->set('uploadedFile', $upload)
            ->call('commitImport')
            ->assertSee('Next: Download grade sheet for this batch')
            ->call('openMatrixForLastImport')
            ->assertSet('workspaceMode', 'matrix')
            ->assertSet('matrixProgramId', $fixtures['program']->id)
            ->assertSet('matrixCurriculumVersionId', $fixtures['curriculum']->id)
            ->assertSet('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->assertSet('matrixTermKey', '1|'.Term::TypeSecondSemester);
    }

    public function test_multi_tab_workbook_export_and_single_pass_upload_commit_with_per_tab_ay_and_single_term_option(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $student = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-7301',
            'first_name' => 'Diego',
            'last_name' => 'Navarro',
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        $service = app(CohortGradeMatrixService::class);

        // Single-term range exports 1 term sheet + Instructions.
        $singlePath = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [['year_level' => 1, 'term_type' => Term::TypeSecondSemester]],
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->tempPaths[] = $singlePath;
        $this->assertSame(['Y1 2nd Sem', 'Instructions'], array_keys($this->readWorkbookSheets($singlePath)));

        // Multi-term range up to Year 2 1st Sem exports 3 term sheets + Instructions with auto-derived AYs.
        $multiPath = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [
                ['year_level' => 1, 'term_type' => Term::TypeFirstSemester],
                ['year_level' => 1, 'term_type' => Term::TypeSecondSemester],
                ['year_level' => 2, 'term_type' => Term::TypeFirstSemester],
            ],
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->tempPaths[] = $multiPath;

        $sheets = $this->readWorkbookSheets($multiPath);
        $this->assertSame(['Y1 1st Sem', 'Y1 2nd Sem', 'Y2 1st Sem', 'Instructions'], array_keys($sheets));
        $this->assertSame('AY 2023-2024', $sheets['Y1 1st Sem'][0][3]);
        $this->assertSame('AY 2023-2024', $sheets['Y1 2nd Sem'][0][3]);
        $this->assertSame('AY 2024-2025', $sheets['Y2 1st Sem'][0][3]);

        // Fill grades across all 3 tabs (col 4 = Subject 1 after Student #, Name, Status, Prior History / Notes) and override Y2 1st Sem AY header in cell D1.
        $y1s1Header = $this->findHeaderRowIndex($sheets['Y1 1st Sem']);
        $y1s2Header = $this->findHeaderRowIndex($sheets['Y1 2nd Sem']);
        $y2s1Header = $this->findHeaderRowIndex($sheets['Y2 1st Sem']);

        $this->assertSame('Prior History / Notes', $sheets['Y1 1st Sem'][$y1s1Header][3]);

        $sheets['Y1 1st Sem'][$y1s1Header + 1][4] = '1.50';
        $sheets['Y1 2nd Sem'][$y1s2Header + 1][4] = '1.75';
        $sheets['Y2 1st Sem'][0][3] = 'AY 2025-2026';
        $sheets['Y2 1st Sem'][$y2s1Header + 1][4] = '2.00';

        $editedPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => $sheets['Y1 1st Sem'],
            'Y1 2nd Sem' => $sheets['Y1 2nd Sem'],
            'Y2 1st Sem' => $sheets['Y2 1st Sem'],
            'Instructions' => $sheets['Instructions'],
        ]);

        $upload = UploadedFile::fake()->createWithContent(
            'multi-tab-grades.xlsx',
            (string) file_get_contents($editedPath),
        );

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->set('matrixTermKey', '2|'.Term::TypeFirstSemester)
            ->set('matrixUploadedFile', $upload)
            ->call('openConfirmMatrixModal')
            ->call('commitGradeMatrix')
            ->assertSet('lastMatrixSummary.total_applied', 3)
            ->assertSet('lastMatrixSummary.created_cells', 3)
            ->assertSet('lastMatrixSummary.students_affected', 1);

        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $student->id,
            'course_specification_id' => $fixtures['specY1S1']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => '1st Semester',
            'year_level' => 1,
            'final_grade' => '1.50',
            'state' => PriorAcademicCredit::StateActive,
        ]);
        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $student->id,
            'course_specification_id' => $fixtures['specY1S2']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => '2nd Semester',
            'year_level' => 1,
            'final_grade' => '1.75',
            'state' => PriorAcademicCredit::StateActive,
        ]);
        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $student->id,
            'course_specification_id' => $fixtures['specY2S1']->id,
            'academic_year_label' => 'AY 2025-2026',
            'term_label' => '1st Semester',
            'year_level' => 2,
            'final_grade' => '2.00',
            'state' => PriorAcademicCredit::StateActive,
        ]);
    }

    public function test_retake_preservation_keeps_failed_and_passing_attempts_across_tabs_and_round_trips_losslessly(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $student = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-7401',
            'first_name' => 'Elena',
            'last_name' => 'Torres',
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        $service = app(CohortGradeMatrixService::class);
        $exportedPath = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [
                ['year_level' => 1, 'term_type' => Term::TypeFirstSemester],
                ['year_level' => 1, 'term_type' => Term::TypeSecondSemester],
            ],
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->tempPaths[] = $exportedPath;

        $sheets = $this->readWorkbookSheets($exportedPath);
        $y1s1Header = $this->findHeaderRowIndex($sheets['Y1 1st Sem']);
        $y1s2Header = $this->findHeaderRowIndex($sheets['Y1 2nd Sem']);

        // Y1 1st Sem: student fails WB-101 with 5.00 (col 4 = Subject 1 after Prior History / Notes).
        $sheets['Y1 1st Sem'][$y1s1Header + 1][4] = '5.00';

        // Y1 2nd Sem: add retake column WB-101 and record passing retake 2.25 alongside Y1S2 subject 1.50.
        $sheets['Y1 2nd Sem'][$y1s2Header][] = $fixtures['courseY1S1']->code.' — '.$fixtures['specY1S1']->title;
        $sheets['Y1 2nd Sem'][$y1s2Header + 1][4] = '1.50';
        $sheets['Y1 2nd Sem'][$y1s2Header + 1][5] = '2.25';

        $editedPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => $sheets['Y1 1st Sem'],
            'Y1 2nd Sem' => $sheets['Y1 2nd Sem'],
            'Instructions' => $sheets['Instructions'],
        ]);

        $preview = $service->previewMatrix(
            path: $editedPath,
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            yearLevel: 1,
            termType: Term::TypeSecondSemester,
            extension: 'xlsx',
            entryAcademicYear: $fixtures['ay2023'],
        );

        $this->assertSame(0, $preview['summary']['error_count']);
        $this->assertSame(3, $preview['summary']['changes_total']);

        $commit = $service->commitMatrix(auth()->user(), $preview['changes'], $fixtures['program']);
        $this->assertSame(3, $commit['total_applied']);

        // BOTH 5.00 (Y1 1st Sem) and 2.25 (Y1 2nd Sem) survive as separate ACTIVE PriorAcademicCredit rows!
        $attempts = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $student->id)
            ->where('course_specification_id', $fixtures['specY1S1']->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $attempts);
        $this->assertSame('5.00', $attempts[0]->final_grade);
        $this->assertSame(PriorAcademicCredit::ResultFailed, $attempts[0]->result_status);
        $this->assertSame('1st Semester', $attempts[0]->term_label);

        $this->assertSame('2.25', $attempts[1]->final_grade);
        $this->assertSame(PriorAcademicCredit::ResultPassed, $attempts[1]->result_status);
        $this->assertSame('2nd Semester', $attempts[1]->term_label);

        // Re-exporting includes both 5.00 on Y1 1st Sem and 2.25 on Y1 2nd Sem, and re-preview yields 0 changes!
        $reExportedPath = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [
                ['year_level' => 1, 'term_type' => Term::TypeFirstSemester],
                ['year_level' => 1, 'term_type' => Term::TypeSecondSemester],
            ],
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->tempPaths[] = $reExportedPath;

        $reSheets = $this->readWorkbookSheets($reExportedPath);
        $reY1s1Header = $this->findHeaderRowIndex($reSheets['Y1 1st Sem']);
        $reY1s2Header = $this->findHeaderRowIndex($reSheets['Y1 2nd Sem']);
        $this->assertSame('5.00', $reSheets['Y1 1st Sem'][$reY1s1Header + 1][4]);
        $this->assertSame('1.50', $reSheets['Y1 2nd Sem'][$reY1s2Header + 1][4]);
        $this->assertSame('2.25', $reSheets['Y1 2nd Sem'][$reY1s2Header + 1][5]);

        $rePreview = $service->previewMatrix(
            path: $reExportedPath,
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            yearLevel: 1,
            termType: Term::TypeSecondSemester,
            extension: 'xlsx',
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->assertSame(0, $rePreview['summary']['changes_total']);
        $this->assertSame([], $rePreview['summary']['unmatched_subject_columns']);
        $this->assertSame(3, $rePreview['summary']['unchanged_count']);
    }

    public function test_cross_program_student_number_is_flagged_as_error_and_never_mutated(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $otherProgram = Program::factory()->create([
            'code' => 'BSHM-WB',
            'name' => 'BS Hospitality Management (Workbook)',
            'duration_years' => 4,
            'is_active' => true,
        ]);
        $otherCurriculum = CurriculumVersion::factory()->for($otherProgram)->create([
            'version_code' => 'BSHM-2023',
            'state' => CurriculumVersion::StateActive,
        ]);

        $bshmStudent = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-8888',
            'first_name' => 'Mina',
            'last_name' => 'Cross',
            'program_id' => $otherProgram->id,
            'curriculum_version_id' => $otherCurriculum->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        $workbookPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => [
                ['Period', 'Year 1 · 1st Semester', 'Academic Year', 'AY 2023-2024'],
                ['Program / Curriculum', 'BSIT-WB · BSIT-WB-2023', 'Period Key (do not edit)', '1|'.Term::TypeFirstSemester],
                ['', '', '', ''],
                ['Student Number', 'Student Name', 'Status', $fixtures['courseY1S1']->code],
                ['SIA-2023-8888', 'Cross, Mina', 'Regular', '1.25'],
            ],
        ]);

        $preview = app(CohortGradeMatrixService::class)->previewMatrix(
            path: $workbookPath,
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            yearLevel: 1,
            termType: Term::TypeFirstSemester,
            extension: 'xlsx',
            entryAcademicYear: $fixtures['ay2023'],
        );

        $this->assertSame(0, $preview['summary']['changes_total']);
        $this->assertSame(1, $preview['summary']['error_count']);
        $this->assertStringContainsString('BSHM-WB', $preview['errors'][0]['message']);
        $this->assertStringContainsString($fixtures['program']->code, $preview['errors'][0]['message']);

        // Also assert Livewire commit leaves the BSHM student completely untouched.
        $upload = UploadedFile::fake()->createWithContent(
            'cross-program.xlsx',
            (string) file_get_contents($workbookPath),
        );

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->set('matrixUploadedFile', $upload)
            ->call('commitGradeMatrix');

        $this->assertSame(0, PriorAcademicCredit::query()->where('student_profile_id', $bshmStudent->id)->count());
    }

    public function test_preview_caching_avoids_reparsing_workbook_across_livewire_requests(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-7501',
            'first_name' => 'Marco',
            'last_name' => 'Cached',
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        $workbookPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => [
                ['Period', 'Year 1 · 1st Semester', 'Academic Year', 'AY 2023-2024'],
                ['Program / Curriculum', 'BSIT-MT · BSIT-MT-2023', 'Period Key (do not edit)', '1|'.Term::TypeFirstSemester],
                ['', '', '', ''],
                ['Student Number', 'Student Name', 'Status', $fixtures['courseY1S1']->code],
                ['SIA-2023-7501', 'Cached, Marco', 'Regular', '1.75'],
            ],
        ]);

        $upload = UploadedFile::fake()->createWithContent(
            'cached-preview.xlsx',
            (string) file_get_contents($workbookPath),
        );

        $callCount = 0;
        $realService = app(CohortGradeMatrixService::class);
        $mockService = \Mockery::mock(CohortGradeMatrixService::class, [app(RecordPriorAcademicCredits::class)])
            ->makePartial();
        $mockService->shouldReceive('previewMatrix')
            ->andReturnUsing(function (...$args) use (&$callCount, $realService): array {
                $callCount++;

                return $realService->previewMatrix(...$args);
            });
        app()->instance(CohortGradeMatrixService::class, $mockService);

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->set('matrixUploadedFile', $upload)
            ->call('openConfirmMatrixModal')
            ->call('commitGradeMatrix')
            ->assertSet('lastMatrixSummary.total_applied', 1);

        $this->assertSame(1, $callCount);
    }

    public function test_exported_workbook_sorts_irregular_advising_and_zero_credit_students_first_with_prior_history_notes(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        // 1. Regular with prior credit (alphabetically earliest student number -> should still sort LAST!).
        $regularWithCredit = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-0001',
            'first_name' => 'Alpha',
            'last_name' => 'Regular',
            'academic_standing' => StudentProfile::StandingRegular,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);
        PriorAcademicCredit::query()->create([
            'student_profile_id' => $regularWithCredit->id,
            'course_specification_id' => $fixtures['specY1S1']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => '1st Semester',
            'year_level' => 1,
            'units' => 3,
            'final_grade' => 'CREDIT',
            'result_status' => PriorAcademicCredit::ResultCredited,
            'state' => PriorAcademicCredit::StateActive,
            'recorded_by' => $registrar->id,
            'recorded_at' => now(),
        ]);

        // 2. Regular with zero prior credits -> sorts BEFORE regularWithCredit with Missing prior history.
        StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-0002',
            'first_name' => 'Beta',
            'last_name' => 'ZeroCredit',
            'academic_standing' => StudentProfile::StandingRegular,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);

        // 3. Irregular with 5.00 failure origin on WB-101 -> sorts at TOP with Deficiency note.
        $irregularFailed = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-0003',
            'first_name' => 'Gamma',
            'last_name' => 'Irregular',
            'academic_standing' => StudentProfile::StandingIrregular,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);
        PriorAcademicCredit::query()->create([
            'student_profile_id' => $irregularFailed->id,
            'course_specification_id' => $fixtures['specY1S1']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => '1st Semester',
            'year_level' => 1,
            'units' => 3,
            'final_grade' => '5.00',
            'result_status' => PriorAcademicCredit::ResultFailed,
            'state' => PriorAcademicCredit::StateActive,
            'recorded_by' => $registrar->id,
            'recorded_at' => now(),
        ]);

        // 4. DB standing Regular, but active AdvisingRequired decision + 0 credits -> Tier 0 (very top!) with Irregular (Advising) + Missing prior history.
        $advisingNoCredits = StudentProfile::factory()->create([
            'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
            'student_number' => 'SIA-2023-0004',
            'first_name' => 'Delta',
            'last_name' => 'Advised',
            'academic_standing' => StudentProfile::StandingRegular,
            'program_id' => $fixtures['program']->id,
            'curriculum_version_id' => $fixtures['curriculum']->id,
            'entry_academic_year_id' => $fixtures['ay2023']->id,
        ]);
        AcademicDecision::query()->create([
            'student_profile_id' => $advisingNoCredits->id,
            'term_id' => null,
            'effect' => AcademicDecision::EffectAdvisingRequired,
            'reason' => 'Needs individual advising',
            'effective_from' => now()->subDay()->toDateString(),
            'state' => AcademicDecision::StateActive,
            'recorded_by' => $registrar->id,
            'recorded_at' => now(),
        ]);

        $service = app(CohortGradeMatrixService::class);
        $path = $service->exportWorkbook(
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            periods: [
                ['year_level' => 1, 'term_type' => Term::TypeFirstSemester],
                ['year_level' => 1, 'term_type' => Term::TypeSecondSemester],
            ],
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->tempPaths[] = $path;

        $sheets = $this->readWorkbookSheets($path);
        $y1s1 = $sheets['Y1 1st Sem'];
        $headerIdx = $this->findHeaderRowIndex($y1s1);

        $this->assertSame('Prior History / Notes', $y1s1[$headerIdx][3]);

        $dataRows = array_slice($y1s1, $headerIdx + 1);
        $this->assertSame([
            'SIA-2023-0004', // Irregular (Advising) + zero credits (Tier 0)
            'SIA-2023-0003', // Irregular with 5.00 deficiency (Tier 1)
            'SIA-2023-0002', // Zero credits (Tier 2)
            'SIA-2023-0001', // Regular with prior credit (Tier 3)
        ], array_column($dataRows, 0));

        $this->assertSame('Irregular (Advising)', $dataRows[0][2]);
        $this->assertSame('Missing prior history', $dataRows[0][3]);

        $this->assertSame('Irregular', $dataRows[1][2]);
        $this->assertStringContainsString('Deficiencies: WB-101 (5.00 @ Y1 1st Sem)', $dataRows[1][3]);

        $this->assertSame('Missing prior history', $dataRows[2][3]);
        $this->assertSame('', $dataRows[3][3]);

        // Re-importing the exported workbook safely ignores `Prior History / Notes` as metadata.
        $preview = $service->previewMatrix(
            path: $path,
            program: $fixtures['program'],
            curriculum: $fixtures['curriculum'],
            yearLevel: 1,
            termType: Term::TypeSecondSemester,
            extension: 'xlsx',
            entryAcademicYear: $fixtures['ay2023'],
        );
        $this->assertSame([], $preview['summary']['unmatched_subject_columns']);
        $this->assertSame(0, $preview['summary']['error_count']);
        $this->assertSame(0, $preview['summary']['changes_total']);
    }

    public function test_tab2_corrupt_workbook_error_presets_from_cache_and_preview_filtering_pagination(): void
    {
        $this->staff(User::StaffRoleRegistrar);
        $fixtures = $this->createMultiTermFixture();

        $students = [];
        for ($i = 1; $i <= 30; $i++) {
            $num = str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $students[] = StudentProfile::factory()->create([
                'user_id' => User::factory()->create(['status' => User::StatusActive])->id,
                'student_number' => "SIA-2023-6{$num}",
                'first_name' => "Stu{$i}",
                'last_name' => 'Matrix',
                'program_id' => $fixtures['program']->id,
                'curriculum_version_id' => $fixtures['curriculum']->id,
                'entry_academic_year_id' => $fixtures['ay2023']->id,
            ]);
        }

        // Give student 0 a CREDIT on WB-101 so upgrading it to 1.50 counts as an upgrade.
        PriorAcademicCredit::query()->create([
            'student_profile_id' => $students[0]->id,
            'course_specification_id' => $fixtures['specY1S1']->id,
            'academic_year_label' => 'AY 2023-2024',
            'term_label' => '1st Semester',
            'year_level' => 1,
            'units' => 3,
            'final_grade' => 'CREDIT',
            'result_status' => PriorAcademicCredit::ResultCredited,
            'state' => PriorAcademicCredit::StateActive,
            'recorded_by' => auth()->id(),
            'recorded_at' => now(),
        ]);

        // 1. Corrupt .xlsx upload must surface a visible error on Tab 2 instead of silently returning null!
        $corruptUpload = UploadedFile::fake()->createWithContent('corrupt-workbook.xlsx', 'not-a-valid-zip-xlsx-content');

        Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            ->set('matrixUploadedFile', $corruptUpload)
            ->assertSet('matrixUploadError', fn (?string $err): bool => is_string($err) && $err !== '')
            ->assertSee('could not be read');

        // 2. Multi-tab workbook with 30+ changes + treatments + 1 error tests presets, From-cache, sheet tabs, search, chips & pagination!
        $y1s1Rows = [
            ['Period', 'Year 1 · 1st Semester', 'Academic Year', 'AY 2023-2024'],
            ['Program / Curriculum', 'BSIT-MT · BSIT-MT-2023', 'Period Key (do not edit)', '1|'.Term::TypeFirstSemester],
            ['', '', '', ''],
            ['Student Number', 'Student Name', 'Status', 'Prior History / Notes', $fixtures['courseY1S1']->code],
        ];
        foreach ($students as $idx => $stu) {
            $grade = match ($idx) {
                0 => '1.50', // Upgrade CREDIT -> 1.50
                1 => '5.00', // Failed
                2 => 'INC',  // Incomplete
                3 => 'TC',   // External transfer
                4 => 'BADVAL', // Cell error
                default => '2.00', // New passing
            };
            $y1s1Rows[] = [$stu->student_number, $stu->last_name.', '.$stu->first_name, 'Regular', '', $grade];
        }

        $y1s2Rows = [
            ['Period', 'Year 1 · 2nd Semester', 'Academic Year', 'AY 2023-2024'],
            ['Program / Curriculum', 'BSIT-MT · BSIT-MT-2023', 'Period Key (do not edit)', '1|'.Term::TypeSecondSemester],
            ['', '', '', ''],
            ['Student Number', 'Student Name', 'Status', 'Prior History / Notes', 'WB-102'],
            [$students[0]->student_number, $students[0]->last_name.', '.$students[0]->first_name, 'Regular', '', '1.75'],
        ];

        $validPath = $this->createSyntheticWorkbook([
            'Y1 1st Sem' => $y1s1Rows,
            'Y1 2nd Sem' => $y1s2Rows,
        ]);
        $validUpload = UploadedFile::fake()->createWithContent('paginated-matrix.xlsx', (string) file_get_contents($validPath));

        $previewCalls = 0;
        $realService = app(CohortGradeMatrixService::class);
        $mockService = \Mockery::mock(CohortGradeMatrixService::class, [app(RecordPriorAcademicCredits::class)])
            ->makePartial();
        $mockService->shouldReceive('previewMatrix')
            ->andReturnUsing(function (...$args) use (&$previewCalls, $realService): array {
                $previewCalls++;

                return $realService->previewMatrix(...$args);
            });
        app()->instance(CohortGradeMatrixService::class, $mockService);

        $component = Livewire::test(ImportOngoingStudentsSpreadsheet::class)
            ->call('setWorkspaceMode', 'matrix')
            ->set('matrixProgramId', $fixtures['program']->id)
            ->set('matrixEntryAcademicYearId', $fixtures['ay2023']->id)
            // Quick period presets work cleanly.
            ->call('applyMatrixPeriodPreset', 'years_1_2')
            ->assertSet('matrixFromTermKey', '1|'.Term::TypeFirstSemester)
            ->assertSet('matrixTermKey', '2|'.Term::TypeFirstSemester)
            ->call('applyMatrixPeriodPreset', 'year_1')
            ->assertSet('matrixTermKey', '1|'.Term::TypeSecondSemester)
            // Upload workbook (29 Y1S1 changes + 1 Y1S2 change = 30 changes, 1 error).
            ->set('matrixUploadedFile', $validUpload)
            ->assertSet('matrixUploadError', null)
            // Changing From Period must NOT re-parse the uploaded workbook!
            ->set('matrixFromTermKey', '1|'.Term::TypeFirstSemester)
            // Default pagination shows 25 of 30 changes on page 1, 5 on page 2.
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => count($view['changes_items']) === 25
                && $view['page_state']['total'] === 30
                && $view['page_state']['lastPage'] === 2)
            ->call('setMatrixPage', 2)
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => count($view['changes_items']) === 5
                && $view['page_state']['page'] === 2)
            // Sheet tab filter narrows down to Y1 2nd Sem (1 change).
            ->call('setMatrixSheetTab', 'Y1 2nd Sem')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['total_matching'] === 1
                && $view['changes_items'][0]['subject_code'] === 'WB-102')
            // Treatment filter chips on All tabs isolate Upgrades, Deficiencies, TC, and Errors.
            ->call('setMatrixSheetTab', 'all')
            ->call('setMatrixTreatmentFilter', 'upgrades')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['total_matching'] === 1)
            ->call('setMatrixTreatmentFilter', 'deficiencies')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['total_matching'] === 2)
            ->call('setMatrixTreatmentFilter', 'tc')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['total_matching'] === 1)
            ->call('setMatrixTreatmentFilter', 'errors')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => count($view['error_items']) === 1
                && $view['error_items'][0]['raw_value'] === 'BADVAL')
            // Search works across student numbers and resets filters cleanly.
            ->call('setMatrixTreatmentFilter', 'all')
            ->set('matrixSearch', 'SIA-2023-60004')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['total_matching'] === 1)
            ->call('resetMatrixPreviewFilters')
            ->assertViewHas('matrixPreviewView', fn (array $view): bool => $view['page_state']['total'] === 30);

        $this->assertNotNull($component);
        $this->assertSame(1, $previewCalls);
    }

    private function attachSampleSubject(CurriculumVersion $curriculum, string $code, int $yearLevel, string $termType): CourseSpecification
    {
        $course = Course::factory()->create(['code' => $code]);
        $spec = CourseSpecification::factory()->for($course)->create([
            'title' => $code.' Subject',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);
        CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
            'year_level' => (string) $yearLevel,
            'term_type' => $termType,
            'term_label' => match ($termType) {
                Term::TypeSecondSemester => 'Second Semester',
                Term::TypeSpecialTerm => 'Summer',
                default => 'First Semester',
            },
            'sequence' => 1,
        ]);

        return $spec;
    }

    /**
     * @return array{
     *     ay2023: AcademicYear,
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     courseY1S1: Course,
     *     specY1S1: CourseSpecification,
     *     specY1S2: CourseSpecification,
     *     specY2S1: CourseSpecification
     * }
     */
    private function createMultiTermFixture(): array
    {
        $ay2023 = AcademicYear::factory()->create([
            'label' => 'AY 2023-2024',
            'starts_on' => '2023-08-01',
            'ends_on' => '2024-06-30',
            'state' => AcademicYear::StateClosed,
        ]);

        $program = Program::factory()->create([
            'code' => 'BSIT-MT',
            'name' => 'BS Information Technology (Multi-Tab)',
            'duration_years' => 4,
            'is_active' => true,
        ]);

        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'version_code' => 'BSIT-MT-2023',
            'state' => CurriculumVersion::StateActive,
        ]);

        CurriculumVersionBatch::query()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_year_id' => $ay2023->id,
        ]);

        $courseY1S1 = Course::factory()->create(['code' => 'WB-101']);
        $specY1S1 = CourseSpecification::factory()->for($courseY1S1)->create([
            'title' => 'Intro to Computing',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);
        CurriculumEntry::factory()->for($curriculum)->for($specY1S1, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
            'term_label' => 'First Semester',
            'sequence' => 1,
        ]);

        $specY1S2 = $this->attachSampleSubject($curriculum, 'WB-102', 1, Term::TypeSecondSemester);
        $specY2S1 = $this->attachSampleSubject($curriculum, 'WB-201', 2, Term::TypeFirstSemester);

        return [
            'ay2023' => $ay2023,
            'program' => $program,
            'curriculum' => $curriculum,
            'courseY1S1' => $courseY1S1,
            'specY1S1' => $specY1S1,
            'specY1S2' => $specY1S2,
            'specY2S1' => $specY2S1,
        ];
    }

    /**
     * @param  array<string, list<list<float|int|string>>>  $sheets
     */
    private function createSyntheticWorkbook(array $sheets): string
    {
        $dir = storage_path('app/private/exports');
        File::ensureDirectoryExists($dir);
        $path = $dir.DIRECTORY_SEPARATOR.'test-workbook-'.uniqid('', true).'.xlsx';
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

    /**
     * @return array<string, list<list<string>>>
     */
    private function readWorkbookSheets(string $path): array
    {
        $reader = new XlsxReader;
        $reader->open($path);
        $result = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map('strval', $row->toArray());
                }
                $result[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $result;
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function findHeaderRowIndex(array $rows): int
    {
        foreach ($rows as $index => $cells) {
            if (strtolower(trim((string) ($cells[0] ?? ''))) === 'student number') {
                return $index;
            }
        }

        $this->fail('Could not find Student Number header row in exported sheet.');
    }

    private function staff(string $roleName): User
    {
        $this->findOrCreateRole('student');
        $role = $this->findOrCreateRole($roleName);
        if ($roleName === User::StaffRoleRegistrar) {
            foreach (['manage-schedules', 'approve-documents'] as $permName) {
                $perm = Permission::query()->where('name', $permName)->where('guard_name', 'web')->first()
                    ?? Permission::findOrCreate($permName, 'web');
                if (! $role->hasPermissionTo($perm)) {
                    $role->givePermissionTo($perm);
                }
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => $roleName]);

        return $user;
    }

    private function findOrCreateRole(string $name): Role
    {
        return Role::query()->where('name', $name)->where('guard_name', 'web')->first()
            ?? Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
}
