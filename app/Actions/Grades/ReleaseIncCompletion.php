<?php

namespace App\Actions\Grades;

use App\Actions\Academics\AcademicRecordNotificationService;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\ReconcileStudentAcademicStanding;
use App\Actions\Completion\CompletionReadinessProjection;
use App\Actions\Completion\SupersedeTranscriptSnapshots;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRosterRow;
use App\Models\IncCompletionSubmission;
use App\Models\IncDeadlineAmendment;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReleaseIncCompletion
{
    public function __construct(
        private readonly FinalResultPolicy $policy,
        private readonly IncDeadlineService $deadlines,
        private readonly OpenRegistrationImpactReviewsForGradeOutcome $impactReviews,
        private readonly AcademicRecordNotificationService $notifications,
        private readonly SupersedeTranscriptSnapshots $transcriptSupersession,
        private readonly CompletionReadinessProjection $completionReadiness,
        private readonly ReconcileStudentAcademicStanding $reconcileStanding,
    ) {}

    public function execute(IncCompletionSubmission $submission, User $registrar): GradeOutcomeEvent
    {
        if (! $registrar->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only Registrar staff can release an INC completion.');
        }

        $submission->loadMissing([
            'incompleteEvent.row.roster.teachingAssignment',
            'incompleteEvent.row.courseEnrollment.enrollment.studentProfile',
        ]);

        if ($submission->incompleteEvent?->row instanceof GradeRosterRow) {
            SeparationOfDuties::authorizeNotSelfGradeRosterRow($registrar, $submission->incompleteEvent->row);
        }

        $event = DB::transaction(function () use ($submission, $registrar): GradeOutcomeEvent {
            $submission = IncCompletionSubmission::query()
                ->with([
                    'incompleteEvent.row.roster.teachingAssignment',
                    'incompleteEvent.row.courseEnrollment.enrollment.studentProfile',
                ])
                ->lockForUpdate()
                ->findOrFail($submission->id);

            if ($submission->state === IncCompletionSubmission::StateReleased && $submission->released_event_id !== null) {
                return GradeOutcomeEvent::query()->findOrFail($submission->released_event_id);
            }

            if ($submission->state !== IncCompletionSubmission::StateSubmitted) {
                throw new RuntimeException('Only a submitted INC completion can be released.');
            }

            $incomplete = $submission->incompleteEvent;
            $row = GradeRosterRow::query()
                ->with(['roster.teachingAssignment', 'courseEnrollment.enrollment.studentProfile'])
                ->lockForUpdate()
                ->findOrFail($incomplete->grade_roster_row_id);
            SeparationOfDuties::authorizeNotSelfGradeRosterRow($registrar, $row);
            $controllingResult = GradeOutcomeEvent::query()
                ->where('grade_roster_row_id', $row->id)
                ->latest('id')
                ->lockForUpdate()
                ->firstOrFail();
            $controllingAmendment = IncDeadlineAmendment::query()
                ->where('grade_outcome_event_id', $incomplete->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();
            $currentDeadline = $this->deadlines->currentDeadline($incomplete);

            if ($submission->controlling_result_event_id === null
                || (int) $submission->controlling_result_event_id !== (int) $controllingResult->id
                || (int) ($submission->controlling_deadline_amendment_id ?? 0) !== ($controllingAmendment instanceof IncDeadlineAmendment ? (int) $controllingAmendment->id : 0)
                || $submission->controlling_deadline?->toDateString() !== $currentDeadline->toDateString()
                || $this->deadlines->state($incomplete) !== IncDeadlineService::StateCompletionOpen) {
                throw new RuntimeException('INC completion is stale because the result or deadline authority changed. Submit a new completion for review.');
            }

            $code = $this->policy->normalize($submission->proposed_result);
            $sourceKey = "inc-completion:{$submission->id}";
            $event = GradeOutcomeEvent::query()->firstOrCreate(['source_key' => $sourceKey], [
                'grade_roster_row_id' => $row->id,
                'event_type' => GradeOutcomeEvent::TypeIncResolution,
                'result_code' => $code,
                'source_term_ends_on' => $incomplete->source_term_ends_on,
                'predecessor_event_id' => $incomplete->id,
                'previous_value' => null,
                'new_value' => $this->policy->numericValue($code),
                'previous_category' => GradeRosterRow::CategoryIncomplete,
                'new_category' => $this->policy->category($code),
                'reason' => $submission->completion_note,
                'recorded_by' => $registrar->id,
                'released_at' => now(),
            ]);

            $row->update([
                'current_outcome_code' => $code,
                'current_outcome_category' => $this->policy->category($code),
            ]);
            $submission->update([
                'state' => IncCompletionSubmission::StateReleased,
                'released_event_id' => $event->id,
                'reviewed_by' => $registrar->id,
                'reviewed_at' => now(),
            ]);
            $this->impactReviews->execute($row, $event, $registrar);
            $this->notifications->recordAfterCommit($event, 'An INC completion result');
            $student = $row->courseEnrollment?->enrollment?->studentProfile;
            if ($student !== null) {
                $this->transcriptSupersession->execute(
                    $student,
                    $registrar,
                    '',
                    filled($submission->completion_note) ? (string) $submission->completion_note : 'INC completion released',
                );
                $this->completionReadiness->persist($student, $registrar);
                $this->reconcileStanding->execute(
                    $student,
                    $registrar,
                    'Standing automatically reconciled to Regular after INC completion was released.',
                );
            }

            return $event;
        }, attempts: 3);

        Cache::forget(IrregularStudentReasons::ReviewCountCacheKey);

        return $event;
    }
}
