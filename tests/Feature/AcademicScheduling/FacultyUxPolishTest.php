<?php

namespace Tests\Feature\AcademicScheduling;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Grades\GradeRosterSpreadsheetService;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\ImportClassGrades;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\TimetablePresentation;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

class FacultyUxPolishTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleFaculty] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function faculty_schedule_trims_empty_day_columns_and_hides_own_teacher_name_on_tiles(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $package = TermCalendarPackage::factory()->create();
        foreach ([1, 2, 3, 4, 5] as $day) {
            $package->teachingGridRows()->create([
                'day_of_week' => $day,
                'starts_at' => '08:00:00',
                'ends_at' => '17:00:00',
                'breaks' => [['starts_at' => '12:00:00', 'ends_at' => '13:00:00']],
            ]);
        }
        $package = app(ActivateTermCalendarPackage::class)->execute($package, $registrar);
        $term = Term::query()->findOrFail($package->term_id);

        $course = Course::factory()->create(['code' => 'CS202']);
        $spec = CourseSpecification::factory()->create(['course_id' => $course->id, 'title' => 'Algorithms']);
        $component = CourseComponent::factory()->create(['course_specification_id' => $spec->id, 'component_type' => CourseComponent::TypeLecture]);
        $entry = CurriculumEntry::factory()->create(['course_specification_id' => $spec->id]);
        $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id, 'code' => 'CS2A']);
        $group = SectionDeliveryGroup::factory()->create(['section_id' => $section->id]);
        $demand = SchedulingDemand::factory()->create([
            'term_offering_id' => $offering->id,
            'section_delivery_group_id' => $group->id,
            'course_component_id' => $component->id,
        ]);

        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => $registrar->id,
            'input_snapshot' => [
                'term' => [
                    'scheduling_days' => [1, 2, 3, 4, 5],
                    'scheduling_day_starts_at' => '08:00:00',
                    'scheduling_day_ends_at' => '17:00:00',
                ],
                'calendar_blocks' => collect([1, 2, 3, 4, 5])->map(fn (int $day): array => [
                    'scope_type' => 'Institution',
                    'day_of_week' => $day,
                    'starts_at' => '12:00:00',
                    'ends_at' => '13:00:00',
                    'event_type' => 'TeachingGridBreak',
                ])->all(),
            ],
            'input_hash' => hash('sha256', 'ux-polish-'.uniqid()),
            'solver_version' => 'test',
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'authority_reference' => 'UX-POLISH',
            'publication_reason' => 'Faculty schedule polish test',
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'ux-polish-v1-'.uniqid()),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);

        $room = Room::factory()->create(['code' => 'RM-301', 'name' => 'Room 301']);
        $meeting = SectionMeeting::query()->create([
            'schedule_run_id' => $run->id,
            'published_timetable_version_id' => $version->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'starts_at' => '09:00:00',
            'ends_at' => '10:30:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionMeeting::StateActive,
            'published_at' => now(),
        ]);
        PublishedTimetableMeeting::factory()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $section->id,
            'scheduling_demand_id' => $demand->id,
            'faculty_user_id' => $faculty->id,
            'room_id' => $room->id,
            'meeting_sequence' => 1,
            'day_of_week' => 1,
            'starts_at' => '09:00:00',
            'ends_at' => '10:30:00',
        ]);

        $version->load('scheduleRun');

        $full = TimetablePresentation::forPublished($version, collect([$meeting]), onlyPopulatedDays: false);
        $trimmed = TimetablePresentation::forPublished($version, collect([$meeting]), onlyPopulatedDays: true);

        $this->assertCount(5, $full['days']);
        $this->assertSame([['number' => 1, 'label' => 'Monday']], $trimmed['days']);
        $this->assertCount(1, $trimmed['blockedPeriods']);

        $scheduleHtml = Livewire::actingAs($faculty)
            ->test(FacultySchedule::class, ['termId' => $term->id])
            ->assertSee('CS202')
            ->assertSee('Monday')
            ->html();

        $this->assertStringContainsString('<h2 class="tala-timetable-day-heading">Monday</h2>', $scheduleHtml);
        foreach (['Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $emptyDay) {
            $this->assertStringNotContainsString("<h2 class=\"tala-timetable-day-heading\">{$emptyDay}</h2>", $scheduleHtml);
        }

        $this->assertStringNotContainsString('tala-timetable-tile-teacher', $scheduleHtml);
        $this->assertStringNotContainsString('tala-timetable-list-teacher', $scheduleHtml);

        $overviewHtml = Livewire::actingAs($faculty)
            ->test(FacultyOverview::class, ['termId' => $term->id])
            ->assertSee('CS202')
            ->html();

        $this->assertStringNotContainsString('tala-timetable-tile-teacher', $overviewHtml);
    }

    #[Test]
    public function only_ungraded_filter_narrows_students_to_blank_results(): void
    {
        $class = $this->openClass(students: 2);
        $rows = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->orderBy('id')->get();
        [$gradedRow, $ungradedRow] = [$rows[0], $rows[1]];
        $gradedNumber = (string) $gradedRow->courseEnrollment->enrollment->studentProfile->student_number;
        $ungradedNumber = (string) $ungradedRow->courseEnrollment->enrollment->studentProfile->student_number;

        $this->saveGradeRosterDraft($class['roster'], $class['faculty'], [
            $gradedRow->id => ['final_result' => '1.50', 'inc_completion_note' => null],
        ]);

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->assertSeeHtml('id="faculty-students-heading"')
            ->assertSee('Students (2)')
            ->assertSee($gradedNumber)
            ->assertSee($ungradedNumber)
            ->filterTable('result_status', 'ungraded')
            ->assertSee($ungradedNumber)
            ->assertDontSee($gradedNumber)
            ->assertSee('Submission includes all 2 students, including those outside this view.');
    }

    #[Test]
    public function grade_sheet_export_and_import_wizard_apply_valid_xlsx_and_csv_rows_and_reject_invalid_or_locked_rows(): void
    {
        $class = $this->openClass(students: 2);
        $rows = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->orderBy('id')->get();
        [$rowOne, $rowTwo] = [$rows[0], $rows[1]];
        $studentOne = (string) $rowOne->courseEnrollment->enrollment->studentProfile->student_number;
        $studentTwo = (string) $rowTwo->courseEnrollment->enrollment->studentProfile->student_number;

        // Exported pre-filled grade sheet downloads cleanly with .xlsx MIME type.
        $downloadResponse = $this->actingAs($class['faculty'])
            ->get(route('grade-rosters.grade-sheet', $class['roster']));
        $downloadResponse->assertOk();
        $exportedPath = $downloadResponse->getFile()->getPathname();
        $this->assertFileExists($exportedPath);

        // Invalid grade inside CSV upload surfaces exact row error in Step 3 and refuses to mutate draft rows.
        $invalidCsv = UploadedFile::fake()->createWithContent(
            'invalid-grades.csv',
            "Student Number,Final Result,INC Completion Note\n{$studentOne},1.50,\n{$studentTwo},9.99,\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->assertSee('All classes')
            ->assertSee($class['section']->code)
            ->assertSee('Download pre-filled grade sheet (.xlsx)')
            ->set('uploadedFile', $invalidCsv)
            ->assertSet('uploadError', null)
            ->call('goToStep', 2)
            ->assertSet('activeStep', 2)
            ->call('goToStep', 3)
            ->assertSet('activeStep', 3)
            ->assertSee('1.00–3.00')
            ->assertSee('Row 3')
            ->call('commitImport')
            ->assertNotified('Fix spreadsheet errors before applying');

        $this->assertNull($rowOne->fresh()->final_result);
        $this->assertNull($rowTwo->fresh()->final_result);

        // Build a filled .xlsx workbook (with Valid Grades sheet + Grade Sheet) and verify full 3-step import.
        $xlsxPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'faculty-import-'.uniqid().'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($xlsxPath);
        try {
            $writer->getCurrentSheet()->setName(GradeRosterSpreadsheetService::SheetValidGrades);
            $writer->addRow(Row::fromValues(['Allowed Final Result', 'Description']));
            $writer->addRow(Row::fromValues(['1.00', '1.00']));

            $gradeSheet = $writer->addNewSheetAndMakeItCurrent();
            $gradeSheet->setName(GradeRosterSpreadsheetService::SheetGradeSheet);
            $writer->addRow(Row::fromValues(['Class', 'Test Class', 'Term', 'First Semester', '']));
            $writer->addRow(Row::fromValues(['Student Number', 'Student Name', 'Final Result', 'INC Completion Note']));
            $writer->addRow(Row::fromValues([$studentOne, 'Student One', '1.5', '']));
            $writer->addRow(Row::fromValues([$studentTwo, 'Student Two', 'inc', 'Submit lab project']));
        } finally {
            $writer->close();
        }

        $validXlsx = UploadedFile::fake()->createWithContent(
            'filled-grade-sheet.xlsx',
            (string) file_get_contents($xlsxPath),
        );

        try {
            Livewire::withQueryParams(['roster' => $class['roster']->id])
                ->actingAs($class['faculty'])
                ->test(ImportClassGrades::class)
                ->set('uploadedFile', $validXlsx)
                ->assertSet('sheetIndex', 1)
                ->call('goToStep', 2)
                ->assertSet('activeStep', 2)
                ->assertSee($studentOne)
                ->call('goToStep', 3)
                ->assertSet('activeStep', 3)
                ->assertSee('Ready to apply')
                ->call('commitImport')
                ->assertNotified('Imported 2 grades to draft')
                ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));
        } finally {
            @unlink($xlsxPath);
        }

        $this->assertSame('1.50', $rowOne->fresh()->final_result);
        $this->assertSame('INC', $rowTwo->fresh()->final_result);
        $this->assertSame('Submit lab project', $rowTwo->fresh()->inc_completion_note);
        $this->assertSame(GradeRoster::StateDraft, $class['roster']->fresh()->state);

        // When a class is returned for specific rows, changing an unreturned row is refused while leaving it unchanged passes.
        $submitted = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);
        app(ReturnGradeRoster::class)->execute($submitted, $class['registrar'], 'Recheck student 1.', [$rowOne->id]);

        $lockedCsv = UploadedFile::fake()->createWithContent(
            'returned-check.csv',
            "Student Number,Final Result\n{$studentTwo},1.00\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $lockedCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSee('was not returned by the Registrar and cannot be edited')
            ->call('commitImport')
            ->assertNotified('Fix spreadsheet errors before applying');

        $this->assertSame('INC', $rowTwo->fresh()->final_result);

        $returnedCsv = UploadedFile::fake()->createWithContent(
            'returned-valid.csv',
            "Student Number,Final Result,INC Completion Note\n{$studentOne},1.75,\n{$studentTwo},INC,Submit lab project\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $returnedCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSee('Ready to apply')
            ->assertSee('Unchanged')
            ->call('commitImport')
            ->assertNotified('Imported 1 grade to draft')
            ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));

        $this->assertSame('1.75', $rowOne->fresh()->final_result);
        $this->assertSame('INC', $rowTwo->fresh()->final_result);
    }

    #[Test]
    public function import_class_grades_supports_custom_headers_title_rows_sheet_selection_and_name_fallback(): void
    {
        $class = $this->openClass(students: 3);
        $rows = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->orderBy('id')->get();
        [$rowOne, $rowTwo, $rowThree] = [$rows[0], $rows[1], $rows[2]];

        $profileOne = $rowOne->courseEnrollment->enrollment->studentProfile;
        $profileTwo = $rowTwo->courseEnrollment->enrollment->studentProfile;
        $profileThree = $rowThree->courseEnrollment->enrollment->studentProfile;

        $profileOne->update(['first_name' => 'Elena', 'middle_name' => 'Ramos', 'last_name' => 'Santos']);
        $profileTwo->update(['first_name' => 'Elena', 'middle_name' => 'Cruz', 'last_name' => 'Santos']);
        $profileThree->update(['first_name' => 'Marco', 'middle_name' => null, 'last_name' => 'Reyes']);

        // 1. Multi-sheet .xlsx with title banner rows above custom headers + manual column override.
        $xlsxPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'faculty-custom-'.uniqid().'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($xlsxPath);
        try {
            $writer->getCurrentSheet()->setName('Instructions');
            $writer->addRow(Row::fromValues(['Guide', 'Use this workbook to track term grades']));

            $sheetOne = $writer->addNewSheetAndMakeItCurrent();
            $sheetOne->setName('Midterms');
            $writer->addRow(Row::fromValues(['Student Number', 'Midterm']));
            $writer->addRow(Row::fromValues([$profileOne->student_number, '2.00']));

            $sheetTwo = $writer->addNewSheetAndMakeItCurrent();
            $sheetTwo->setName('Final Sheet');
            $writer->addRow(Row::fromValues(['Servitech Institute Asia']));
            $writer->addRow(Row::fromValues(['Course Record · Section '.$class['section']->code]));
            $writer->addRow(Row::fromValues(['Instructor: Prof. Test']));
            $writer->addRow(Row::fromValues(['LRN', 'Prelim', 'Custom Score', 'Remarks']));
            $writer->addRow(Row::fromValues([$profileOne->student_number, '1.50', '1.25', '']));
            $writer->addRow(Row::fromValues([$profileThree->student_number, '2.00', 'INC', 'Finish portfolio']));
        } finally {
            $writer->close();
        }

        $customXlsx = UploadedFile::fake()->createWithContent(
            'custom-gradebook.xlsx',
            (string) file_get_contents($xlsxPath),
        );

        try {
            Livewire::withQueryParams(['roster' => $class['roster']->id])
                ->actingAs($class['faculty'])
                ->test(ImportClassGrades::class)
                ->set('uploadedFile', $customXlsx)
                ->set('sheetIndex', 2)
                ->call('goToStep', 2)
                ->assertSet('headerRowOverride', 4)
                ->assertViewHas('headerRowNumber', 4)
                ->assertSee('headers on Row 4')
                ->assertSet('columnMap.student_number', '0')
                ->set('columnMap.final_result', '2')
                ->call('goToStep', 3)
                ->assertSet('activeStep', 3)
                ->assertSee('1.25')
                ->assertSee('Finish portfolio')
                ->call('commitImport')
                ->assertNotified('Imported 2 grades to draft');
        } finally {
            @unlink($xlsxPath);
        }

        $this->assertSame('1.25', $rowOne->fresh()->final_result);
        $this->assertSame('INC', $rowThree->fresh()->final_result);
        $this->assertSame('Finish portfolio', $rowThree->fresh()->inc_completion_note);

        // 2. Semicolon-delimited CSV with NO Student Number column: unambiguous "First Last" matches, ambiguous "Elena Santos" is blocked.
        $ambiguousNameCsv = UploadedFile::fake()->createWithContent(
            'name-ambiguous.csv',
            "Full Name;Rating\nElena Santos;1.75\nMarco Reyes;2.25\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $ambiguousNameCsv)
            ->call('goToStep', 2)
            ->assertSet('columnMap.student_number', 'ignore')
            ->assertSet('columnMap.student_name', '0')
            ->assertSet('columnMap.final_result', '1')
            ->call('goToStep', 3)
            ->assertSee('Multiple students match')
            ->call('commitImport')
            ->assertNotified('Fix spreadsheet errors before applying');

        $this->assertNull($rowTwo->fresh()->final_result);

        // Exact full names (First Middle Last and Last, First Middle) resolve uniquely without Student Number.
        $uniqueNameCsv = UploadedFile::fake()->createWithContent(
            'name-unique.csv',
            "Learner;Grade;Notes\nElena Cruz Santos;1.75;\nReyes, Marco;2.25;\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $uniqueNameCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSee('Matched by student name')
            ->call('commitImport')
            ->assertNotified('Imported 2 grades to draft');

        $this->assertSame('1.75', $rowTwo->fresh()->final_result);
        $this->assertSame('2.25', $rowThree->fresh()->final_result);

        // Arbitrary title banner + "Learner ID,Final Grade,Remarks" auto-detects Row 2 and maps Learner ID -> Student Number (never Student Name).
        $learnerIdCsv = UploadedFile::fake()->createWithContent(
            'learner-id-export.csv',
            "Class Gradebook Export\nLearner ID,Final Grade,Remarks\n{$profileOne->student_number},2.50,\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $learnerIdCsv)
            ->call('goToStep', 2)
            ->assertSet('headerRowOverride', 2)
            ->assertViewHas('headerRowNumber', 2)
            ->assertSet('columnMap.student_number', '0')
            ->assertSet('columnMap.student_name', 'ignore')
            ->assertSet('columnMap.final_result', '1')
            ->assertSet('columnMap.inc_completion_note', '2')
            ->call('goToStep', 3)
            ->assertSet('activeStep', 3)
            ->assertSee('2.50')
            ->assertSee('1 grade ready to apply')
            ->call('commitImport')
            ->assertNotified('Imported 1 grade to draft');

        $this->assertSame('2.50', $rowOne->fresh()->final_result);
    }

    #[Test]
    public function import_class_grades_rejects_missing_inc_notes_duplicates_unknown_students_xls_and_stale_locks(): void
    {
        $class = $this->openClass(students: 2);
        $rows = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->orderBy('id')->get();
        [$rowOne, $rowTwo] = [$rows[0], $rows[1]];
        $studentOne = (string) $rowOne->courseEnrollment->enrollment->studentProfile->student_number;

        // Legacy .xls binary is rejected cleanly without crashing.
        $legacyXls = UploadedFile::fake()->createWithContent(
            'legacy-grades.xls',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1dummy-xls-bytes",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $legacyXls)
            ->assertSee('.xls')
            ->assertSet('activeStep', 1);

        // Missing INC note, duplicate student, and unknown student are all flagged with exact row numbers.
        $problemCsv = UploadedFile::fake()->createWithContent(
            'problem-rows.csv',
            "Student Number,Final Result,INC Completion Note\n{$studentOne},INC,\n{$studentOne},2.00,\nSIA-UNKNOWN-999,1.50,\n",
        );

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $problemCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSee('Row 2')
            ->assertSee('INC result requires an INC completion note')
            ->assertSee('Row 3')
            ->assertSee('Duplicate student row')
            ->assertSee('Row 4')
            ->assertSee('not on the current official class list')
            ->call('commitImport')
            ->assertNotified('Fix spreadsheet errors before applying');

        $this->assertNull($rowOne->fresh()->final_result);

        // Optimistic concurrency: if draft changes elsewhere before commitImport, stale lock rejects without overwriting.
        $validCsv = UploadedFile::fake()->createWithContent(
            'valid.csv',
            "Student Number,Final Result\n{$studentOne},1.25\n",
        );

        $wizard = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $validCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3);

        $this->saveGradeRosterDraft($class['roster']->fresh(), $class['faculty'], [
            $rowOne->id => ['final_result' => '2.50', 'inc_completion_note' => null],
        ]);

        $wizard->call('commitImport')
            ->assertNotified('Imported grades were not saved');

        $this->assertSame('2.50', $rowOne->fresh()->final_result);
        $this->assertNull($rowTwo->fresh()->final_result);
    }

    #[Test]
    public function import_class_grades_recovers_from_stale_lock_and_editable_row_changes_without_losing_upload(): void
    {
        $class = $this->openClass(students: 2);
        $rows = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->orderBy('id')->get();
        [$rowOne, $rowTwo] = [$rows[0], $rows[1]];
        $studentOne = (string) $rowOne->courseEnrollment->enrollment->studentProfile->student_number;
        $studentTwo = (string) $rowTwo->courseEnrollment->enrollment->studentProfile->student_number;

        $csv = UploadedFile::fake()->createWithContent(
            'recovery-grades.csv',
            "Student Number,Final Result\n{$studentOne},1.25\n{$studentTwo},1.75\n",
        );

        $wizard = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $csv)
            ->call('goToStep', 2)
            ->call('goToStep', 3)
            ->assertSet('activeStep', 3)
            ->assertSet('importLockBlocked', false);

        // Tab 1 edits Row 1 concurrently while Tab 2 sits on Step 3.
        $this->saveGradeRosterDraft($class['roster']->fresh(), $class['faculty'], [
            $rowOne->id => ['final_result' => '2.50', 'inc_completion_note' => null],
        ]);

        $wizard->call('commitImport')
            ->assertNotified('Imported grades were not saved')
            ->assertSet('activeStep', 3)
            ->assertSet('importLockBlocked', true)
            ->assertSee('Class changed while this import was open')
            ->assertSee('Refresh class & re-check')
            ->assertSee('Back to class');

        $this->assertSame('2.50', $rowOne->fresh()->final_result);
        $this->assertNull($rowTwo->fresh()->final_result);

        // Clicking "Refresh class & re-check" preserves the file/mapping, refreshes lock state, and allows applying.
        $wizard->call('refreshClassAndRecheck')
            ->assertNotified('Class roster refreshed')
            ->assertSet('activeStep', 3)
            ->assertSet('importLockBlocked', false)
            ->assertSet('importLockNotice', null)
            ->assertSet('expectedLockVersion', (int) $class['roster']->fresh()->lock_version)
            ->assertSee('2.50')
            ->assertSee('1.25')
            ->call('commitImport')
            ->assertNotified('Imported 2 grades to draft')
            ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));

        $this->assertSame('1.25', $rowOne->fresh()->final_result);
        $this->assertSame('1.75', $rowTwo->fresh()->final_result);

        // Even if lock_version matched, a Draft -> Returned transition changes editableRowIds and blocks stale Step 3.
        $submitted = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);
        $returnedWizard = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty']);

        app(ReturnGradeRoster::class)->execute($submitted, $class['registrar'], 'Check student 1 only.', [$rowOne->id]);

        $returnedCsv = UploadedFile::fake()->createWithContent(
            'returned-stale.csv',
            "Student Number,Final Result\n{$studentOne},1.50\n{$studentTwo},2.00\n",
        );

        // Simulate a tab mounted when both rows were editable, then only rowOne was returned without bumping lock_version.
        $freshRoster = $class['roster']->fresh();
        $freshRoster->update(['state' => GradeRoster::StateDraft]);
        $rowOne->fresh()->update(['returned_at' => null]);

        $staleReturnedWizard = $returnedWizard->test(ImportClassGrades::class)
            ->set('uploadedFile', $returnedCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3);
        $this->assertEqualsCanonicalizing([$rowOne->id, $rowTwo->id], $staleReturnedWizard->get('editableRowIds'));

        $freshRoster->update(['state' => GradeRoster::StateReturned]);
        $rowOne->fresh()->update(['returned_at' => now()]);

        $staleReturnedWizard->call('commitImport')
            ->assertNotified('Imported grades were not saved')
            ->assertSet('importLockBlocked', true)
            ->assertSee('Refresh class & re-check');

        $this->assertSame('1.75', $rowTwo->fresh()->final_result);

        $staleReturnedWizard->call('refreshClassAndRecheck')
            ->assertSet('importLockBlocked', false)
            ->assertSet('editableRowIds', [$rowOne->id])
            ->assertSee('was not returned by the Registrar and cannot be edited');
    }

    #[Test]
    public function import_class_grades_blocks_null_to_non_null_signature_fallback_and_redirects_on_mid_wizard_reassignment(): void
    {
        $class = $this->openClass(students: 1);
        $row = $class['roster']->rows()->with('courseEnrollment.enrollment.studentProfile')->sole();
        $studentNumber = (string) $row->courseEnrollment->enrollment->studentProfile->student_number;

        // Mount when membership_signature is null; later population must NOT silently fall back to live signature.
        $class['roster']->update(['membership_signature' => null]);
        $mountLockVersion = (int) $class['roster']->fresh()->lock_version;

        $csv = UploadedFile::fake()->createWithContent(
            'null-sig.csv',
            "Student Number,Final Result\n{$studentNumber},1.50\n",
        );

        $nullSigWizard = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->assertSet('hasExpectedMembershipSignature', true)
            ->assertSet('expectedMembershipSignature', null)
            ->set('uploadedFile', $csv)
            ->call('goToStep', 2)
            ->call('goToStep', 3);

        $class['roster']->fresh()->update([
            'membership_signature' => 'sig-updated-after-mount',
            'lock_version' => $mountLockVersion,
        ]);

        $nullSigWizard->call('commitImport')
            ->assertNotified('Imported grades were not saved')
            ->assertSet('importLockBlocked', true)
            ->assertSee('Refresh class & re-check');

        $this->assertNull($row->fresh()->final_result);

        // Reset signature cleanly via refresh and test mid-wizard reassignment redirect.
        $nullSigWizard->call('refreshClassAndRecheck')
            ->assertSet('expectedMembershipSignature', 'sig-updated-after-mount')
            ->assertSet('importLockBlocked', false);

        $otherFaculty = $this->staff(User::StaffRoleFaculty);
        app(ManageTeachingAssignment::class)->designate(
            $class['section'],
            $otherFaculty,
            $class['registrar'],
            'REASSIGN-IMP-1',
        );

        // In-flight commitImport redirects cleanly to all-classes view with a warning instead of raw HTTP 403.
        $nullSigWizard->call('commitImport')
            ->assertNotified('Class access changed')
            ->assertRedirect(FacultyGradeRoster::getUrl(['classes' => 1]));

        $this->assertNull($row->fresh()->final_result);

        // Initial GET by the unassigned former faculty still returns HTTP 403.
        $this->actingAs($class['faculty'])
            ->get(ImportClassGrades::getUrl(['roster' => $class['roster']->id]))
            ->assertForbidden();

        // Mid-wizard submission during commitImport redirects cleanly back to the class view.
        $reassignedCsv = UploadedFile::fake()->createWithContent(
            'submitted-mid-wizard.csv',
            "Student Number,Final Result\n{$studentNumber},1.25\n",
        );

        $newFacultyWizard = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($otherFaculty)
            ->test(ImportClassGrades::class)
            ->set('uploadedFile', $reassignedCsv)
            ->call('goToStep', 2)
            ->call('goToStep', 3);

        $this->saveGradeRosterDraft($class['roster']->fresh(), $otherFaculty, [
            $row->id => ['final_result' => '2.00', 'inc_completion_note' => null],
        ]);
        app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $otherFaculty);

        $newFacultyWizard->call('commitImport')
            ->assertNotified('Import unavailable for this class')
            ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));

        $this->assertSame('2.00', $row->fresh()->final_result);
    }

    #[Test]
    public function import_class_grades_enforces_authorization_and_non_editable_roster_guards(): void
    {
        $class = $this->openClass(students: 1);
        $unrelatedFaculty = $this->staff(User::StaffRoleFaculty);
        $coFaculty = $this->staff(User::StaffRoleFaculty);
        app(ManageTeachingAssignment::class)->addCoFaculty($class['section'], $coFaculty, $class['registrar'], 'CO-IMP-1');

        $this->actingAs($unrelatedFaculty)
            ->get(ImportClassGrades::getUrl(['roster' => $class['roster']->id]))
            ->assertForbidden();

        $this->actingAs($coFaculty)
            ->get(ImportClassGrades::getUrl(['roster' => $class['roster']->id]))
            ->assertForbidden();

        $this->actingAs($class['registrar'])
            ->get(ImportClassGrades::getUrl(['roster' => $class['roster']->id]))
            ->assertForbidden();

        $nonexistentId = (int) GradeRoster::query()->max('id') + 999;
        $this->actingAs($class['faculty'])
            ->get(ImportClassGrades::getUrl(['roster' => $nonexistentId]))
            ->assertNotFound();

        // Submitted roster redirects cleanly back to class sheet with explanation.
        $row = $class['roster']->rows()->sole();
        $this->saveGradeRosterDraft($class['roster'], $class['faculty'], [
            $row->id => ['final_result' => '1.50', 'inc_completion_note' => null],
        ]);
        app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(ImportClassGrades::class)
            ->assertNotified('Import unavailable for this class')
            ->assertRedirect(FacultyGradeRoster::getUrl(['roster' => $class['roster']->id]));
    }

    #[Test]
    public function class_index_supports_native_filters_and_keeps_zero_student_classes_secondary(): void
    {
        $openClass = $this->openClass(students: 2);
        $faculty = $openClass['faculty'];
        $registrar = $openClass['registrar'];

        $emptyClass = $this->openClass(students: 0, term: $openClass['term'], faculty: $faculty);
        $coTaughtClass = $this->openClass(students: 1, term: $openClass['term']);
        app(ManageTeachingAssignment::class)->addCoFaculty($coTaughtClass['section'], $faculty, $coTaughtClass['registrar'], 'CO-FILT-1');

        $priorTerm = Term::factory()->create([
            'starts_on' => now()->subYear()->toDateString(),
            'ends_on' => now()->subYear()->addMonths(4)->toDateString(),
            'state' => Term::StateClosed,
        ]);
        $priorClass = $this->openClass(students: 1, term: $priorTerm, faculty: $faculty);

        $index = Livewire::withQueryParams(['classes' => 1])
            ->actingAs($faculty)
            ->test(FacultyGradeRoster::class)
            ->assertSeeHtml('wire:partial="action-modals"')
            ->assertSee('Filters')
            ->assertDontSeeHtml('id="faculty-class-term"')
            ->assertSee($openClass['section']->code)
            ->assertSee($emptyClass['section']->code)
            ->assertSee($coTaughtClass['section']->code)
            ->assertDontSee($priorClass['section']->code);

        $index
            ->assertTableActionHasLabel('openGrades', 'Enter grades', $openClass['roster'])
            ->assertTableActionHasColor('openGrades', 'primary', $openClass['roster'])
            ->assertTableActionHasLabel('openGrades', 'View class', $emptyClass['roster'])
            ->assertTableActionHasColor('openGrades', 'gray', $emptyClass['roster'])
            ->filterTable('assignment_role', 'co_faculty')
            ->assertSee($coTaughtClass['section']->code)
            ->assertDontSee($openClass['section']->code)
            ->filterTable('assignment_role', null)
            ->filterTable('grade_status', GradeRoster::StateDraft)
            ->assertSee($openClass['section']->code)
            ->filterTable('grade_status', GradeRoster::StateReleased)
            ->assertDontSee($openClass['section']->code)
            ->filterTable('grade_status', null)
            ->filterTable('term', (string) $priorTerm->id)
            ->assertSet('classTerm', (string) $priorTerm->id)
            ->assertSee($priorClass['section']->code)
            ->assertDontSee($openClass['section']->code);

        Livewire::withQueryParams([]);
    }

    #[Test]
    public function grade_sheet_shows_concise_lock_readiness_color_and_import_wizard_link(): void
    {
        $class = $this->openClass(students: 2);
        $rows = $class['roster']->rows()->orderBy('id')->get();
        $firstRow = $rows[0];
        $importUrl = ImportClassGrades::getUrl(['roster' => $class['roster']->id]);

        $page = Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->assertSeeHtml('fi-ta-search-field')
            ->assertSeeHtml('placeholder="Search student name or number"')
            ->assertSee('2 missing results')
            ->assertSee('Import grades')
            ->assertSeeHtml($importUrl)
            ->assertDontSeeHtml('wire:model="gradeSheetUpload"');

        $this->assertSame('gray', $page->instance()->submitAction()->getColor());

        $page->set('data.rows.0.final_result', '1.50')
            ->set('data.rows.1.final_result', '2.00')
            ->assertSee('Ready to submit');

        $this->assertSame('primary', $page->instance()->submitAction()->getColor());

        $submitted = app(SubmitGradeRoster::class)->execute($class['roster']->fresh(), $class['faculty']);
        app(ReturnGradeRoster::class)->execute($submitted, $class['registrar'], 'Verify first student.', [$firstRow->id]);

        Livewire::withQueryParams(['roster' => $class['roster']->id])
            ->actingAs($class['faculty'])
            ->test(FacultyGradeRoster::class)
            ->assertSee('Changes requested by Registrar')
            ->set('needsChangesOnly', false)
            ->assertSee('Locked · Unchanged')
            ->assertDontSee('This result is unchanged. Only results returned by the Registrar can be edited.');

        Livewire::withQueryParams([]);
    }

    /**
     * @return array{registrar: User, faculty: User, term: Term, section: Section, roster: GradeRoster}
     */
    private function openClass(int $students, ?Term $term = null, ?User $faculty = null): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty ??= $this->staff(User::StaffRoleFaculty);
        $term ??= Term::factory()->create(['state' => Term::StateActive]);
        $entry = CurriculumEntry::factory()->create();
        $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id]);

        for ($i = 0; $i < $students; $i++) {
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

        $package = TermCalendarPackage::query()
            ->where('term_id', $term->id)
            ->where('state', TermCalendarPackage::StateActive)
            ->first()
            ?? TermCalendarPackage::factory()->create([
                'term_id' => $term->id,
                'state' => TermCalendarPackage::StateActive,
            ]);
        TermCalendarWindow::query()->firstOrCreate(
            [
                'term_calendar_package_id' => $package->id,
                'window_type' => TermCalendarWindow::TypeGradeEntry,
            ],
            [
                'opens_on' => now()->subDay()->toDateString(),
                'closes_on' => now()->addDays(5)->toDateString(),
                'cutoff_at' => '23:59:59',
            ],
        );

        app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'ASSIGN-'.$section->id);
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);

        return compact('registrar', 'faculty', 'term', 'section', 'roster');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['ux-polish-code']);

        return $user;
    }
}
