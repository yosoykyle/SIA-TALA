<?php

namespace Tests\Feature\Academics;

use App\Actions\Academics\CumulativeGwaProjection;
use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\AcademicProgressionService;
use App\Actions\StudentHub\StudentStudyContext;
use App\Actions\StudentProfiles\CohortGradeMatrixService;
use App\Actions\StudentProfiles\OnboardExistingStudent;
use App\Actions\StudentProfiles\OngoingStudentSpreadsheetImportService;
use App\Actions\StudentProfiles\RecordPriorAcademicCredits;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\StudentProfiles\Pages\ListStudentProfiles;
use App\Filament\Resources\StudentProfiles\Pages\ViewStudentProfile;
use App\Filament\Student\Pages\Enrollment as StudentEnrollmentPage;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseRequirement;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class IrregularStandingYearLevelAndOnboardingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_irregular_onboarding_supports_completed_through_with_exceptions_and_spreadsheet_import(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('IRRG');
        $entries = $fixture['entries'];

        // 1. Direct OnboardExistingStudent with Irregular standing + Completed Through Year 2 Sem 2 + 4 exception types.
        $onboarded = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8801',
            'first_name' => 'Marco',
            'last_name' => 'Alvarez',
            'email' => 'marco.alvarez.8801@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'completed_through_year_level' => 2,
            'completed_through_term_type' => Term::TypeSecondSemester,
            'prior_academic_year_label' => 'AY 2024-2025',
            'prior_exceptions' => [
                [
                    'curriculum_entry_id' => $entries['y1_s1_b']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                    'academic_year_label' => 'AY 2024-2025',
                    'term_label' => 'First Semester',
                    'year_level' => 1,
                ],
                [
                    'curriculum_entry_id' => $entries['y2_s1_a']->id,
                    'status' => PriorAcademicCredit::ResultInc,
                ],
                [
                    'curriculum_entry_id' => $entries['y2_s1_b']->id,
                    'status' => PriorAcademicCredit::ResultDropped,
                ],
                [
                    'curriculum_entry_id' => $entries['y2_s2_b']->id,
                    'status' => 'not_taken',
                ],
            ],
            'send_activation_email' => false,
        ], $registrar);

        $profile = $onboarded['profile'];
        $credits = PriorAcademicCredit::query()->active()->where('student_profile_id', $profile->id)->get()->keyBy('curriculum_entry_id');

        // Year 1..Year 2 Sem 2 has 8 entries; 1 is Not Taken, 3 are Failed/INC/DRP, 4 are CREDIT!
        $this->assertCount(7, $credits);
        $this->assertSame('CREDIT', $credits->get($entries['y1_s1_a']->id)?->effectiveResultCode());
        $this->assertSame('CREDIT', $credits->get($entries['y1_s2_a']->id)?->effectiveResultCode());
        $this->assertSame('CREDIT', $credits->get($entries['y1_s2_b']->id)?->effectiveResultCode());
        $this->assertSame('CREDIT', $credits->get($entries['y2_s2_a']->id)?->effectiveResultCode());

        $failed = $credits->get($entries['y1_s1_b']->id);
        $this->assertSame(PriorAcademicCredit::ResultFailed, $failed?->result_status);
        $this->assertSame('5.00', $failed?->effectiveResultCode());
        $this->assertSame(1, $failed?->year_level);
        $this->assertSame('First Semester', $failed?->term_label);
        $this->assertSame('AY 2024-2025', $failed?->academic_year_label);

        $inc = $credits->get($entries['y2_s1_a']->id);
        $this->assertSame(PriorAcademicCredit::ResultInc, $inc?->result_status);
        $this->assertSame('INC', $inc?->effectiveResultCode());
        $this->assertSame(2, $inc?->year_level);

        $drp = $credits->get($entries['y2_s1_b']->id);
        $this->assertSame(PriorAcademicCredit::ResultDropped, $drp?->result_status);
        $this->assertSame('DRP', $drp?->effectiveResultCode());

        // Not Taken exception has NO PriorAcademicCredit row.
        $this->assertFalse($credits->has($entries['y2_s2_b']->id));

        // 2. Cohort spreadsheet import with Irregular + prior_exceptions string applies Completed Through + Exceptions.
        $importer = app(OngoingStudentSpreadsheetImportService::class);
        $scope = [
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'completed_through_year_level' => 1,
            'completed_through_term_type' => Term::TypeSecondSemester,
        ];
        $preview = $importer->buildPreview([
            [
                'row_key' => 'row_1',
                'source_row' => 2,
                'student_number' => 'SIA-2024-8802',
                'first_name' => 'Nadine',
                'last_name' => 'Reyes',
                'email' => 'nadine.reyes.8802@example.test',
                'academic_standing' => 'Irregular',
                'lifecycle_status' => 'ACTIVE',
                'prior_exceptions' => $entries['y1_s1_b']->courseSpecification->course->code.':5.00, '.$entries['y1_s2_b']->courseSpecification->course->code.':NOT_TAKEN',
            ],
        ], [], $scope);

        $this->assertSame(1, $preview['summary']['ready_new']);
        $this->assertSame(3, $preview['rows'][0]['prior_credits_to_apply']);
        $this->assertSame(1, $preview['rows'][0]['completed_through_year_level']);

        $commit = $importer->commitImport($registrar, $preview['rows'], sendActivationEmails: false, cohortScope: $scope);
        $this->assertSame(1, $commit['created_students']);
        $this->assertSame(3, $commit['prior_credits_recorded']);

        $nadine = StudentProfile::query()->where('student_number', 'SIA-2024-8802')->firstOrFail();
        $nadineCredits = PriorAcademicCredit::query()->active()->where('student_profile_id', $nadine->id)->get()->keyBy('curriculum_entry_id');
        $this->assertCount(3, $nadineCredits);
        $this->assertSame('5.00', $nadineCredits->get($entries['y1_s1_b']->id)?->effectiveResultCode());
        $this->assertFalse($nadineCredits->has($entries['y1_s2_b']->id));

        // 3. Registrar UI addExistingStudent modal accepts Completed Through + Repeater prior_exceptions for Irregulars.
        Livewire::test(ListStudentProfiles::class)
            ->callAction('addExistingStudent', data: [
                'student_number' => 'SIA-2024-8803',
                'first_name' => 'Paolo',
                'last_name' => 'Lim',
                'email' => 'paolo.lim.8803@example.test',
                'program_id' => $fixture['program']->id,
                'entry_academic_year_id' => $fixture['ayEarlier']->id,
                'curriculum_version_id' => $fixture['curriculum']->id,
                'completed_through_term' => '1|'.Term::TypeSecondSemester,
                'prior_academic_year_label' => 'AY 2024-2025',
                'prior_exceptions' => [
                    [
                        'curriculum_entry_id' => $entries['y1_s1_b']->id,
                        'status' => PriorAcademicCredit::ResultFailed,
                        'final_grade' => '5.00',
                        'academic_year_label' => 'AY 2024-2025',
                        'term_label' => 'First Semester',
                        'year_level' => 1,
                    ],
                ],
                'academic_standing' => StudentProfile::StandingIrregular,
                'lifecycle_status' => StudentProfile::LifecycleActive,
                'send_activation_email' => false,
            ])
            ->assertHasNoActionErrors();

        $paolo = StudentProfile::query()->where('student_number', 'SIA-2024-8803')->firstOrFail();
        $this->assertSame(4, PriorAcademicCredit::query()->active()->where('student_profile_id', $paolo->id)->count());
        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $paolo->id,
            'curriculum_entry_id' => $entries['y1_s1_b']->id,
            'result_status' => PriorAcademicCredit::ResultFailed,
            'final_grade' => '5.00',
        ]);
    }

    public function test_three_state_manage_prior_subjects_records_passed_deficient_with_origin_and_surfaces_failure_origin_on_profile(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('MNG3');
        $entries = $fixture['entries'];

        $profile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8810',
            'first_name' => 'Celine',
            'last_name' => 'Bautista',
            'email' => 'celine.8810@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        Livewire::test(ViewStudentProfile::class, ['record' => $profile->getRouteKey()])
            ->callAction('recordPriorSubjects', data: [
                'academic_year_label' => 'AY 2024-2025',
                'entry_outcomes' => [
                    'e'.$entries['y1_s1_a']->id => ['status' => 'passed'],
                    'e'.$entries['y1_s1_b']->id => [
                        'status' => 'deficient',
                        'result_status' => PriorAcademicCredit::ResultFailed,
                        'final_grade' => '5.00',
                        'year_level' => 1,
                        'term_label' => 'First Semester',
                        'academic_year_label' => 'AY 2024-2025',
                    ],
                    'e'.$entries['y1_s2_a']->id => ['status' => 'not_taken'],
                ],
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $profile->id,
            'curriculum_entry_id' => $entries['y1_s1_a']->id,
            'result_status' => PriorAcademicCredit::ResultCredited,
            'state' => PriorAcademicCredit::StateActive,
        ]);
        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $profile->id,
            'curriculum_entry_id' => $entries['y1_s1_b']->id,
            'result_status' => PriorAcademicCredit::ResultFailed,
            'final_grade' => '5.00',
            'year_level' => 1,
            'term_label' => 'First Semester',
            'academic_year_label' => 'AY 2024-2025',
            'state' => PriorAcademicCredit::StateActive,
        ]);
        $this->assertDatabaseMissing('prior_academic_credits', [
            'student_profile_id' => $profile->id,
            'curriculum_entry_id' => $entries['y1_s2_a']->id,
            'state' => PriorAcademicCredit::StateActive,
        ]);

        // ViewStudentProfile Overview & Academic tabs surface Failure Origin.
        $failedCode = $entries['y1_s1_b']->courseSpecification->course->code;
        Livewire::test(ViewStudentProfile::class, ['record' => $profile->getRouteKey()])
            ->assertSee($failedCode)
            ->assertSee('Failed in Year 1, First Semester (AY 2024-2025)');

        Livewire::withQueryParams(['recordTab' => 'academic'])
            ->test(ViewStudentProfile::class, ['record' => $profile->getRouteKey()])
            ->assertSee('Failed in Year 1, First Semester (AY 2024-2025)');
    }

    public function test_upsert_prior_credit_preserves_multi_attempt_retakes_across_periods_and_upgrades_credit_placeholders(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('RETK');
        $entry = $fixture['entries']['y1_s1_a'];
        $records = app(RecordPriorAcademicCredits::class);

        $profile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8820',
            'first_name' => 'Gino',
            'last_name' => 'Torres',
            'email' => 'gino.8820@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        // Attempt 1: 5.00 in Year 1 First Semester (AY 2024-2025).
        $attempt1 = $records->upsertPriorCredit($profile, [
            'course_specification_id' => $entry->course_specification_id,
            'curriculum_entry_id' => $entry->id,
            'academic_year_label' => 'AY 2024-2025',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'final_grade' => '5.00',
            'result_status' => PriorAcademicCredit::ResultFailed,
        ], $registrar);

        // Attempt 2: 2.25 in Year 1 Second Semester (AY 2024-2025) -> must create separate row!
        $attempt2 = $records->upsertPriorCredit($profile, [
            'course_specification_id' => $entry->course_specification_id,
            'curriculum_entry_id' => $entry->id,
            'academic_year_label' => 'AY 2024-2025',
            'term_label' => 'Second Semester',
            'year_level' => 1,
            'final_grade' => '2.25',
            'result_status' => PriorAcademicCredit::ResultPassed,
        ], $registrar);

        $this->assertNotSame($attempt1->id, $attempt2->id);
        $this->assertSame(2, PriorAcademicCredit::query()->active()
            ->where('student_profile_id', $profile->id)
            ->where('course_specification_id', $entry->course_specification_id)
            ->count());

        // Same-period upsert updates attempt 2 in place without creating a 3rd row.
        $updatedAttempt2 = $records->upsertPriorCredit($profile, [
            'course_specification_id' => $entry->course_specification_id,
            'curriculum_entry_id' => $entry->id,
            'academic_year_label' => 'AY 2024-2025',
            'term_label' => 'Second Semester',
            'year_level' => 1,
            'final_grade' => '2.00',
            'result_status' => PriorAcademicCredit::ResultPassed,
        ], $registrar);

        $this->assertSame($attempt2->id, $updatedAttempt2->id);
        $this->assertSame('2.00', $attempt2->fresh()->effectiveResultCode());
        $this->assertSame('5.00', $attempt1->fresh()->effectiveResultCode());

        // CREDIT placeholder on another subject upgrades in place.
        $entryB = $fixture['entries']['y1_s1_b'];
        $placeholder = PriorAcademicCredit::query()->create([
            'student_profile_id' => $profile->id,
            'course_specification_id' => $entryB->course_specification_id,
            'curriculum_entry_id' => $entryB->id,
            'academic_year_label' => 'Prior Institutional Record',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'units' => 3,
            'final_grade' => 'CREDIT',
            'result_status' => PriorAcademicCredit::ResultCredited,
            'state' => PriorAcademicCredit::StateActive,
            'recorded_by' => $registrar->id,
            'recorded_at' => now(),
        ]);

        $upgraded = $records->upsertPriorCredit($profile, [
            'course_specification_id' => $entryB->course_specification_id,
            'curriculum_entry_id' => $entryB->id,
            'academic_year_label' => 'AY 2024-2025',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'final_grade' => '1.75',
            'result_status' => PriorAcademicCredit::ResultPassed,
        ], $registrar);

        $this->assertSame($placeholder->id, $upgraded->id);
        $this->assertSame('1.75', $upgraded->effectiveResultCode());
    }

    public function test_ched_earned_unit_percentage_brackets_keep_third_year_irregular_with_year_one_failure_at_year_three(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('CHED');
        $entries = $fixture['entries'];

        // 4-year curriculum: 16 entries * 3 units = 48 total units (<25% Y1, 25-49% Y2, 50-74% Y3, >=75% Y4).
        $profile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8830',
            'first_name' => 'ThirdYear',
            'last_name' => 'Irregular',
            'email' => 'ched.8830@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'completed_through_year_level' => 3,
            'completed_through_term_type' => Term::TypeFirstSemester,
            'prior_exceptions' => [
                [
                    'curriculum_entry_id' => $entries['y1_s1_a']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                    'year_level' => 1,
                    'term_label' => 'First Semester',
                    'academic_year_label' => 'AY 2023-2024',
                ],
            ],
            'send_activation_email' => false,
        ], $registrar)['profile'];

        // Passed 9 of 16 subjects (27 / 48 units = 56.25% -> Year 3!), DESPITE having 1 failed Year 1 subject!
        $studyContext = app(StudentStudyContext::class)->forStudent($profile->user);
        $this->assertSame(['3'], $studyContext['curriculum_levels']);
        $this->assertSame('Third Year', $studyContext['study_level_label']);

        // 0 earned units (only a failed record) -> Year 1!
        $zeroEarned = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8831',
            'first_name' => 'Zero',
            'last_name' => 'Earned',
            'email' => 'ched.8831@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'prior_exceptions' => [
                [
                    'curriculum_entry_id' => $entries['y1_s1_a']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                ],
            ],
            'send_activation_email' => false,
        ], $registrar)['profile'];
        $this->assertSame(['1'], app(StudentStudyContext::class)->forStudent($zeroEarned->user)['curriculum_levels']);

        // 2-year curriculum: 6 / 12 = 50% -> Year 2.
        $twoYear = $this->createNYearProgramProfile(2, earnedSubjects: 2, totalSubjectsPerYear: 2, actor: $registrar);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($twoYear->user)['curriculum_levels']);

        // 5-year curriculum: Years 1..3 complete -> Year 4.
        $fiveYear = $this->createNYearProgramProfile(5, earnedSubjects: 6, totalSubjectsPerYear: 2, actor: $registrar);
        $this->assertSame(['4'], app(StudentStudyContext::class)->forStudent($fiveYear->user)['curriculum_levels']);
    }

    public function test_dynamic_n_year_provisional_standing_handles_uneven_three_year_diploma_without_demoting_for_one_back_subject(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        // Uneven 3-year Diploma (DIT): Y1 = 30u (10x3u), Y2 = 45u (15x3u), Y3 = 45u (15x3u) -> 120u total.
        $fixture = $this->createUnevenCurriculumFixture('DIT3', 3, [1 => 10, 2 => 15, 3 => 15]);
        $entries = $fixture['entries'];

        // 1. Halfway through Year 1 (15u / 30u, 1st Sem only) stays Year 1.
        $midYearOne = $this->createProfileWithEarnedRange($fixture['program'], $fixture['curriculum'], $entries, range(0, 4), $registrar);
        $this->assertSame(['1'], app(StudentStudyContext::class)->forStudent($midYearOne->user)['curriculum_levels']);

        // 2. Passing all 30u of Year 1 (only 25% of 120u!) advances to Year 2 (equal 1/3 slicing at 33.3% would wrongly leave Year 1).
        $completedYearOne = $this->createProfileWithEarnedRange($fixture['program'], $fixture['curriculum'], $entries, range(0, 9), $registrar);
        $yearOneContext = app(StudentStudyContext::class)->forStudent($completedYearOne->user);
        $this->assertSame(['2'], $yearOneContext['curriculum_levels']);
        $this->assertSame('Second Year', $yearOneContext['study_level_label']);

        // 3. Completing Year 1 minus 1 failed 3u back subject (27u / 30u) still resolves to Year 2.
        $oneBackYearOne = $this->createProfileWithEarnedRange($fixture['program'], $fixture['curriculum'], $entries, range(1, 9), $registrar, [$entries[0]]);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($oneBackYearOne->user)['curriculum_levels']);

        // 4. Completing Year 1 + Year 2 minus 1 Year 1 back subject (72u / 75u) resolves to Year 3 without demoting.
        $oneBackYearTwo = $this->createProfileWithEarnedRange($fixture['program'], $fixture['curriculum'], $entries, range(1, 24), $registrar, [$entries[0]]);
        $yearThreeContext = app(StudentStudyContext::class)->forStudent($oneBackYearTwo->user);
        $this->assertSame(['3'], $yearThreeContext['curriculum_levels']);
        $this->assertSame('Third Year', $yearThreeContext['study_level_label']);
    }

    public function test_dynamic_n_year_provisional_standing_scales_across_two_four_five_and_six_year_programs_and_fallbacks(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);

        // 2-year Associate/Certificate with uneven load (Y1=24u [8x3u], Y2=30u [10x3u]).
        $twoYr = $this->createUnevenCurriculumFixture('ASC2', 2, [1 => 8, 2 => 10]);
        $twoYrMidY1 = $this->createProfileWithEarnedRange($twoYr['program'], $twoYr['curriculum'], $twoYr['entries'], range(0, 3), $registrar);
        $twoYrY1WithBack = $this->createProfileWithEarnedRange($twoYr['program'], $twoYr['curriculum'], $twoYr['entries'], range(1, 7), $registrar, [$twoYr['entries'][0]]);
        $this->assertSame(['1'], app(StudentStudyContext::class)->forStudent($twoYrMidY1->user)['curriculum_levels']);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($twoYrY1WithBack->user)['curriculum_levels']);

        // 4-year BS with uneven load (Y1=30u [10x3u], Y2=42u [14x3u], Y3=42u [14x3u], Y4=30u [10x3u], total=144u).
        $fourYr = $this->createUnevenCurriculumFixture('BS4U', 4, [1 => 10, 2 => 14, 3 => 14, 4 => 10]);
        $fourYrY1Done = $this->createProfileWithEarnedRange($fourYr['program'], $fourYr['curriculum'], $fourYr['entries'], range(0, 9), $registrar);
        $fourYrY2WithBack = $this->createProfileWithEarnedRange($fourYr['program'], $fourYr['curriculum'], $fourYr['entries'], range(1, 23), $registrar, [$fourYr['entries'][0]]);
        $fourYrY3WithBack = $this->createProfileWithEarnedRange($fourYr['program'], $fourYr['curriculum'], $fourYr['entries'], range(1, 37), $registrar, [$fourYr['entries'][0]]);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($fourYrY1Done->user)['curriculum_levels']);
        $this->assertSame(['3'], app(StudentStudyContext::class)->forStudent($fourYrY2WithBack->user)['curriculum_levels']);
        $this->assertSame(['4'], app(StudentStudyContext::class)->forStudent($fourYrY3WithBack->user)['curriculum_levels']);

        // 5-year Engineering (Y1=30u, Y2=36u, Y3=36u, Y4=36u, Y5=30u).
        $fiveYr = $this->createUnevenCurriculumFixture('EN5U', 5, [1 => 10, 2 => 12, 3 => 12, 4 => 12, 5 => 10]);
        $fiveYrY4WithBack = $this->createProfileWithEarnedRange($fiveYr['program'], $fiveYr['curriculum'], $fiveYr['entries'], range(1, 45), $registrar, [$fiveYr['entries'][0]]);
        $this->assertSame(['5'], app(StudentStudyContext::class)->forStudent($fiveYrY4WithBack->user)['curriculum_levels']);

        // 6-year program with word-form year labels ('First Year'..'Sixth Year').
        $sixYr = $this->createUnevenCurriculumFixture('MD6W', 6, [1 => 4, 2 => 4, 3 => 4, 4 => 4, 5 => 4, 6 => 4], wordLabels: true);
        $sixYrY5WithBack = $this->createProfileWithEarnedRange($sixYr['program'], $sixYr['curriculum'], $sixYr['entries'], range(1, 19), $registrar, [$sixYr['entries'][0]]);
        $this->assertSame(['6'], app(StudentStudyContext::class)->forStudent($sixYrY5WithBack->user)['curriculum_levels']);
        $this->assertSame(6, app(AcademicProgressionService::class)->evaluate($sixYrY5WithBack)['curriculum_length']);
        $matrixTerms = app(CohortGradeMatrixService::class)->availableTermsForCurriculum($sixYr['curriculum']->id);
        $this->assertCount(12, $matrixTerms);
        $this->assertSame(6, $matrixTerms[11]['year_level']);

        // Zero-credit-unit curriculum falls back gracefully to per-year subject counts (4 subjects/year across 3 years).
        $zeroUnit = $this->createUnevenCurriculumFixture('ZRU3', 3, [1 => 4, 2 => 4, 3 => 4], creditUnits: 0.0);
        $zeroUnitY1Done = $this->createProfileWithEarnedRange($zeroUnit['program'], $zeroUnit['curriculum'], $zeroUnit['entries'], range(0, 2), $registrar, [$zeroUnit['entries'][3]]);
        $zeroUnitY2Done = $this->createProfileWithEarnedRange($zeroUnit['program'], $zeroUnit['curriculum'], $zeroUnit['entries'], range(0, 7), $registrar);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($zeroUnitY1Done->user)['curriculum_levels']);
        $this->assertSame(['3'], app(StudentStudyContext::class)->forStudent($zeroUnitY2Done->user)['curriculum_levels']);

        // Unplaced entries (all 'Bridging', no numeric/ordinal year level) fall back to duration_years proportional 1/N brackets.
        $bridgingProgram = Program::factory()->create(['code' => 'BRG3', 'duration_years' => 3, 'is_active' => true]);
        $bridgingCurriculum = CurriculumVersion::factory()->for($bridgingProgram)->create(['state' => CurriculumVersion::StateActive]);
        $bridgingEntries = [];
        for ($i = 1; $i <= 3; $i++) {
            $course = Course::factory()->create(['code' => "BRG-{$i}"]);
            $spec = CourseSpecification::factory()->for($course)->create(['credit_units' => 3, 'state' => CourseSpecification::StateActive]);
            $bridgingEntries[] = CurriculumEntry::factory()->for($bridgingCurriculum)->for($spec, 'courseSpecification')->create([
                'year_level' => 'Bridging',
                'term_type' => Term::TypeFirstSemester,
                'term_label' => 'First Semester',
                'sequence' => $i,
            ]);
        }
        $bridgingProfile = $this->createProfileWithEarnedRange($bridgingProgram, $bridgingCurriculum, $bridgingEntries, [0], $registrar);
        $this->assertSame(['2'], app(StudentStudyContext::class)->forStudent($bridgingProfile->user)['curriculum_levels']);
    }

    public function test_irregular_year_filter_chips_render_chronologically_for_five_year_word_form_curriculum(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createUnevenCurriculumFixture('FLT5', 5, [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1], wordLabels: true);
        $entries = $fixture['entries'];

        $ay = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(8)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($ay)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'registration_applicability' => 'AllEligible',
        ]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);

        foreach ($entries as $idx => $entry) {
            $offering = TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
                'state' => TermOffering::StateScheduled,
                'category' => TermOffering::CategoryRegular,
            ]);
            $section = Section::factory()->create([
                'term_offering_id' => $offering->id,
                'code' => 'FLT-'.($idx + 1).'-A',
                'state' => Section::StateOpen,
                'capacity' => 30,
            ]);
            PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
                'section_id' => $section->id,
                'day_of_week' => $idx + 1,
                'starts_at' => '08:00:00',
                'ends_at' => '09:30:00',
            ]);
        }

        $profile = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Filter',
            'last_name' => 'FiveYear',
            'email' => 'filter.5yr.'.uniqid().'@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $registrar)['profile'];
        $profile->user->forceFill([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ])->save();
        $profile->user->assignRole('student');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $case = Enrollment::factory()->create([
            'credential_user_id' => $profile->user_id,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'current_proposal_version_id' => null,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        $this->flushSession();
        $modal = Livewire::actingAs($profile->user->fresh())
            ->test(StudentEnrollmentPage::class)
            ->assertOk()
            ->mountAction('applyAsIrregular');

        $html = $modal->getMountedActionModalHtml();
        $positions = [];
        foreach (['First Year', 'Second Year', 'Third Year', 'Fourth Year', 'Fifth Year'] as $label) {
            $pos = strpos($html, $label);
            $this->assertNotFalse($pos, "Missing year filter label {$label}");
            $positions[] = $pos;
        }

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Year filter options should appear in chronological 1..5 order.');
    }

    public function test_irregular_reasons_distinguish_missing_prior_history_from_confirmed_deficiency_and_attribute_failure_origin(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('HIST');
        $entries = $fixture['entries'];

        // Active term in AY 2026-2027 (later than ayEarlier = AY 2024-2025).
        $activeTerm = Term::factory()->for($fixture['ayActive'])->create([
            'state' => Term::StateActive,
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
        ]);

        // 1. Multi-year onboarded student with 0 prior credits -> Missing Prior History (NOT Confirmed Deficiency).
        $missingHistoryProfile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8840',
            'first_name' => 'Missing',
            'last_name' => 'History',
            'email' => 'missing.8840@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $reasonsService = app(IrregularStudentReasons::class);
        $missingReview = $reasonsService->forStudent($missingHistoryProfile, $activeTerm);
        $this->assertTrue($missingReview['has_missing_prior_history']);
        $this->assertFalse($missingReview['has_confirmed_deficiency']);
        $this->assertNotNull($missingReview['missing_prior_history_reason']);
        $this->assertSame([], $missingReview['failure_origins']);
        $this->assertTrue($reasonsService->hasMissingPriorHistory($missingHistoryProfile, $activeTerm));

        // AcademicProgressionService does not falsely label missing prior history as Blocked by Prerequisite.
        CourseRequirement::factory()->create([
            'course_specification_id' => $entries['y2_s1_a']->course_specification_id,
            'related_course_id' => $entries['y1_s1_a']->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'g1',
            'state' => CourseRequirement::StateActive,
        ]);
        TermOffering::factory()->create([
            'term_id' => $activeTerm->id,
            'curriculum_entry_id' => $entries['y2_s1_a']->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $progression = app(AcademicProgressionService::class)->evaluate($missingHistoryProfile, $activeTerm);
        $this->assertSame(StudentProfile::StandingNotYetEvaluated, $progression['standing']);
        $this->assertTrue($progression['has_missing_prior_history']);
        $this->assertFalse($progression['recommendation']['available']);

        // 2. Confirmed Deficiency student with Year 2 failure -> has_missing_prior_history false, has_confirmed_deficiency true, structured Failure Origin.
        $confirmedProfile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8841',
            'first_name' => 'Confirmed',
            'last_name' => 'Deficient',
            'email' => 'confirmed.8841@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'completed_through_year_level' => 2,
            'completed_through_term_type' => Term::TypeFirstSemester,
            'prior_academic_year_label' => 'AY 2025-2026',
            'prior_exceptions' => [
                [
                    'curriculum_entry_id' => $entries['y2_s1_a']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                    'year_level' => 2,
                    'term_label' => '1st Semester',
                    'academic_year_label' => 'AY 2025-2026',
                ],
            ],
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $confirmedReview = $reasonsService->forStudent($confirmedProfile, $activeTerm);
        $this->assertFalse($confirmedReview['has_missing_prior_history']);
        $this->assertTrue($confirmedReview['has_confirmed_deficiency']);
        $this->assertNull($confirmedReview['missing_prior_history_reason']);
        $this->assertCount(1, $confirmedReview['failure_origins']);
        $this->assertSame('Failed in Year 2, 1st Semester (AY 2025-2026)', $confirmedReview['failure_origins'][0]['label']);
        $this->assertSame(2, $confirmedReview['failure_origins'][0]['year_level']);
        $this->assertSame('1st Semester', $confirmedReview['failure_origins'][0]['term_label']);
        $this->assertSame('AY 2025-2026', $confirmedReview['failure_origins'][0]['academic_year_label']);
        $this->assertSame($confirmedReview['failure_origins'], $confirmedReview['primary']['origins']);
    }

    public function test_curriculum_evaluation_counts_only_actual_deficiencies_and_locks_not_taken_prerequisites(): void
    {
        Notification::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createFourYearCurriculumFixture('EVAL');
        $entries = $fixture['entries'];

        // y2_s2_a requires y1_s1_b (not_taken), y3_s1_a requires y1_s1_a (passed).
        CourseRequirement::factory()->create([
            'course_specification_id' => $entries['y2_s2_a']->course_specification_id,
            'related_course_id' => $entries['y1_s1_b']->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'g-y2',
            'state' => CourseRequirement::StateActive,
        ]);
        CourseRequirement::factory()->create([
            'course_specification_id' => $entries['y3_s1_a']->course_specification_id,
            'related_course_id' => $entries['y1_s1_a']->courseSpecification->course_id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'group_key' => 'g-y3',
            'state' => CourseRequirement::StateActive,
        ]);

        // Student completed through Year 2 Sem 1, EXCEPT y1_s1_b (Not Taken gap) and y2_s1_a (Failed 5.00).
        // Year 2 Sem 2..Year 4 subjects are future not_taken subjects -> must NOT inflate deficiency_count!
        $profile = app(OnboardExistingStudent::class)->execute([
            'student_number' => 'SIA-2024-8850',
            'first_name' => 'Eval',
            'last_name' => 'Student',
            'email' => 'eval.8850@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'completed_through_year_level' => 2,
            'completed_through_term_type' => Term::TypeFirstSemester,
            'prior_exceptions' => [
                [
                    'curriculum_entry_id' => $entries['y1_s1_b']->id,
                    'status' => 'not_taken',
                ],
                [
                    'curriculum_entry_id' => $entries['y2_s1_a']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                ],
            ],
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $evaluation = app(CurriculumEvaluation::class)->forStudent($profile);
        $byEntry = collect($evaluation['required'])->keyBy('curriculum_entry.id');

        // Only 2 actual deficiencies: y2_s1_a (failed) + y1_s1_b (skipped Year 1 gap while progressed to Year 2),
        // NOT the 10 future Year 2 Sem 2..Year 4 not_taken subjects!
        $this->assertSame(2, $evaluation['deficiency_count']);
        $this->assertSame(12, $evaluation['checklist_totals']['remaining']);

        // y2_s2_a is locked because its prerequisite y1_s1_b is not_taken!
        $this->assertSame('locked', $byEntry->get($entries['y2_s2_a']->id)['checklist_state']);
        $this->assertSame([$entries['y1_s1_b']->courseSpecification->course->code], $byEntry->get($entries['y2_s2_a']->id)['locked_by']);

        // y3_s1_a is NOT locked because its prerequisite y1_s1_a is passed!
        $this->assertSame('not_taken', $byEntry->get($entries['y3_s1_a']->id)['checklist_state']);
        $this->assertSame([], $byEntry->get($entries['y3_s1_a']->id)['locked_by']);
    }

    /**
     * @return array{
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     ayEarlier: AcademicYear,
     *     ayActive: AcademicYear,
     *     entries: array<string, CurriculumEntry>
     * }
     */
    private function createFourYearCurriculumFixture(string $prefix): array
    {
        $program = Program::factory()->create([
            'code' => $prefix,
            'name' => "{$prefix} Information Technology",
            'duration_years' => 4,
            'is_active' => true,
        ]);

        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'version_code' => "{$prefix}-2024",
            'state' => CurriculumVersion::StateActive,
        ]);

        $ayEarlier = AcademicYear::factory()->create([
            'label' => 'AY 2024-2025',
            'starts_on' => '2024-08-01',
            'ends_on' => '2025-05-31',
            'state' => AcademicYear::StateClosed,
        ]);

        $ayActive = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-08-01',
            'ends_on' => '2027-05-31',
            'state' => AcademicYear::StateActive,
        ]);

        $entries = [];
        $sequence = 1;
        for ($year = 1; $year <= 4; $year++) {
            foreach ([
                's1' => [Term::TypeFirstSemester, 'First Semester'],
                's2' => [Term::TypeSecondSemester, 'Second Semester'],
            ] as $semKey => [$termType, $termLabel]) {
                foreach (['a', 'b'] as $slot) {
                    $code = "{$prefix}-{$year}{$semKey}{$slot}";
                    $course = Course::factory()->create(['code' => strtoupper($code)]);
                    $spec = CourseSpecification::factory()->for($course)->create([
                        'title' => "Subject {$code}",
                        'credit_units' => 3,
                        'state' => CourseSpecification::StateActive,
                    ]);
                    $entries["y{$year}_{$semKey}_{$slot}"] = CurriculumEntry::factory()
                        ->for($curriculum)
                        ->for($spec, 'courseSpecification')
                        ->create([
                            'year_level' => (string) $year,
                            'term_type' => $termType,
                            'term_label' => $termLabel,
                            'sequence' => $sequence++,
                        ])->load('courseSpecification.course');
                }
            }
        }

        return [
            'program' => $program,
            'curriculum' => $curriculum,
            'ayEarlier' => $ayEarlier,
            'ayActive' => $ayActive,
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<int, int>  $subjectCountsByYear
     * @return array{program: Program, curriculum: CurriculumVersion, entries: list<CurriculumEntry>}
     */
    private function createUnevenCurriculumFixture(
        string $prefix,
        int $years,
        array $subjectCountsByYear,
        float $creditUnits = 3.0,
        bool $wordLabels = false,
    ): array {
        $program = Program::factory()->create([
            'code' => $prefix,
            'duration_years' => $years,
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $wordMap = [
            1 => 'First Year',
            2 => 'Second Year',
            3 => 'Third Year',
            4 => 'Fourth Year',
            5 => 'Fifth Year',
            6 => 'Sixth Year',
        ];
        $entries = [];
        $seq = 1;

        for ($year = 1; $year <= $years; $year++) {
            $count = $subjectCountsByYear[$year] ?? 0;
            $yearLabel = $wordLabels ? ($wordMap[$year] ?? "Year {$year}") : (string) $year;

            for ($idx = 1; $idx <= $count; $idx++) {
                $course = Course::factory()->create(['code' => "{$prefix}-{$year}{$idx}-".uniqid()]);
                $spec = CourseSpecification::factory()->for($course)->create([
                    'title' => "{$prefix} Subject {$year}-{$idx}",
                    'credit_units' => $creditUnits,
                    'state' => CourseSpecification::StateActive,
                ]);
                $entries[] = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
                    'year_level' => $yearLabel,
                    'term_type' => $idx <= (int) ceil($count / 2) ? Term::TypeFirstSemester : Term::TypeSecondSemester,
                    'term_label' => $idx <= (int) ceil($count / 2) ? 'First Semester' : 'Second Semester',
                    'sequence' => $seq++,
                ]);
            }
        }

        return [
            'program' => $program,
            'curriculum' => $curriculum,
            'entries' => $entries,
        ];
    }

    /**
     * @param  list<CurriculumEntry>  $entries
     * @param  list<int>  $earnedIndices
     * @param  list<CurriculumEntry>  $failedEntries
     */
    private function createProfileWithEarnedRange(
        Program $program,
        CurriculumVersion $curriculum,
        array $entries,
        array $earnedIndices,
        User $actor,
        array $failedEntries = [],
    ): StudentProfile {
        $profile = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Dynamic',
            'last_name' => 'Student',
            'email' => strtolower($program->code.'.'.uniqid().'@example.test'),
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $actor)['profile'];

        $priorItems = [];
        foreach ($earnedIndices as $index) {
            $entry = $entries[$index];
            $parsedYear = CurriculumEntry::parseYearLevelNumber($entry->year_level);
            $priorItems[] = [
                'course_specification_id' => $entry->course_specification_id,
                'curriculum_entry_id' => $entry->id,
                'academic_year_label' => 'AY 2024-2025',
                'term_label' => $entry->term_label ?: 'First Semester',
                'year_level' => $parsedYear > 0 ? $parsedYear : 1,
                'final_grade' => '2.00',
                'result_status' => PriorAcademicCredit::ResultPassed,
            ];
        }

        foreach ($failedEntries as $failedEntry) {
            $parsedYear = CurriculumEntry::parseYearLevelNumber($failedEntry->year_level);
            $priorItems[] = [
                'course_specification_id' => $failedEntry->course_specification_id,
                'curriculum_entry_id' => $failedEntry->id,
                'academic_year_label' => 'AY 2024-2025',
                'term_label' => $failedEntry->term_label ?: 'First Semester',
                'year_level' => $parsedYear > 0 ? $parsedYear : 1,
                'final_grade' => '5.00',
                'result_status' => PriorAcademicCredit::ResultFailed,
            ];
        }

        app(RecordPriorAcademicCredits::class)->appendCredits($profile, $priorItems, $actor);

        return $profile;
    }

    private function createNYearProgramProfile(int $years, int $earnedSubjects, int $totalSubjectsPerYear, User $actor): StudentProfile
    {
        $program = Program::factory()->create([
            'code' => "P{$years}YR",
            'duration_years' => $years,
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $entries = [];
        $seq = 1;
        for ($y = 1; $y <= $years; $y++) {
            for ($s = 1; $s <= $totalSubjectsPerYear; $s++) {
                $course = Course::factory()->create(['code' => "P{$years}-{$y}{$s}"]);
                $spec = CourseSpecification::factory()->for($course)->create(['credit_units' => 3, 'state' => CourseSpecification::StateActive]);
                $entries[] = CurriculumEntry::factory()->for($curriculum)->for($spec, 'courseSpecification')->create([
                    'year_level' => (string) $y,
                    'term_type' => Term::TypeFirstSemester,
                    'term_label' => 'First Semester',
                    'sequence' => $seq++,
                ]);
            }
        }

        $profile = app(OnboardExistingStudent::class)->execute([
            'first_name' => "Year{$years}",
            'last_name' => 'Student',
            'email' => strtolower("yr{$years}.{$earnedSubjects}.".uniqid().'@example.test'),
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $actor)['profile'];

        $priorItems = [];
        for ($i = 0; $i < $earnedSubjects; $i++) {
            $entry = $entries[$i];
            $priorItems[] = [
                'course_specification_id' => $entry->course_specification_id,
                'curriculum_entry_id' => $entry->id,
                'academic_year_label' => 'AY 2024-2025',
                'term_label' => 'First Semester',
                'year_level' => (int) $entry->year_level,
                'final_grade' => '2.00',
                'result_status' => PriorAcademicCredit::ResultPassed,
            ];
        }
        app(RecordPriorAcademicCredits::class)->appendCredits($profile, $priorItems, $actor);

        return $profile;
    }

    public function test_manage_prior_subjects_quick_credit_preserves_existing_deficiencies_reverts_lowered_range_and_supports_term_bulk_actions(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createTwoYearStream4Fixture();

        $student = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Preserved',
            'last_name' => 'Deficiency',
            'email' => 'preserved.deficiency@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        app(RecordPriorAcademicCredits::class)->appendCredits($student, [
            [
                'course_specification_id' => $fixture['y1s2']->course_specification_id,
                'curriculum_entry_id' => $fixture['y1s2']->id,
                'academic_year_label' => 'AY 2023-2024',
                'term_label' => 'Second Semester',
                'year_level' => 1,
                'final_grade' => '5.00',
                'result_status' => PriorAcademicCredit::ResultFailed,
            ],
        ], $registrar);

        $livewire = Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->mountAction('recordPriorSubjects')
            ->assertMountedActionModalSee('Search subject')
            ->assertMountedActionModalSee('Clear filters')
            ->assertMountedActionModalSee('Expand all')
            ->assertMountedActionModalSee('Collapse untouched')
            ->assertMountedActionModalSee('Mark term Passed')
            ->assertMountedActionModalSee('Clear term')
            ->assertMountedActionModalSee('Mark remaining Not Taken')
            ->assertSchemaStateSet([
                'filter_year' => 'all',
                'filter_status' => 'all',
                'entry_outcomes.e'.$fixture['y1s1']->id.'.status' => 'not_taken',
                'entry_outcomes.e'.$fixture['y1s1']->id.'.academic_year_label' => 'AY 2023-2024',
                'entry_outcomes.e'.$fixture['y1s1']->id.'.term_label' => 'First Semester',
                'entry_outcomes.e'.$fixture['y1s2']->id.'.status' => 'deficient',
                'entry_outcomes.e'.$fixture['y2s1']->id.'.academic_year_label' => 'AY 2024-2025',
            ]);

        // Quick-credit through Year 2 1st Sem must mark not_taken rows as passed WITHOUT overwriting existing deficient row.
        $livewire
            ->fillForm(['quick_credit_through' => '2|'.Term::TypeFirstSemester])
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y1s1']->id.'.status' => 'passed',
                'entry_outcomes.e'.$fixture['y1s2']->id.'.status' => 'deficient',
                'entry_outcomes.e'.$fixture['y2s1']->id.'.status' => 'passed',
            ]);

        // Lowering quick-credit through Year 1 1st Sem reverts uncommitted Year 2 quick-credit back to not_taken while keeping Year 1 2nd Sem deficient.
        $livewire
            ->fillForm(['quick_credit_through' => '1|'.Term::TypeFirstSemester])
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y1s1']->id.'.status' => 'passed',
                'entry_outcomes.e'.$fixture['y1s2']->id.'.status' => 'deficient',
                'entry_outcomes.e'.$fixture['y2s1']->id.'.status' => 'not_taken',
            ]);

        // Per-term "Mark term Passed" marks not_taken subjects in Year 2 1st Sem, "Clear term" clears Year 2 1st Sem,
        // and "Mark term Passed" on Year 1 2nd Sem preserves the deficient entry while marking any remaining rows passed.
        $livewire
            ->callAction(TestAction::make('markTermPassed_y2_t1')->schemaComponent('prior-term-y2_t1'))
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y2s1']->id.'.status' => 'passed',
            ])
            ->callAction(TestAction::make('clearTerm_y2_t1')->schemaComponent('prior-term-y2_t1'))
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y2s1']->id.'.status' => 'not_taken',
            ])
            ->callAction(TestAction::make('markTermPassed_y1_t2')->schemaComponent('prior-term-y1_t2'))
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y1s2']->id.'.status' => 'deficient',
            ])
            ->callAction(TestAction::make('markRemainingNotTaken')->schemaComponent('quick_credit_actions'))
            ->fillForm([
                'filter_search' => 'NONEXISTENT-FILTER-QUERY',
                'filter_year' => '2',
                'filter_status' => 'deficient',
            ])
            ->assertSchemaStateSet([
                'entry_outcomes.e'.$fixture['y1s1']->id.'.status' => 'passed',
                'entry_outcomes.e'.$fixture['y1s2']->id.'.status' => 'deficient',
                'entry_outcomes.e'.$fixture['y2s1']->id.'.status' => 'not_taken',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $student->id,
            'curriculum_entry_id' => $fixture['y1s1']->id,
            'result_status' => PriorAcademicCredit::ResultCredited,
            'final_grade' => 'CREDIT',
            'academic_year_label' => 'AY 2023-2024',
            'state' => PriorAcademicCredit::StateActive,
        ]);

        $this->assertDatabaseHas('prior_academic_credits', [
            'student_profile_id' => $student->id,
            'curriculum_entry_id' => $fixture['y1s2']->id,
            'result_status' => PriorAcademicCredit::ResultFailed,
            'final_grade' => '5.00',
            'academic_year_label' => 'AY 2023-2024',
            'state' => PriorAcademicCredit::StateActive,
        ]);
    }

    public function test_manage_prior_subjects_inline_numeric_passed_grade_feeds_gwa_while_blank_records_credit_and_derives_per_year_ay(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createTwoYearStream4Fixture();

        $student = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Numeric',
            'last_name' => 'Checklist',
            'email' => 'numeric.checklist@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingRegular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->callAction('recordPriorSubjects', [
                'is_external_transfer' => false,
                'entry_outcomes' => [
                    'e'.$fixture['y1s1']->id => [
                        'status' => 'passed',
                        'passed_grade' => '1.75',
                    ],
                    'e'.$fixture['y2s1']->id => [
                        'status' => 'passed',
                        'passed_grade' => '',
                    ],
                ],
            ])
            ->assertHasNoActionErrors();

        $y1Credit = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $student->id)
            ->where('curriculum_entry_id', $fixture['y1s1']->id)
            ->firstOrFail();

        $y2Credit = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $student->id)
            ->where('curriculum_entry_id', $fixture['y2s1']->id)
            ->firstOrFail();

        $this->assertSame(PriorAcademicCredit::ResultPassed, $y1Credit->result_status);
        $this->assertSame('1.75', $y1Credit->final_grade);
        $this->assertSame('AY 2023-2024', $y1Credit->academic_year_label);

        $this->assertSame(PriorAcademicCredit::ResultCredited, $y2Credit->result_status);
        $this->assertSame('CREDIT', $y2Credit->final_grade);
        $this->assertSame('AY 2024-2025', $y2Credit->academic_year_label);

        $gwa = app(CumulativeGwaProjection::class)->forStudent($student->fresh());
        $this->assertSame('1.75', number_format((float) $gwa['value'], 2, '.', ''));
        $this->assertSame(1, $gwa['included_attempts']);

        // Out-of-range numeric passing grade (e.g. 4.75) is rejected cleanly by validation.
        Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->callAction('recordPriorSubjects', [
                'is_external_transfer' => false,
                'entry_outcomes' => [
                    'e'.$fixture['y1s1']->id => [
                        'status' => 'passed',
                        'passed_grade' => '4.75',
                    ],
                ],
            ])
            ->assertHasActionErrors(['entry_outcomes.e'.$fixture['y1s1']->id.'.passed_grade']);
    }

    public function test_add_continuing_student_derives_per_year_ay_sorts_entries_chronologically_excludes_draft_and_prefills_live_exception_origin(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createTwoYearStream4Fixture(includeDraftAndReversedSequence: true);

        $page = Livewire::test(GradesAndCompletion::class, ['viewTab' => 'academic-progress'])
            ->mountAction('addExistingStudent')
            ->fillForm([
                'first_name' => 'Manual',
                'last_name' => 'Irregular',
                'email' => 'manual.irregular@example.test',
                'program_id' => $fixture['program']->id,
                'entry_academic_year_id' => $fixture['ayEarlier']->id,
                'curriculum_version_id' => $fixture['curriculum']->id,
                'academic_standing' => StudentProfile::StandingIrregular,
                'completed_through_term' => '2|'.Term::TypeFirstSemester,
            ]);

        // Assert Draft spec is excluded and Year 1 entries precede Year 2 entries chronologically in the live picker options.
        $pickerField = $page->instance()
            ->getSchema('mountedActionSchema0')
            ->getFlatFields(withHidden: true)['prior_curriculum_entry_ids'];
        $pickerOptions = $pickerField->getOptions();
        $optionKeys = array_keys($pickerOptions);
        $this->assertStringNotContainsString($fixture['draftCourse']->code, implode("\n", $pickerOptions));
        $posY1 = array_search($fixture['y1s1']->id, $optionKeys, true);
        $posY2 = array_search($fixture['y2s1']->id, $optionKeys, true);
        $this->assertNotFalse($posY1);
        $this->assertNotFalse($posY2);
        $this->assertLessThan($posY2, $posY1);

        // Selecting a Year 2 subject on prior_exceptions auto-populates Origin Year Level, controlled Origin Term, and AY 2024-2025.
        $page->fillForm([
            'prior_exceptions' => [
                'item-1' => [
                    'curriculum_entry_id' => $fixture['y2s1']->id,
                    'status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                ],
            ],
        ])->assertSchemaStateSet([
            'prior_exceptions.item-1.year_level' => 2,
            'prior_exceptions.item-1.term_label' => 'First Semester',
            'prior_exceptions.item-1.academic_year_label' => 'AY 2024-2025',
        ]);

        // Submitting persists Y1 credits under AY 2023-2024 and Y2 exception failure under AY 2024-2025.
        $page->callMountedAction()
            ->assertHasNoActionErrors();

        $profile = StudentProfile::query()->where('email', 'manual.irregular@example.test')->firstOrFail();

        $y1Credit = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $profile->id)
            ->where('curriculum_entry_id', $fixture['y1s1']->id)
            ->firstOrFail();
        $y2Failure = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $profile->id)
            ->where('curriculum_entry_id', $fixture['y2s1']->id)
            ->firstOrFail();

        $this->assertSame('AY 2023-2024', $y1Credit->academic_year_label);
        $this->assertSame(PriorAcademicCredit::ResultFailed, $y2Failure->result_status);
        $this->assertSame('AY 2024-2025', $y2Failure->academic_year_label);
        $this->assertSame('First Semester', $y2Failure->term_label);
        $this->assertSame(2, (int) $y2Failure->year_level);

        $review = app(IrregularStudentReasons::class)->forStudent($profile);
        $this->assertNotEmpty($review['failure_origins']);
        $this->assertSame('Failed in Year 2, First Semester (AY 2024-2025)', $review['failure_origins'][0]['label']);

        // Changing curriculum clears stale prior_exceptions rows cleanly.
        $otherCurriculum = CurriculumVersion::factory()->for($fixture['program'])->create(['state' => CurriculumVersion::StateSuperseded]);
        Livewire::test(GradesAndCompletion::class, ['viewTab' => 'academic-progress'])
            ->mountAction('addExistingStudent')
            ->fillForm([
                'program_id' => $fixture['program']->id,
                'entry_academic_year_id' => $fixture['ayEarlier']->id,
                'curriculum_version_id' => $fixture['curriculum']->id,
                'prior_exceptions' => [
                    'item-1' => [
                        'curriculum_entry_id' => $fixture['y2s1']->id,
                        'status' => PriorAcademicCredit::ResultFailed,
                        'final_grade' => '5.00',
                    ],
                ],
            ])
            ->fillForm(['curriculum_version_id' => $otherCurriculum->id])
            ->assertSchemaStateSet(['prior_exceptions' => []]);
    }

    public function test_grades_and_completion_standing_queue_filter_triages_irregular_missing_origin_missing_history_and_review(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createTwoYearStream4Fixture();

        $regularComplete = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Alpha',
            'last_name' => 'RegularComplete',
            'email' => 'alpha.reg@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingRegular,
            'completed_through_year_level' => 1,
            'completed_through_term_type' => Term::TypeFirstSemester,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $irregularMissingOrigin = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Bravo',
            'last_name' => 'IrregularNoOrigin',
            'email' => 'bravo.noorigin@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'completed_through_year_level' => 1,
            'completed_through_term_type' => Term::TypeFirstSemester,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $needsReviewUser = User::factory()->create([
            'first_name' => 'Echo',
            'last_name' => 'NeedsReview',
            'email' => 'echo.needsreview@example.test',
            'status' => User::StatusActive,
        ]);
        $needsReviewStudent = StudentProfile::factory()->for($needsReviewUser)->create([
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingRegular,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        app(RecordPriorAcademicCredits::class)->appendCredits($needsReviewStudent, [
            [
                'course_specification_id' => $fixture['y1s1']->course_specification_id,
                'curriculum_entry_id' => $fixture['y1s1']->id,
                'academic_year_label' => 'AY 2023-2024',
                'term_label' => 'First Semester',
                'year_level' => 1,
                'final_grade' => '2.00',
                'result_status' => PriorAcademicCredit::ResultPassed,
            ],
            [
                'course_specification_id' => $fixture['y1s2']->course_specification_id,
                'curriculum_entry_id' => $fixture['y1s2']->id,
                'academic_year_label' => 'AY 2023-2024',
                'term_label' => 'Second Semester',
                'year_level' => 1,
                'final_grade' => '5.00',
                'result_status' => PriorAcademicCredit::ResultFailed,
            ],
        ], $registrar);

        $missingPriorHistory = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Delta',
            'last_name' => 'MissingHistory',
            'email' => 'delta.missinghistory@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingRegular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        $table = Livewire::test(GradesAndCompletion::class, ['viewTab' => 'academic-progress'])
            ->assertCanSeeTableRecords([$regularComplete, $irregularMissingOrigin, $needsReviewStudent, $missingPriorHistory])
            ->assertSee('Missing failure origin')
            ->assertSee('Missing prior history')
            ->assertSee('Needs Irregular review');

        $table->filterTable('standing_queue', 'irregular_all')
            ->assertCanSeeTableRecords([$irregularMissingOrigin, $needsReviewStudent, $missingPriorHistory])
            ->assertCanNotSeeTableRecords([$regularComplete]);

        $table->filterTable('standing_queue', 'irregular_missing_origin')
            ->assertCanSeeTableRecords([$irregularMissingOrigin])
            ->assertCanNotSeeTableRecords([$regularComplete, $needsReviewStudent, $missingPriorHistory]);

        $table->filterTable('standing_queue', 'missing_prior_history')
            ->assertCanSeeTableRecords([$missingPriorHistory])
            ->assertCanNotSeeTableRecords([$regularComplete, $irregularMissingOrigin, $needsReviewStudent]);

        $table->filterTable('standing_queue', 'needs_irregular_review')
            ->assertCanSeeTableRecords([$needsReviewStudent])
            ->assertCanNotSeeTableRecords([$regularComplete, $irregularMissingOrigin, $missingPriorHistory]);
    }

    public function test_view_student_profile_surfaces_guided_manage_prior_and_missing_irregular_origin_ctas(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $fixture = $this->createTwoYearStream4Fixture();

        $student = app(OnboardExistingStudent::class)->execute([
            'first_name' => 'Guided',
            'last_name' => 'OriginCta',
            'email' => 'guided.origincta@example.test',
            'program_id' => $fixture['program']->id,
            'curriculum_version_id' => $fixture['curriculum']->id,
            'entry_academic_year_id' => $fixture['ayEarlier']->id,
            'academic_standing' => StudentProfile::StandingIrregular,
            'send_activation_email' => false,
        ], $registrar)['profile'];

        // Initial 0-credit state shows Prior academic record needed + Manage prior subjects button + missing-origin guidance.
        Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->assertSee('Prior academic record not yet recorded')
            ->assertSee('Manage prior subjects')
            ->assertSee('Record irregular origin (Failed / INC / DRP)')
            ->call('selectRecordTab', 'academic')
            ->assertSee('Prior academic record not yet recorded')
            ->assertSee('Record irregular origin (Failed / INC / DRP)');

        // Once CREDITs exist without any failure origin, the dedicated Irregular failure origin needed warning banner takes over.
        app(RecordPriorAcademicCredits::class)->applyCompletedThroughTerm(
            profile: $student,
            yearLevel: 1,
            termType: Term::TypeFirstSemester,
            actor: $registrar,
        );

        $livewire = Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->assertDontSee('Prior academic record not yet recorded')
            ->assertSee('Irregular failure origin needed')
            ->assertSee('Record irregular origin (Failed / INC / DRP)');

        $livewire->call('selectRecordTab', 'academic')
            ->assertSee('Irregular failure origin needed')
            ->assertSee('Record irregular origin (Failed / INC / DRP)');

        // Recording a 5.00 failure origin clears the missing-origin CTA and displays the derived failure origin chip.
        $livewire->callAction('recordPriorSubjects', [
            'entry_outcomes' => [
                'e'.$fixture['y1s1']->id => ['status' => 'passed', 'passed_grade' => ''],
                'e'.$fixture['y1s2']->id => [
                    'status' => 'deficient',
                    'result_status' => PriorAcademicCredit::ResultFailed,
                    'final_grade' => '5.00',
                    'year_level' => 1,
                    'term_label' => 'Second Semester',
                    'academic_year_label' => 'AY 2023-2024',
                ],
            ],
        ])->assertHasNoActionErrors();

        Livewire::test(ViewStudentProfile::class, ['record' => $student->getRouteKey()])
            ->assertDontSee('Irregular failure origin needed')
            ->assertDontSee('Record irregular origin (Failed / INC / DRP)')
            ->assertSee('Failed in Year 1, Second Semester (AY 2023-2024)');
    }

    /**
     * @return array{
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     ayEarlier: AcademicYear,
     *     ayActive: AcademicYear,
     *     activeTerm: Term,
     *     y1s1Course: Course,
     *     y2s1Course: Course,
     *     draftCourse: Course,
     *     y1s1: CurriculumEntry,
     *     y1s2: CurriculumEntry,
     *     y2s1: CurriculumEntry
     * }
     */
    private function createTwoYearStream4Fixture(bool $includeDraftAndReversedSequence = false): array
    {
        $suffix = strtoupper(substr(uniqid(), -5));
        $program = Program::factory()->create([
            'code' => 'BSIT'.$suffix,
            'duration_years' => 4,
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'state' => CurriculumVersion::StateActive,
        ]);

        $ayEarlier = AcademicYear::query()->firstOrCreate(
            ['label' => 'AY 2023-2024'],
            [
                'starts_on' => '2023-08-01',
                'ends_on' => '2024-05-31',
                'state' => AcademicYear::StateClosed,
            ],
        );
        $ayActive = AcademicYear::query()->firstOrCreate(
            ['label' => 'AY 2024-2025'],
            [
                'starts_on' => '2024-08-01',
                'ends_on' => '2025-05-31',
                'state' => AcademicYear::StateActive,
            ],
        );
        $activeTerm = Term::factory()->for($ayActive)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'state' => Term::StateActive,
        ]);

        $y1s1Course = Course::factory()->create(['code' => 'IT101-'.$suffix]);
        $y1s1Spec = CourseSpecification::factory()->for($y1s1Course)->create([
            'title' => 'Intro to Computing',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);

        $y1s2Course = Course::factory()->create(['code' => 'IT102-'.$suffix]);
        $y1s2Spec = CourseSpecification::factory()->for($y1s2Course)->create([
            'title' => 'Programming 2',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);

        $y2s1Course = Course::factory()->create(['code' => 'IT201-'.$suffix]);
        $y2s1Spec = CourseSpecification::factory()->for($y2s1Course)->create([
            'title' => 'Data Structures',
            'credit_units' => 3,
            'state' => CourseSpecification::StateActive,
        ]);

        // Deliberately insert Year 2 before Year 1 if testing chronological sorting in onboarding pickers.
        if ($includeDraftAndReversedSequence) {
            $y2s1 = CurriculumEntry::factory()->for($curriculum)->for($y2s1Spec, 'courseSpecification')->create([
                'year_level' => '2',
                'term_type' => Term::TypeFirstSemester,
                'term_label' => 'First Semester',
                'sequence' => 1,
            ]);
            $y1s1 = CurriculumEntry::factory()->for($curriculum)->for($y1s1Spec, 'courseSpecification')->create([
                'year_level' => '1',
                'term_type' => Term::TypeFirstSemester,
                'term_label' => 'First Semester',
                'sequence' => 2,
            ]);
            $y1s2 = CurriculumEntry::factory()->for($curriculum)->for($y1s2Spec, 'courseSpecification')->create([
                'year_level' => '1',
                'term_type' => Term::TypeSecondSemester,
                'term_label' => 'Second Semester',
                'sequence' => 3,
            ]);
        } else {
            $y1s1 = CurriculumEntry::factory()->for($curriculum)->for($y1s1Spec, 'courseSpecification')->create([
                'year_level' => '1',
                'term_type' => Term::TypeFirstSemester,
                'term_label' => 'First Semester',
                'sequence' => 1,
            ]);
            $y1s2 = CurriculumEntry::factory()->for($curriculum)->for($y1s2Spec, 'courseSpecification')->create([
                'year_level' => '1',
                'term_type' => Term::TypeSecondSemester,
                'term_label' => 'Second Semester',
                'sequence' => 2,
            ]);
            $y2s1 = CurriculumEntry::factory()->for($curriculum)->for($y2s1Spec, 'courseSpecification')->create([
                'year_level' => '2',
                'term_type' => Term::TypeFirstSemester,
                'term_label' => 'First Semester',
                'sequence' => 3,
            ]);
        }

        $draftCourse = Course::factory()->create(['code' => 'DRF999-'.$suffix]);
        $draftSpec = CourseSpecification::factory()->for($draftCourse)->create([
            'title' => 'Hidden Draft Subject',
            'credit_units' => 3,
            'state' => CourseSpecification::StateDraft,
        ]);
        CurriculumEntry::factory()->for($curriculum)->for($draftSpec, 'courseSpecification')->create([
            'year_level' => '1',
            'term_type' => Term::TypeFirstSemester,
            'term_label' => 'First Semester',
            'sequence' => 99,
        ]);

        return [
            'program' => $program,
            'curriculum' => $curriculum,
            'ayEarlier' => $ayEarlier,
            'ayActive' => $ayActive,
            'activeTerm' => $activeTerm,
            'y1s1Course' => $y1s1Course,
            'y2s1Course' => $y2s1Course,
            'draftCourse' => $draftCourse,
            'y1s1' => $y1s1,
            'y1s2' => $y1s2,
            'y2s1' => $y2s1,
        ];
    }

    private function staff(string $roleName): User
    {
        Role::findOrCreate('student', 'web');
        $role = Role::findOrCreate($roleName, 'web');
        if ($roleName === User::StaffRoleRegistrar) {
            $role->syncPermissions([
                Permission::findOrCreate('manage-schedules', 'web'),
                Permission::findOrCreate('approve-documents', 'web'),
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $this->actingAs($user)->withSession([WorkspaceContextResolver::SessionKey => $roleName]);

        return $user;
    }
}
