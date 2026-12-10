<?php

namespace App\Actions\Grades;

use App\Actions\Academics\AcademicRecordNotificationService;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRosterRow;
use App\Models\IncCompletionSubmission;
use App\Models\StudentProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Automatically lapses overdue Incomplete (INC) grades to 5.00 (Failed) once their completion
 * grace period (default 21 days, or Registrar-amended deadline) has expired (#94).
 */
class LapseOverdueIncompleteGrades
{
    public function __construct(
        private readonly IncDeadlineService $deadlines,
        private readonly AcademicRecordNotificationService $notifications,
    ) {}

    public function lapseAll(?Carbon $asOf = null): int
    {
        $candidates = GradeOutcomeEvent::query()
            ->where('result_code', 'INC')
            ->whereNotNull('released_at')
            ->whereNotNull('deadline')
            ->whereHas('row', fn ($query) => $query->where('current_outcome_code', 'INC'))
            ->orderBy('id')
            ->get();

        $lapsedCount = 0;
        foreach ($candidates as $incomplete) {
            if ($this->lapseEvent($incomplete, $asOf)) {
                $lapsedCount++;
            }
        }

        return $lapsedCount;
    }

    public function lapseForStudent(StudentProfile $student, ?Carbon $asOf = null): int
    {
        $candidates = GradeOutcomeEvent::query()
            ->where('result_code', 'INC')
            ->whereNotNull('released_at')
            ->whereNotNull('deadline')
            ->whereHas('row', fn ($query) => $query
                ->where('current_outcome_code', 'INC')
                ->whereHas('courseEnrollment.enrollment', fn ($enrollmentQuery) => $enrollmentQuery
                    ->where('student_profile_id', $student->id)))
            ->orderBy('id')
            ->get();

        $lapsedCount = 0;
        foreach ($candidates as $incomplete) {
            if ($this->lapseEvent($incomplete, $asOf)) {
                $lapsedCount++;
            }
        }

        return $lapsedCount;
    }

    private function lapseEvent(GradeOutcomeEvent $incomplete, ?Carbon $asOf = null): bool
    {
        if ($this->deadlines->state($incomplete, $asOf) !== IncDeadlineService::StateCompletionOverdue) {
            return false;
        }

        $lapsed = DB::transaction(function () use ($incomplete, $asOf): ?array {
            $row = GradeRosterRow::query()
                ->with(['courseEnrollment.enrollment.studentProfile'])
                ->lockForUpdate()
                ->find($incomplete->grade_roster_row_id);

            if (! $row instanceof GradeRosterRow || $row->current_outcome_code !== 'INC') {
                return null;
            }

            $controlling = GradeOutcomeEvent::query()
                ->where('grade_roster_row_id', $row->id)
                ->whereNotNull('released_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $controlling instanceof GradeOutcomeEvent
                || (int) $controlling->id !== (int) $incomplete->id
                || $this->deadlines->state($controlling, $asOf) !== IncDeadlineService::StateCompletionOverdue) {
                return null;
            }

            $deadline = $this->deadlines->currentDeadline($controlling);
            $sourceKey = "inc-lapse:{$controlling->id}";
            $event = GradeOutcomeEvent::query()->firstOrCreate(['source_key' => $sourceKey], [
                'grade_roster_row_id' => $row->id,
                'event_type' => GradeOutcomeEvent::TypeIncLapsed,
                'result_code' => '5.00',
                'source_term_ends_on' => $controlling->source_term_ends_on,
                'predecessor_event_id' => $controlling->id,
                'previous_value' => null,
                'new_value' => 5.0000,
                'previous_category' => GradeRosterRow::CategoryIncomplete,
                'new_category' => GradeRosterRow::CategoryFailed,
                'authority' => 'Automatic INC Lapse Policy',
                'reason' => 'Incomplete (INC) completion grace period expired on '.$deadline->format('M j, Y').'; grade automatically lapsed to 5.00 (Failed).',
                'recorded_by' => null,
                'released_at' => now(),
            ]);

            $row->update([
                'current_outcome_code' => '5.00',
                'current_outcome_category' => GradeRosterRow::CategoryFailed,
            ]);

            IncCompletionSubmission::query()
                ->where('grade_outcome_event_id', $controlling->id)
                ->where('state', IncCompletionSubmission::StateSubmitted)
                ->update([
                    'state' => IncCompletionSubmission::StateReturned,
                    'return_reason' => 'INC completion grace period expired and grade automatically lapsed to 5.00 (Failed).',
                    'reviewed_at' => now(),
                ]);

            $this->notifications->recordAfterCommit($event, 'An expired INC result lapsed to 5.00 (Failed)');

            $studentId = $row->courseEnrollment?->enrollment?->student_profile_id;

            return [
                'event_id' => (int) $event->id,
                'student_id' => is_numeric($studentId) ? (int) $studentId : null,
            ];
        }, attempts: 3);

        if ($lapsed === null) {
            return false;
        }

        OfficialCourseResultProjection::clearCache($lapsed['student_id']);
        Cache::forget(IrregularStudentReasons::ReviewCountCacheKey);

        return true;
    }
}
