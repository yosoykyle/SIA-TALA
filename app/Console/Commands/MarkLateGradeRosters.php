<?php

namespace App\Console\Commands;

use App\Actions\Academics\AcademicRecordNotificationService;
use App\Actions\Grades\FacultyGradeNotifications;
use App\Actions\Grades\GradeWindowService;
use App\Models\GradeRoster;
use App\Models\Term;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MarkLateGradeRosters extends Command
{
    protected $signature = 'grades:mark-late-rosters';

    protected $description = 'Mark draft or returned grade rosters late after the finalization window closes.';

    /**
     * A returned class keeps its returned rows' marks when it becomes late, so only
     * those results stay editable and it still reads as "Changes requested".
     */
    public function handle(
        GradeWindowService $windows,
        FacultyGradeNotifications $facultyNotifications,
        AcademicRecordNotificationService $emails,
    ): int {
        $count = 0;

        GradeRoster::query()
            ->with(['termOffering.term', 'teachingAssignment'])
            ->whereIn('state', [GradeRoster::StateDraft, GradeRoster::StateReturned])
            ->chunkById(100, function ($rosters) use ($windows, $facultyNotifications, $emails, &$count): void {
                foreach ($rosters as $roster) {
                    if (! $windows->finalizationClosed($roster)) {
                        continue;
                    }

                    $late = DB::transaction(function () use ($roster, $windows): ?GradeRoster {
                        $locked = GradeRoster::query()
                            ->with(['termOffering.term', 'teachingAssignment'])
                            ->lockForUpdate()
                            ->find($roster->id);

                        if (! $locked instanceof GradeRoster
                            || ! in_array($locked->state, [GradeRoster::StateDraft, GradeRoster::StateReturned], true)
                            || ! $windows->finalizationClosed($locked)) {
                            return null;
                        }

                        $locked->update([
                            'state' => GradeRoster::StateLateNotSubmitted,
                            'lock_version' => (int) $locked->lock_version + 1,
                        ]);

                        return $locked->fresh(['termOffering.term', 'teachingAssignment']);
                    }, attempts: 3);

                    if (! $late instanceof GradeRoster) {
                        continue;
                    }

                    $count++;
                    $faculty = User::query()->find($late->teachingAssignment?->faculty_user_id);

                    if ($faculty instanceof User
                        && $late->termOffering?->term?->state !== Term::StateClosed
                        && $late->rows()->where('is_current_membership', true)->exists()) {
                        $facultyNotifications->classMarkedLate($late, $faculty);
                        $emails->recordSubmissionRequiredAfterCommit($late);
                    }
                }
            });

        $this->info("Marked {$count} roster(s) as late.");

        return self::SUCCESS;
    }
}
