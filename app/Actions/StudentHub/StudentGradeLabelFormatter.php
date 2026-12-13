<?php

namespace App\Actions\StudentHub;

use App\Actions\Academics\GradeOutcomePresenter;

class StudentGradeLabelFormatter
{
    public function displayGrade(?string $code, ?string $category): ?string
    {
        return GradeOutcomePresenter::displayGradeLabel($code, $category);
    }
}
