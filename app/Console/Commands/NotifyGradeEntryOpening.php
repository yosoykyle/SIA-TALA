<?php

namespace App\Console\Commands;

use App\Actions\Academics\AcademicRecordNotificationService;
use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Grades\FacultyGradeNotifications;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\Term;
use App\Models\TermCalendarWindow;
use App\Models\User;
use Illuminate\Console\Command;

class NotifyGradeEntryOpening extends Command
{
    protected $signature = 'grades:notify-grade-entry-open';

    protected $description = 'Tell designated faculty once per term when the Grade Entry window is open.';

    /**
     * Idempotent: each faculty member gets one bell notification per term, and each
     * class at most one "needs final grades" email (deduplicated per class and term).
     */
    public function handle(
        CalendarPhaseGateService $calendar,
        FacultyGradeNotifications $facultyNotifications,
        AcademicRecordNotificationService $emails,
    ): int {
        $notified = 0;

        Term::query()->where('state', '!=', Term::StateClosed)->orderBy('id')->each(function (Term $term) use ($calendar, $facultyNotifications, $emails, &$notified): void {
            $window = $calendar->configuredWindow((int) $term->id, TermCalendarWindow::TypeGradeEntry);

            if (! $window instanceof TermCalendarWindow) {
                return;
            }

            $bounds = $calendar->windowBounds($window);

            if (! now()->betweenIncluded($bounds['opens_at'], $bounds['closes_at'])) {
                return;
            }

            $rosters = GradeRoster::query()
                ->whereHas('termOffering', fn ($offering) => $offering->where('term_id', $term->id))
                ->whereIn('state', [GradeRoster::StateDraft, GradeRoster::StateReturned])
                ->whereHas('rows', fn ($rows) => $rows->where('is_current_membership', true))
                ->whereHas('teachingAssignment', fn ($assignment) => $assignment
                    ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
                    ->where('state', ClassOfferingTeachingAssignment::StateActive))
                ->with(['teachingAssignment', 'termOffering'])
                ->get();

            foreach ($rosters->groupBy(fn (GradeRoster $roster): int => (int) $roster->teachingAssignment->faculty_user_id) as $facultyId => $facultyRosters) {
                $faculty = User::query()->find($facultyId);

                if (! $faculty instanceof User) {
                    continue;
                }

                if ($facultyNotifications->gradeEntryOpened($faculty, $term, $bounds['closes_at'])) {
                    $notified++;
                }

                foreach ($facultyRosters as $roster) {
                    $emails->recordSubmissionRequiredAfterCommit($roster);
                }
            }
        });

        $this->info("Notified {$notified} faculty member(s) that grade entry is open.");

        return self::SUCCESS;
    }
}
