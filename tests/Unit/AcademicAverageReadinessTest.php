<?php

namespace Tests\Unit;

use App\Actions\Academics\AcademicAverageReadiness;
use App\Models\CourseSpecification;
use PHPUnit\Framework\TestCase;

final class AcademicAverageReadinessTest extends TestCase
{
    public function test_tesda_competency_is_included_in_gwa_and_non_credit_is_excluded(): void
    {
        $this->assertFalse(CourseSpecification::isExcludedFromGwa(CourseSpecification::AcademicClassificationTesdaCompetency));
        $this->assertTrue(CourseSpecification::isExcludedFromGwa(CourseSpecification::AcademicClassificationNonCredit));

        $averageReadiness = new AcademicAverageReadiness;

        $results = collect([
            [
                'outcome_complete' => true,
                'event' => (object) ['id' => 1],
                'course_specification' => new CourseSpecification([
                    'academic_classification' => CourseSpecification::AcademicClassificationTesdaCompetency,
                ]),
                'result' => '1.50',
                'units' => '3.00',
                'is_external_transfer' => false,
                'inc_settled' => false,
            ],
            [
                'outcome_complete' => true,
                'event' => (object) ['id' => 2],
                'course_specification' => new CourseSpecification([
                    'academic_classification' => CourseSpecification::AcademicClassificationNonCredit,
                ]),
                'result' => '3.00',
                'units' => '3.00',
                'is_external_transfer' => false,
                'inc_settled' => false,
            ],
        ]);

        $this->assertSame(AcademicAverageReadiness::Available, $averageReadiness->forResults($results));
        $this->assertCount(1, $averageReadiness->includedResults($results));
        $this->assertSame('1.50', $averageReadiness->average($results));
    }

    public function test_failed_grade_is_excluded_from_gpa_and_gwa_computation(): void
    {
        $averageReadiness = new AcademicAverageReadiness;
        $ordinary = new CourseSpecification([
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
        ]);

        $makeRow = static fn (string $grade, string $units, int $id): array => [
            'outcome_complete' => true,
            'event' => (object) ['id' => $id],
            'course_specification' => $ordinary,
            'result' => $grade,
            'units' => $units,
            'is_external_transfer' => false,
            'inc_settled' => false,
        ];

        $results = collect([
            $makeRow('1.00', '3.00', 1),
            $makeRow('1.00', '3.00', 2),
            $makeRow('1.25', '3.00', 3),
            $makeRow('1.50', '3.00', 4),
            $makeRow('1.25', '3.00', 5),
            $makeRow('1.00', '3.00', 6),
            $makeRow('1.00', '3.00', 7),
            $makeRow('5.00', '2.00', 8),
        ]);

        $this->assertSame(AcademicAverageReadiness::Available, $averageReadiness->forResults($results));
        $this->assertCount(7, $averageReadiness->includedResults($results));
        $this->assertSame('1.14', $averageReadiness->average($results));
    }

    public function test_term_with_only_failed_grades_is_not_applicable_for_gpa(): void
    {
        $averageReadiness = new AcademicAverageReadiness;
        $ordinary = new CourseSpecification([
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
        ]);

        $results = collect([
            [
                'outcome_complete' => true,
                'event' => (object) ['id' => 1],
                'course_specification' => $ordinary,
                'result' => '5.00',
                'units' => '3.00',
                'is_external_transfer' => false,
                'inc_settled' => false,
            ],
        ]);

        $this->assertSame(AcademicAverageReadiness::NotApplicable, $averageReadiness->forResults($results));
        $this->assertCount(0, $averageReadiness->includedResults($results));
        $this->assertNull($averageReadiness->average($results));
    }
}
