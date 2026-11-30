<?php

namespace Tests\Feature\Finance;

use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\CreateAssessmentFromPublishedFeePlan;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Finance\PublishFeePlan;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PerUnitFeePlanAndAssessmentMathTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertStringStartsWith('test_tala_db', DB::connection()->getDatabaseName());

        Mail::fake();

        foreach ([User::StaffRoleAccounting, User::StaffRoleRegistrar, 'student'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    #[Test]
    public function per_unit_fee_plan_computes_distinct_year_level_breakdowns_and_materializes_unit_based_assessments_with_exact_obligation_totals(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        $fixture = $this->multiYearCurriculumFixture(
            yearOneUnits: [3, 3, 3, 3, 3, 3, 3, 2], // 23 units
            yearTwoUnits: [3, 3, 3, 3, 3, 3, 2, 2], // 22 units
        );

        $plan = app(CreateFeePlanDraft::class)->execute(
            $fixture['program'],
            $fixture['term'],
            [
                [
                    'code' => 'TUITION',
                    'label' => 'Tuition Fee',
                    'category' => 'Tuition',
                    'calculation_type' => FeePlanCharge::CalculationPerUnit,
                    'amount' => '100.00',
                ],
                [
                    'code' => 'MISC',
                    'label' => 'Miscellaneous Fee',
                    'category' => 'Miscellaneous',
                    'calculation_type' => FeePlanCharge::CalculationFixed,
                    'amount' => '500.00',
                ],
            ],
            $accounting,
            [
                [
                    'code' => 'DOWNPAYMENT',
                    'label' => 'Enrollment downpayment',
                    'purpose' => 'Enrollment',
                    'allocation_mode' => FeePlanObligation::AllocationFixed,
                    'amount' => '1000.00',
                    'due_at' => now()->addDays(7)->toDateTimeString(),
                    'required_for_enrollment' => true,
                ],
                [
                    'code' => 'BALANCE',
                    'label' => 'Remaining balance',
                    'purpose' => 'TermPayment',
                    'allocation_mode' => FeePlanObligation::AllocationBalance,
                    'due_at' => now()->addDays(45)->toDateTimeString(),
                    'required_for_enrollment' => false,
                ],
            ],
        );

        $plan = app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'PER-UNIT-PLAN-2026',
            CarbonImmutable::now(),
        );

        $breakdowns = app(FeePlanCalculator::class)->yearLevelBreakdowns(
            $fixture['program']->id,
            $fixture['term']->id,
            $plan->charges,
            $plan->obligations,
        );

        $this->assertCount(2, $breakdowns);
        $this->assertSame(1, $breakdowns[0]['year_level']);
        $this->assertSame(23.0, $breakdowns[0]['units']);
        $this->assertSame(230000, $breakdowns[0]['per_unit_cents']);
        $this->assertSame(50000, $breakdowns[0]['fixed_cents']);
        $this->assertSame(280000, $breakdowns[0]['total_cents']);
        $this->assertSame(['1000.00', '1800.00'], array_column($breakdowns[0]['obligations'], 'amount'));

        $this->assertSame(2, $breakdowns[1]['year_level']);
        $this->assertSame(22.0, $breakdowns[1]['units']);
        $this->assertSame(220000, $breakdowns[1]['per_unit_cents']);
        $this->assertSame(50000, $breakdowns[1]['fixed_cents']);
        $this->assertSame(270000, $breakdowns[1]['total_cents']);
        $this->assertSame(['1000.00', '1700.00'], array_column($breakdowns[1]['obligations'], 'amount'));

        $yearOneEnrollment = $this->placedEnrollment(
            $fixture['program'],
            $fixture['curriculum'],
            $fixture['term'],
            $fixture['year_one_section_ids'],
            $registrar,
        );
        $yearTwoEnrollment = $this->placedEnrollment(
            $fixture['program'],
            $fixture['curriculum'],
            $fixture['term'],
            $fixture['year_two_section_ids'],
            $registrar,
        );

        $yearOneAssessment = app(CreateAssessmentFromPublishedFeePlan::class)->execute($yearOneEnrollment, $accounting);
        $yearTwoAssessment = app(CreateAssessmentFromPublishedFeePlan::class)->execute($yearTwoEnrollment, $accounting);

        $this->assertSame('2800.00', $yearOneAssessment->total);
        $yearOneTuition = $yearOneAssessment->lines->firstWhere('source_line_key', 'TUITION');
        $yearOneMisc = $yearOneAssessment->lines->firstWhere('source_line_key', 'MISC');
        $this->assertNotNull($yearOneTuition);
        $this->assertNotNull($yearOneMisc);
        $this->assertSame('per_unit', $yearOneTuition->line_type);
        $this->assertSame('23.0000', $yearOneTuition->quantity);
        $this->assertSame('100.00', $yearOneTuition->rate);
        $this->assertSame('2300.00', $yearOneTuition->amount);
        $this->assertSame('fixed', $yearOneMisc->line_type);
        $this->assertSame('500.00', $yearOneMisc->amount);
        $this->assertSame(['1000.00', '1800.00'], $yearOneAssessment->obligations->pluck('amount')->all());
        $this->assertSame(
            $yearOneAssessment->total,
            number_format((float) $yearOneAssessment->obligations->sum('amount'), 2, '.', ''),
        );

        $this->assertSame('2700.00', $yearTwoAssessment->total);
        $yearTwoTuition = $yearTwoAssessment->lines->firstWhere('source_line_key', 'TUITION');
        $yearTwoMisc = $yearTwoAssessment->lines->firstWhere('source_line_key', 'MISC');
        $this->assertNotNull($yearTwoTuition);
        $this->assertNotNull($yearTwoMisc);
        $this->assertSame('per_unit', $yearTwoTuition->line_type);
        $this->assertSame('22.0000', $yearTwoTuition->quantity);
        $this->assertSame('100.00', $yearTwoTuition->rate);
        $this->assertSame('2200.00', $yearTwoTuition->amount);
        $this->assertSame('fixed', $yearTwoMisc->line_type);
        $this->assertSame('500.00', $yearTwoMisc->amount);
        $this->assertSame(['1000.00', '1700.00'], $yearTwoAssessment->obligations->pluck('amount')->all());
        $this->assertSame(
            $yearTwoAssessment->total,
            number_format((float) $yearTwoAssessment->obligations->sum('amount'), 2, '.', ''),
        );
    }

    #[Test]
    public function publishing_per_unit_fee_plan_with_percentage_split_retries_waiting_regular_case_with_exact_assessment(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $fixture = $this->multiYearCurriculumFixture(
            yearOneUnits: [3, 3, 3], // 9 units
            yearTwoUnits: [3, 3],
        );

        $studentProfile = StudentProfile::factory()
            ->for($fixture['program'])
            ->for($fixture['curriculum'], 'curriculumVersion')
            ->create();
        $studentProfile->user->update(['status' => User::StatusActive]);
        $studentProfile->user->assignRole('student');

        // Start a regular continuing-student case BEFORE publishing the Fee Plan so it waits on the Fee Plan.
        $waitingCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $studentProfile,
            $fixture['term'],
            $studentProfile->user,
        );

        $retryService = app(RetryStandardRegistrationPreparation::class);
        $this->assertTrue($retryService->waitingForFeePlan($waitingCase->fresh()));

        $plan = app(CreateFeePlanDraft::class)->execute(
            $fixture['program'],
            $fixture['term'],
            [
                [
                    'code' => 'TUITION',
                    'label' => 'Tuition Fee',
                    'category' => 'Tuition',
                    'calculation_type' => FeePlanCharge::CalculationPerUnit,
                    'amount' => '100.00',
                ],
                [
                    'code' => 'MISC',
                    'label' => 'Miscellaneous Fee',
                    'category' => 'Miscellaneous',
                    'calculation_type' => FeePlanCharge::CalculationFixed,
                    'amount' => '500.00',
                ],
            ],
            $accounting,
            [
                [
                    'code' => 'PRELIM',
                    'label' => 'Enrollment installment (40%)',
                    'purpose' => 'Enrollment',
                    'allocation_mode' => FeePlanObligation::AllocationPercentage,
                    'percentage' => '40.00',
                    'due_at' => now()->addDays(7)->toDateTimeString(),
                    'required_for_enrollment' => true,
                ],
                [
                    'code' => 'FINALS',
                    'label' => 'Final installment (60%)',
                    'purpose' => 'TermPayment',
                    'allocation_mode' => FeePlanObligation::AllocationPercentage,
                    'percentage' => '60.00',
                    'due_at' => now()->addDays(45)->toDateTimeString(),
                    'required_for_enrollment' => false,
                ],
            ],
        );

        $published = app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'PER-UNIT-PCT-2026',
            CarbonImmutable::now(),
        );

        // Execute the #117 retry directly inside the DatabaseTransactions test envelope if afterCommit has not flushed yet.
        if ($retryService->isWaiting($waitingCase->fresh())) {
            $summary = $retryService->retryForFeePlan($published);
            $this->assertSame(1, $summary['prepared']);
            $this->assertSame(0, $summary['waiting']);
        }

        $waitingCase->refresh()->load('termAccount.assessments.lines', 'termAccount.assessments.obligations');
        $assessment = $waitingCase->termAccount?->assessments->firstWhere('state', Assessment::StateActive);
        $this->assertInstanceOf(Assessment::class, $assessment);

        // 9 units * PHP 100 + PHP 500 = PHP 1,400.00 -> 40% = 560.00, 60% = 840.00.
        $this->assertSame('1400.00', $assessment->total);
        $tuitionLine = $assessment->lines->firstWhere('source_line_key', 'TUITION');
        $this->assertNotNull($tuitionLine);
        $this->assertSame('per_unit', $tuitionLine->line_type);
        $this->assertSame('9.0000', $tuitionLine->quantity);
        $this->assertSame('100.00', $tuitionLine->rate);
        $this->assertSame('900.00', $tuitionLine->amount);
        $this->assertSame(['560.00', '840.00'], $assessment->obligations->sortBy('sequence')->pluck('amount')->values()->all());
        $this->assertSame(
            $assessment->total,
            number_format((float) $assessment->obligations->sum('amount'), 2, '.', ''),
        );
    }

    #[Test]
    public function legacy_fixed_only_fee_plan_continues_to_materialize_identical_charges_and_obligations(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        $fixture = $this->multiYearCurriculumFixture(
            yearOneUnits: [3, 3],
            yearTwoUnits: [3],
        );

        $plan = app(CreateFeePlanDraft::class)->execute(
            $fixture['program'],
            $fixture['term'],
            [
                ['code' => 'TUITION', 'label' => 'Flat Tuition Package', 'amount' => '5000.00'],
                ['code' => 'MISC', 'label' => 'Miscellaneous Fee', 'amount' => '800.00'],
            ],
            $accounting,
            [
                [
                    'code' => 'ENROLLMENT',
                    'label' => 'Enrollment downpayment',
                    'purpose' => 'Enrollment',
                    'amount' => '1800.00',
                    'due_at' => now()->addDays(5)->toDateTimeString(),
                    'required_for_enrollment' => true,
                ],
                [
                    'code' => 'FINAL',
                    'label' => 'Final payment',
                    'purpose' => 'TermPayment',
                    'amount' => '4000.00',
                    'due_at' => now()->addDays(40)->toDateTimeString(),
                    'required_for_enrollment' => false,
                ],
            ],
        );

        $published = app(PublishFeePlan::class)->execute(
            $plan,
            $accounting,
            'LEGACY-FIXED-2026',
            CarbonImmutable::now(),
        );

        $this->assertFalse($published->hasPerUnitCharges());
        $this->assertFalse($published->usesVariableSchedule());

        $enrollment = $this->placedEnrollment(
            $fixture['program'],
            $fixture['curriculum'],
            $fixture['term'],
            $fixture['year_one_section_ids'],
            $registrar,
        );

        $assessment = app(CreateAssessmentFromPublishedFeePlan::class)->execute($enrollment, $accounting);

        $this->assertSame('5800.00', $assessment->total);
        $this->assertSame(['fixed', 'fixed'], $assessment->lines->pluck('line_type')->all());
        $this->assertSame(['1.0000', '1.0000'], $assessment->lines->pluck('quantity')->all());
        $this->assertSame('5000.00', $assessment->lines->firstWhere('source_line_key', 'TUITION')?->amount);
        $this->assertSame('800.00', $assessment->lines->firstWhere('source_line_key', 'MISC')?->amount);
        $this->assertSame(['1800.00', '4000.00'], $assessment->obligations->sortBy('sequence')->pluck('amount')->values()->all());
        $this->assertSame(
            $assessment->total,
            number_format((float) $assessment->obligations->sum('amount'), 2, '.', ''),
        );
    }

    /**
     * @param  list<int>  $yearOneUnits
     * @param  list<int>  $yearTwoUnits
     * @return array{
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     term: Term,
     *     year_one_section_ids: list<int>,
     *     year_two_section_ids: list<int>
     * }
     */
    private function multiYearCurriculumFixture(array $yearOneUnits, array $yearTwoUnits): array
    {
        $academicYear = AcademicYear::factory()->create([
            'label' => 'AY 2026-2027',
            'starts_on' => '2026-08-01',
            'ends_on' => '2027-05-31',
        ]);
        $term = Term::factory()->for($academicYear)->create([
            'label' => 'First Semester',
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'starts_on' => '2026-08-15',
            'ends_on' => '2026-12-15',
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeeks(2)->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        $program = Program::factory()->create([
            'duration_years' => 2,
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'state' => CurriculumVersion::StateActive,
        ]);

        $timetable = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);

        $yearOneSectionIds = $this->createScheduledSectionsForYear(
            $curriculum,
            $term,
            $timetable,
            '1st Year',
            $yearOneUnits,
            slotOffset: 0,
        );
        $yearTwoSectionIds = $this->createScheduledSectionsForYear(
            $curriculum,
            $term,
            $timetable,
            '2nd Year',
            $yearTwoUnits,
            slotOffset: 10,
        );

        return [
            'program' => $program,
            'curriculum' => $curriculum,
            'term' => $term,
            'year_one_section_ids' => $yearOneSectionIds,
            'year_two_section_ids' => $yearTwoSectionIds,
        ];
    }

    /**
     * @param  list<int>  $unitList
     * @return list<int>
     */
    private function createScheduledSectionsForYear(
        CurriculumVersion $curriculum,
        Term $term,
        PublishedTimetableVersion $timetable,
        string $yearLevel,
        array $unitList,
        int $slotOffset,
    ): array {
        $sectionIds = [];

        foreach ($unitList as $index => $units) {
            $course = CourseSpecification::factory()->create([
                'credit_units' => $units,
            ]);
            $entry = CurriculumEntry::factory()
                ->for($curriculum)
                ->for($course)
                ->create([
                    'year_level' => $yearLevel,
                    'term_type' => $term->type,
                ]);
            $offering = TermOffering::factory()
                ->for($term)
                ->for($entry)
                ->create(['state' => TermOffering::StateScheduled]);
            $section = Section::factory()
                ->for($offering, 'termOffering')
                ->create([
                    'state' => Section::StateOpen,
                    'capacity' => 40,
                ]);

            $slot = $slotOffset + $index;
            $day = ($slot % 6) + 1;
            $startHour = 8 + intdiv($slot, 6);

            PublishedTimetableMeeting::factory()
                ->for($timetable, 'timetableVersion')
                ->create([
                    'section_id' => $section->id,
                    'day_of_week' => $day,
                    'starts_at' => sprintf('%02d:00:00', $startHour),
                    'ends_at' => sprintf('%02d:50:00', $startHour),
                ]);

            $sectionIds[] = $section->id;
        }

        return $sectionIds;
    }

    /**
     * @param  list<int>  $sectionIds
     */
    private function placedEnrollment(
        Program $program,
        CurriculumVersion $curriculum,
        Term $term,
        array $sectionIds,
        User $registrar,
    ): Enrollment {
        $studentProfile = StudentProfile::factory()
            ->for($program)
            ->for($curriculum, 'curriculumVersion')
            ->create();
        $studentProfile->user->update(['status' => User::StatusActive]);
        $studentProfile->user->assignRole('student');

        $enrollment = Enrollment::factory()
            ->for($studentProfile)
            ->for($term)
            ->create([
                'credential_user_id' => $studentProfile->user_id,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'selection_basis' => Enrollment::SelectionStandardCurriculum,
                'started_by' => $registrar->id,
            ]);

        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $enrollment,
            $registrar,
            $sectionIds,
            (int) $enrollment->lock_version,
        );
        app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);

        return $enrollment->fresh();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }
}
