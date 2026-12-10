<?php

namespace App\Console\Commands;

use App\Actions\Grades\LapseOverdueIncompleteGrades;
use Illuminate\Console\Command;

class LapseOverdueIncGradesCommand extends Command
{
    protected $signature = 'grades:lapse-overdue-inc';

    protected $description = 'Automatically lapse overdue Incomplete (INC) grades to 5.00 (Failed) after their grace period expires.';

    public function handle(LapseOverdueIncompleteGrades $lapser): int
    {
        $count = $lapser->lapseAll();
        $this->info("Lapsed {$count} overdue INC grade(s) to 5.00 (Failed).");

        return self::SUCCESS;
    }
}
