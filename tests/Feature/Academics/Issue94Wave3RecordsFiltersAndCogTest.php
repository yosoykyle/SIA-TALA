<?php

namespace Tests\Feature\Academics;

use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\StudentProfiles\Pages\ViewStudentProfile;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Issue94Wave3RecordsFiltersAndCogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'student',
            User::StaffRoleRegistrar,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    #[Test]
    public function view_student_profile_renders_record_irregular_origin_button_only_once_per_tab(): void
    {
        $registrar = User::factory()->create([
            'status' => User::StatusActive,
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes_acknowledged_at' => now(),
        ]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $student = StudentProfile::factory()->create([
            'academic_standing' => StudentProfile::StandingIrregular,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $course = Course::factory()->create(['code' => 'DUP-101']);
        $spec = CourseSpecification::factory()->create(['course_id' => $course->id]);

        // Give the student 1 passing prior credit so showPriorRecordGuidance is false while showMissingIrregularOriginGuidance is true
        PriorAcademicCredit::query()->create([
            'student_profile_id' => $student->id,
            'course_specification_id' => $spec->id,
            'units' => 3.0,
            'final_grade' => '1.75',
            'result_status' => PriorAcademicCredit::ResultPassed,
            'state' => PriorAcademicCredit::StateActive,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach (['overview', 'academic'] as $tab) {
            $html = Livewire::actingAs($registrar)
                ->withQueryParams(['recordTab' => $tab])
                ->test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
                ->assertSuccessful()
                ->html();

            $this->assertSame(
                1,
                substr_count($html, 'Record irregular origin (Failed / INC / DRP)'),
                "Tab [{$tab}] should render the Record irregular origin CTA exactly once.",
            );
        }
    }

    #[Test]
    public function student_records_uses_native_full_width_table_and_cascading_hierarchy_filters(): void
    {
        $registrar = User::factory()->create([
            'status' => User::StatusActive,
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes_acknowledged_at' => now(),
        ]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $ay = AcademicYear::factory()->create(['label' => 'AY 2028-2029']);
        $term = Term::factory()->create([
            'academic_year_id' => $ay->id,
            'label' => 'First Semester',
            'state' => Term::StateActive,
        ]);
        $programA = Program::factory()->create(['code' => 'BSIT-W3', 'name' => 'BS Information Technology W3']);
        $programB = Program::factory()->create(['code' => 'BSCS-W3', 'name' => 'BS Computer Science W3']);
        $sectionA = TermCohort::factory()->create([
            'term_id' => $term->id,
            'program_id' => $programA->id,
            'reference' => 'BSIT-1A-W3',
        ]);

        $studentA = StudentProfile::factory()->create(['program_id' => $programA->id]);
        $studentB = StudentProfile::factory()->create(['program_id' => $programB->id]);

        Enrollment::factory()->create([
            'student_profile_id' => $studentA->id,
            'credential_user_id' => $studentA->user_id,
            'term_id' => $term->id,
            'student_section_id' => $sectionA->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        Enrollment::factory()->create([
            'student_profile_id' => $studentB->id,
            'credential_user_id' => $studentB->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($registrar)
            ->withQueryParams(['viewTab' => 'academic-progress'])
            ->test(GradesAndCompletion::class)
            ->assertSuccessful();

        $this->assertStringNotContainsString('tala-scoped-directory', $component->html());

        $component
            ->filterTable('enrollment_scope', [
                'academic_year_id' => $ay->id,
                'term_id' => $term->id,
                'program_id' => $programA->id,
                'student_section_id' => $sectionA->id,
            ])
            ->assertCanSeeTableRecords([$studentA])
            ->assertCanNotSeeTableRecords([$studentB]);
    }

    #[Test]
    public function per_term_certificate_of_grades_enforces_completeness_official_holds_and_student_unofficial_access(): void
    {
        $registrar = User::factory()->create([
            'status' => User::StatusActive,
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes_acknowledged_at' => now(),
        ]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $otherStudentUser = User::factory()->create(['status' => User::StatusActive]);
        $otherStudentUser->assignRole('student');

        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);
        $term = Term::factory()->create(['label' => 'First Semester', 'state' => Term::StateClosed]);

        $course = Course::factory()->create(['code' => 'COG-101']);
        $spec = CourseSpecification::factory()->create(['course_id' => $course->id, 'credit_units' => 3.0]);
        $entry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $spec->id,
            'year_level' => '1',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id]);
        $assignment = app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'REG-COG-01');

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now()->subMonths(4),
        ]);
        $courseEnrollment = CourseEnrollment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => 3.0,
        ]);

        $url = route('student-academics.certificate-of-grades', ['student' => $student, 'term' => $term]);

        // 1. Before grades are released -> 409 Conflict
        $this->actingAs($registrar)->get($url)->assertStatus(409);
        $this->actingAs($studentUser)->get($url)->assertStatus(409);

        // 2. Release final grade -> both Official Registrar COG and Unofficial Student COG succeed; other student gets 403
        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'teaching_assignment_id' => $assignment->id,
            'state' => GradeRoster::StateReleased,
        ]);
        $row = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
            'current_outcome_code' => '1.50',
            'current_outcome_category' => GradeRosterRow::CategoryPassing,
            'released_at' => now(),
        ]);
        GradeOutcomeEvent::factory()->create([
            'grade_roster_row_id' => $row->id,
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => '1.50',
            'new_value' => 1.50,
            'new_category' => GradeRosterRow::CategoryPassing,
            'recorded_by' => $registrar->id,
            'released_at' => now(),
        ]);

        $this->actingAs($otherStudentUser)->get($url)->assertStatus(403);

        $this->actingAs($registrar)
            ->get($url)
            ->assertOk()
            ->assertSee('CERTIFICATE OF GRADES')
            ->assertSee('COG-101')
            ->assertSee('1.50')
            ->assertSee('Certified true and correct');

        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => 'Certificate of Grades (Official)',
            'student_profile_id' => $student->id,
            'actor_user_id' => $registrar->id,
        ]);

        // 3. Accounting official output restriction blocks Official Registrar COG (409), but NEVER blocks Unofficial Student copy!
        app(OfficialOutputRestrictionService::class)->record($student, $accounting, 'Unpaid prior balance', 'ACCT-HOLD-01');

        $this->actingAs($registrar)->get($url)->assertStatus(409);

        $this->actingAs($studentUser)
            ->get($url)
            ->assertOk()
            ->assertSee('UNOFFICIAL')
            ->assertSee('COG-101')
            ->assertSee('1.50');
    }
}
