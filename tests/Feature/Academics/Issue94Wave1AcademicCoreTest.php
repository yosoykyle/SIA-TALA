<?php

namespace Tests\Feature\Academics;

use App\Actions\Academics\AcademicEnrollmentEffect;
use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\RecordAcademicDecision;
use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Actions\Enrollment\StoreRegistrationCreditEvaluation;
use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Grades\IncDeadlineService;
use App\Actions\Grades\LapseOverdueIncompleteGrades;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\ReleaseIncCompletion;
use App\Actions\Grades\SubmitIncCompletion;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Filament\Resources\StudentProfiles\Pages\ViewStudentProfile;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ApplicationSubmissionVersion;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseRequirement;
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
use App\Models\SystemSetting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Issue94Wave1AcademicCoreTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'student',
            User::StaffRoleRegistrar,
            User::StaffRoleFaculty,
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    #[Test]
    public function transfer_crediting_student_flags_do_not_crash_on_prior_credits_or_mislabel_them_as_passed_at_sia(): void
    {
        $student = StudentProfile::factory()->create();
        $course1 = Course::factory()->create(['code' => 'TC-101']);
        $course2 = Course::factory()->create(['code' => 'TC-102']);
        $spec1 = CourseSpecification::factory()->create(['course_id' => $course1->id]);
        $spec2 = CourseSpecification::factory()->create(['course_id' => $course2->id]);

        PriorAcademicCredit::query()->create([
            'student_profile_id' => $student->id,
            'course_specification_id' => $spec1->id,
            'units' => 3.0,
            'final_grade' => 'TC',
            'result_status' => PriorAcademicCredit::ResultCredited,
            'state' => PriorAcademicCredit::StateActive,
        ]);

        PriorAcademicCredit::query()->create([
            'student_profile_id' => $student->id,
            'course_specification_id' => $spec2->id,
            'units' => 3.0,
            'final_grade' => '1.75',
            'result_status' => PriorAcademicCredit::ResultPassed,
            'state' => PriorAcademicCredit::StateActive,
        ]);

        OfficialCourseResultProjection::clearCache($student->id);

        $method = new ReflectionMethod(TransferCreditingForm::class, 'studentFlags');
        $flags = $method->invoke(null, $student);

        $this->assertSame([], $flags);
    }

    #[Test]
    public function curriculum_evaluation_sorts_canonically_by_year_and_term_even_when_sequence_resets_per_bucket(): void
    {
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);
        $student = StudentProfile::factory()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);

        $makeEntry = function (string $code, string $yearLevel, string $termLabel, string $termType, int $seq) use ($curriculum): CurriculumEntry {
            $course = Course::factory()->create(['code' => $code]);
            $spec = CourseSpecification::factory()->create(['course_id' => $course->id, 'credit_units' => 3.0]);

            return CurriculumEntry::factory()->create([
                'curriculum_version_id' => $curriculum->id,
                'course_specification_id' => $spec->id,
                'year_level' => $yearLevel,
                'term_label' => $termLabel,
                'term_type' => $termType,
                'sequence' => $seq,
            ]);
        };

        // Intentionally insert out of order with per-bucket sequence = 1
        $makeEntry('ORD-Y3S1', 'Third Year', 'First Semester', Term::TypeFirstSemester, 1);
        $makeEntry('ORD-Y1S2', 'First Year', 'Second Semester', Term::TypeSecondSemester, 1);
        $makeEntry('ORD-Y2S1', 'Second Year', 'First Semester', Term::TypeFirstSemester, 1);
        $makeEntry('ORD-Y1SP', 'First Year', 'Special Term', Term::TypeSpecialTerm, 1);
        $makeEntry('ORD-Y1S1', 'First Year', 'First Semester', Term::TypeFirstSemester, 1);

        $evaluation = app(CurriculumEvaluation::class)->forStudent($student);
        $codes = collect($evaluation['required'])
            ->map(fn (array $row): string => (string) $row['curriculum_entry']->courseSpecification->course->code)
            ->all();

        $this->assertSame(['ORD-Y1S1', 'ORD-Y1S2', 'ORD-Y1SP', 'ORD-Y2S1', 'ORD-Y3S1'], $codes);
    }

    #[Test]
    public function official_term_period_sort_key_sorts_newer_terms_above_older_prior_credits(): void
    {
        $ay2026 = AcademicYear::factory()->create(['label' => 'AY 2026-2027']);
        $term2026 = Term::factory()->create([
            'academic_year_id' => $ay2026->id,
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'starts_on' => '2026-06-01',
            'ends_on' => '2026-10-31',
        ]);
        $student = StudentProfile::factory()->create();
        $course = Course::factory()->create(['code' => 'SORT-101']);
        $spec = CourseSpecification::factory()->create(['course_id' => $course->id]);
        $prior = PriorAcademicCredit::query()->create([
            'student_profile_id' => $student->id,
            'course_specification_id' => $spec->id,
            'term_id' => null,
            'academic_year_label' => 'AY 2024-2025',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'units' => 3.0,
            'final_grade' => '1.75',
            'result_status' => PriorAcademicCredit::ResultPassed,
            'state' => PriorAcademicCredit::StateActive,
        ]);

        $officialKey = sprintf(
            '%s|%d|%s|%010d',
            $term2026->ends_on->toDateString(),
            CurriculumEntry::termOrderRank($term2026->type, $term2026->label),
            $term2026->starts_on->toDateString(),
            $term2026->id,
        );

        $this->assertGreaterThan($prior->periodSortKey(), $officialKey);
    }

    #[Test]
    public function transferee_with_one_credited_third_year_subject_stays_first_year_until_override_or_units_earned(): void
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $program = Program::factory()->create(['duration_years' => 4]);
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);

        $makeEntry = function (string $code, string $yearLevel, int $seq) use ($curriculum): CurriculumEntry {
            $course = Course::factory()->create(['code' => $code]);
            $spec = CourseSpecification::factory()->create(['course_id' => $course->id, 'credit_units' => 3.0]);

            return CurriculumEntry::factory()->create([
                'curriculum_version_id' => $curriculum->id,
                'course_specification_id' => $spec->id,
                'year_level' => $yearLevel,
                'term_label' => 'First Semester',
                'term_type' => Term::TypeFirstSemester,
                'sequence' => $seq,
            ]);
        };

        // 4 Year-1 subjects (12u), 2 Year-2 subjects (6u), 1 Year-3 subject (3u)
        $y1a = $makeEntry('TRF-101', '1', 1);
        $y1b = $makeEntry('TRF-102', '1', 2);
        $y1c = $makeEntry('TRF-103', '1', 3);
        $y1d = $makeEntry('TRF-104', '1', 4);
        $y2a = $makeEntry('TRF-201', '2', 1);
        $y2b = $makeEntry('TRF-202', '2', 2);
        $y3a = $makeEntry('TRF-301', '3', 1);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $application = AdmissionApplication::factory()->create([
            'program_id' => $program->id,
            'application_path' => AdmissionApplication::PathTransferee,
        ]);
        $submission = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
        ]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'admission_application_id' => $application->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);

        // Credit ONLY the single 3rd-year subject (3 units out of 12 Year-1 units)
        app(StoreRegistrationCreditEvaluation::class)->store(
            ['enrollment_id' => $enrollment->id, 'application_submission_version_id' => $submission->id],
            $curriculum,
            [$y3a->id => [
                'source_course_code' => 'EXT-301',
                'source_course_title' => 'External 3rd Year Course',
                'source_units' => 3.0,
                'tor_grade' => '1.75',
            ]],
            false,
            'MEMO-TRF-01',
            CarbonImmutable::today(),
            $registrar,
        );

        // Enroll in 1st-year and 2nd-year subjects (mixed load)
        foreach ([$y1a, $y2a] as $entry) {
            $offering = TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
            ]);
            CourseEnrollment::factory()->create([
                'enrollment_id' => $enrollment->id,
                'term_offering_id' => $offering->id,
                'is_current' => true,
                'status' => CourseEnrollment::StatusActive,
                'units_snapshot' => 3.0,
            ]);
        }

        $resolver = app(StudentYearLevelResolver::class);
        $standing = $resolver->forStudent($student, ['1', '2']);

        $this->assertSame(1, $standing['year_number']);
        $this->assertSame('First Year (mixed load)', $standing['display_label']);
        $this->assertSame(1, app(FeePlanCalculator::class)->resolveEnrollmentYearLevel($enrollment->fresh()));

        // Untouched Year 1 & Year 2 subjects must NOT be falsely counted as deficiencies!
        $evaluation = app(CurriculumEvaluation::class)->forStudent($student);
        $this->assertSame(0, $evaluation['deficiency_count']);

        // Now test Registrar optional assessed_year_level override = 2
        app(StoreRegistrationCreditEvaluation::class)->store(
            ['enrollment_id' => $enrollment->id, 'application_submission_version_id' => $submission->id],
            $curriculum,
            [$y3a->id => [
                'source_course_code' => 'EXT-301',
                'source_course_title' => 'External 3rd Year Course',
                'source_units' => 3.0,
                'tor_grade' => '1.75',
            ]],
            false,
            'MEMO-TRF-02',
            CarbonImmutable::today(),
            $registrar,
            assessedYearLevel: 2,
        );

        $overridden = $resolver->forStudent($student->fresh(), ['1', '2']);
        $this->assertSame(2, $overridden['year_number']);
        $this->assertSame(StudentYearLevelResolver::SourceRegistrarOverride, $overridden['source']);
        $this->assertSame('Second Year (mixed load)', $overridden['display_label']);
    }

    #[Test]
    public function inc_uses_21_day_configurable_grace_period_warning_only_prereq_block_auto_lapse_and_standing_reconciliation(): void
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_standing' => StudentProfile::StandingRegular,
        ]);

        // Verify configurable grace days (default 21, overridden via SystemSetting)
        $deadlineService = app(IncDeadlineService::class);
        $this->assertSame(21, $deadlineService->graceDays());
        $this->assertSame('2026-06-21', $deadlineService->originalDeadline(Carbon::parse('2026-05-31'))->toDateString());

        DB::table('system_settings')->updateOrInsert(
            ['key' => IncDeadlineService::SettingKeyGraceDays, 'version' => 1],
            [
                'scope_type' => 'institution',
                'scope_id' => 0,
                'value' => '14',
                'value_type' => SystemSetting::ValueTypeText,
                'status' => 'Active',
                'effective_from' => today()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
        $this->assertSame(14, $deadlineService->graceDays());
        $this->assertSame('2026-06-14', $deadlineService->originalDeadline(Carbon::parse('2026-05-31'))->toDateString());
        SystemSetting::query()->where('key', IncDeadlineService::SettingKeyGraceDays)->delete();

        $prereqCourse = Course::factory()->create(['code' => 'INC-101']);
        $dependentCourse = Course::factory()->create(['code' => 'INC-102']);
        $prereqSpec = CourseSpecification::factory()->create(['course_id' => $prereqCourse->id, 'credit_units' => 3.0]);
        $dependentSpec = CourseSpecification::factory()->create(['course_id' => $dependentCourse->id, 'credit_units' => 3.0]);
        CourseRequirement::factory()->create([
            'course_specification_id' => $dependentSpec->id,
            'related_course_id' => $prereqCourse->id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'state' => CourseRequirement::StateActive,
        ]);
        $entry1 = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $prereqSpec->id,
            'year_level' => '1',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $entry2 = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $dependentSpec->id,
            'year_level' => '1',
            'term_label' => 'Second Semester',
            'term_type' => Term::TypeSecondSemester,
        ]);

        $term = Term::factory()->create([
            'starts_on' => today()->subMonths(4),
            'ends_on' => today()->subDays(5),
            'state' => Term::StateActive,
        ]);
        $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry1->id]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id]);
        $assignment = app(ManageTeachingAssignment::class)->designate(
            $section,
            $faculty,
            $registrar,
            'REG-WAVE1-ASSIGN-001',
        );
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        $courseEnrollment = CourseEnrollment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => 3.0,
        ]);
        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'teaching_assignment_id' => $assignment->id,
            'state' => GradeRoster::StateReleased,
        ]);
        $row = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
            'current_outcome_code' => 'INC',
            'current_outcome_category' => GradeRosterRow::CategoryIncomplete,
            'released_at' => now(),
        ]);
        $incEvent = GradeOutcomeEvent::factory()->create([
            'grade_roster_row_id' => $row->id,
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => 'INC',
            'source_term_ends_on' => $term->ends_on,
            'deadline' => $deadlineService->originalDeadline($term->ends_on)->toDateString(),
            'new_category' => GradeRosterRow::CategoryIncomplete,
            'recorded_by' => $registrar->id,
            'released_at' => now(),
        ]);

        OfficialCourseResultProjection::clearCache($student->id);

        // 1. During active 21-day grace period: warning-only (Regular, not Irregular), but prerequisite is still blocked!
        $this->assertSame(AcademicDecision::EffectAllowed, app(AcademicEnrollmentEffect::class)->forStudent($student)['effect']);
        $reasons = app(IrregularStudentReasons::class)->forStudent($student);
        $this->assertFalse($reasons['is_irregular']);
        $this->assertCount(1, $reasons['inc_warnings']);
        $this->assertFalse(app(RegistrationAcademicEligibilityQuery::class)->satisfiedCourseIds($student)->contains($prereqCourse->id));

        // 2. If student had previously been tagged Irregular, completing & releasing INC reconciles them back to Regular!
        app(RecordAcademicDecision::class)->execute(
            $student,
            null,
            AcademicDecision::EffectAdvisingRequired,
            null,
            null,
            'Confirmed irregular – Incomplete grade (INC).',
            today(),
            null,
            $registrar,
            StudentProfile::StandingIrregular,
        );
        $this->assertSame(StudentProfile::StandingIrregular, $student->fresh()->academic_standing);

        $submission = app(SubmitIncCompletion::class)->execute($incEvent, '2.00', 'Complied within grace period.', $faculty);
        app(ReleaseIncCompletion::class)->execute($submission, $registrar);

        $this->assertSame(StudentProfile::StandingRegular, $student->fresh()->academic_standing);
        $afterRelease = app(IrregularStudentReasons::class)->forStudent($student->fresh());
        $this->assertFalse($afterRelease['is_irregular']);
        $this->assertSame('Regular', $afterRelease['status_label']);
        $this->assertTrue(app(RegistrationAcademicEligibilityQuery::class)->satisfiedCourseIds($student->fresh())->contains($prereqCourse->id));

        // 3. Expired INC automatically lapses to 5.00 (Failed) and triggers Irregular standing!
        $row2 = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => CourseEnrollment::factory()->create([
                'enrollment_id' => $enrollment->id,
                'term_offering_id' => TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry2->id])->id,
                'section_id' => $section->id,
                'is_current' => true,
                'status' => CourseEnrollment::StatusActive,
                'units_snapshot' => 3.0,
            ])->id,
            'current_outcome_code' => 'INC',
            'current_outcome_category' => GradeRosterRow::CategoryIncomplete,
            'released_at' => now(),
        ]);
        GradeOutcomeEvent::factory()->create([
            'grade_roster_row_id' => $row2->id,
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => 'INC',
            'source_term_ends_on' => today()->subDays(30),
            'deadline' => today()->subDay()->toDateString(),
            'new_category' => GradeRosterRow::CategoryIncomplete,
            'recorded_by' => $registrar->id,
            'released_at' => now(),
        ]);

        $lapsed = app(LapseOverdueIncompleteGrades::class)->lapseForStudent($student->fresh());
        $this->assertSame(1, $lapsed);
        $this->assertSame('5.00', $row2->fresh()->current_outcome_code);
        $this->assertSame(GradeRosterRow::CategoryFailed, $row2->fresh()->current_outcome_category);
        $this->assertDatabaseHas('grade_outcome_events', [
            'grade_roster_row_id' => $row2->id,
            'event_type' => GradeOutcomeEvent::TypeIncLapsed,
            'result_code' => '5.00',
        ]);

        $afterLapse = app(IrregularStudentReasons::class)->forStudent($student->fresh());
        $this->assertTrue($afterLapse['is_irregular']);
        $this->assertSame(AcademicDecision::EffectAdvisingRequired, $afterLapse['effect']);
    }

    #[Test]
    public function registrar_restore_regular_action_clears_irregular_standing_on_view_student_profile(): void
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $student = StudentProfile::factory()->create([
            'academic_standing' => StudentProfile::StandingIrregular,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        app(RecordAcademicDecision::class)->execute(
            $student,
            null,
            AcademicDecision::EffectAdvisingRequired,
            null,
            null,
            'Legacy irregular decision',
            today(),
            null,
            $registrar,
            StudentProfile::StandingIrregular,
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($registrar)
            ->test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->assertActionVisible('restoreRegular')
            ->callAction('restoreRegular', ['reason' => 'All deficiencies resolved.'])
            ->assertHasNoActionErrors();

        $this->assertSame(StudentProfile::StandingRegular, $student->fresh()->academic_standing);
        $this->assertSame(AcademicDecision::EffectAllowed, app(AcademicEnrollmentEffect::class)->forStudent($student->fresh())['effect']);
    }

    #[Test]
    public function year_level_standing_uses_non_compounding_75_percent_per_year_bracket_and_pre_student_fee_parity(): void
    {
        $program = Program::factory()->create(['duration_years' => 3]);
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id]);

        $yearEntries = [1 => [], 2 => [], 3 => []];
        foreach ([1, 2, 3] as $year) {
            for ($i = 1; $i <= 17; $i++) {
                $course = Course::factory()->create(['code' => "HM-{$year}".str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
                $spec = CourseSpecification::factory()->create(['course_id' => $course->id, 'credit_units' => 3.0]);
                $yearEntries[$year][] = CurriculumEntry::factory()->create([
                    'curriculum_version_id' => $curriculum->id,
                    'course_specification_id' => $spec->id,
                    'year_level' => (string) $year,
                    'term_label' => $i <= 9 ? 'First Semester' : 'Second Semester',
                    'sequence' => $i,
                ]);
            }
        }

        $allEntries = CurriculumEntry::query()
            ->with('courseSpecification')
            ->where('curriculum_version_id', $curriculum->id)
            ->get();

        $courseIdsFor = fn (array $entries): Collection => collect($entries)
            ->map(fn (CurriculumEntry $entry): int => (int) $entry->courseSpecification->course_id)
            ->values();

        // 8 of 17 Year-1 subjects (47.1%) -> stays First Year
        $this->assertSame(1, StudentYearLevelResolver::resolveYearFromEntries(
            $allEntries,
            $courseIdsFor(array_slice($yearEntries[1], 0, 8)),
        ));

        // 14 of 17 Year-1 subjects (82.4%, 3 back subjects) -> promotes to Second Year
        $this->assertSame(2, StudentYearLevelResolver::resolveYearFromEntries(
            $allEntries,
            $courseIdsFor(array_slice($yearEntries[1], 0, 14)),
        ));

        // 100% Year 1 + 50% Year 2 (8/17) -> stays Second Year (no compounding tolerance)
        $this->assertSame(2, StudentYearLevelResolver::resolveYearFromEntries(
            $allEntries,
            $courseIdsFor(array_merge($yearEntries[1], array_slice($yearEntries[2], 0, 8))),
        ));

        // 100% Year 1 + 13/17 Year 2 (76.5% of Year 2) -> promotes to Third Year
        $this->assertSame(3, StudentYearLevelResolver::resolveYearFromEntries(
            $allEntries,
            $courseIdsFor(array_merge($yearEntries[1], array_slice($yearEntries[2], 0, 13))),
        ));

        // Pre-student transferee enrollment fee standing matches transfer credit evaluation
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $applicantUser = User::factory()->create(['status' => User::StatusActive]);
        $application = AdmissionApplication::factory()->create([
            'user_id' => $applicantUser->id,
            'program_id' => $program->id,
            'application_path' => AdmissionApplication::PathTransferee,
        ]);
        $submission = ApplicationSubmissionVersion::factory()->for($application, 'application')->create();
        $application->update(['current_submission_version_id' => $submission->id]);
        $preStudentEnrollment = Enrollment::factory()->create([
            'credential_user_id' => $applicantUser->id,
            'admission_application_id' => $application->id,
            'student_profile_id' => null,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);

        $lines = collect(array_slice($yearEntries[1], 0, 14))
            ->mapWithKeys(fn (CurriculumEntry $entry): array => [
                $entry->id => [
                    'source_course_code' => $entry->courseSpecification->course->code,
                    'source_course_title' => $entry->courseSpecification->title,
                    'source_units' => 3.0,
                    'tor_grade' => '1.75',
                ],
            ])->all();

        app(StoreRegistrationCreditEvaluation::class)->store(
            ['enrollment_id' => $preStudentEnrollment->id, 'application_submission_version_id' => $submission->id],
            $curriculum,
            $lines,
            true,
            'MEMO-TRF-75',
            CarbonImmutable::today(),
            $registrar,
        );

        $this->assertSame(2, app(FeePlanCalculator::class)->resolveEnrollmentYearLevel($preStudentEnrollment->fresh()));
    }
}
