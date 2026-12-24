<?php

namespace App\Actions\Grades;

use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Models\GradeChangeRequest;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\Term;
use App\Models\User;
use App\Support\SeparationOfDuties;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lightweight Faculty-to-Registrar request flow for grade entry reopening (pre-release)
 * and posted grade corrections (post-release).
 */
class GradeChangeRequestService
{
    public function __construct(
        private readonly GradeWindowService $windows,
        private readonly FinalResultPolicy $policy,
        private readonly FacultyGradeNotifications $facultyNotifications,
    ) {}

    public function isDesignatedFaculty(GradeRoster $roster, User $faculty): bool
    {
        if (! $faculty->hasRole(User::StaffRoleFaculty)) {
            return false;
        }

        $roster->loadMissing('teachingAssignment');
        $assignment = $roster->teachingAssignment;
        $designatedId = $assignment !== null ? (int) $assignment->faculty_user_id : (int) $roster->faculty_user_id;

        return $designatedId > 0 && $designatedId === (int) $faculty->id;
    }

    public function canRequestReopening(GradeRoster $roster, User $faculty): bool
    {
        if (! $this->isDesignatedFaculty($roster, $faculty)) {
            return false;
        }

        $roster->loadMissing('termOffering.term');

        if ($roster->termOffering?->term?->state === Term::StateClosed) {
            return false;
        }

        if ($roster->state === GradeRoster::StateReleased) {
            return false;
        }

        if (in_array($roster->state, [GradeRoster::StateSubmitted, GradeRoster::StateLateNotSubmitted], true)) {
            return true;
        }

        if (in_array($roster->state, [GradeRoster::StateDraft, GradeRoster::StateReturned], true)) {
            return ! $this->windows->entryContext($roster)['is_open'];
        }

        return false;
    }

    public function canRequestCorrection(GradeRosterRow $row, User $faculty): bool
    {
        $row->loadMissing(['roster.termOffering.term', 'roster.teachingAssignment']);
        $roster = $row->roster;

        if (! $roster instanceof GradeRoster) {
            return false;
        }

        if (! $this->isDesignatedFaculty($roster, $faculty)) {
            return false;
        }

        if ($roster->termOffering?->term?->state === Term::StateClosed) {
            return false;
        }

        return $roster->state === GradeRoster::StateReleased
            && $row->is_current_membership
            && $row->released_at !== null;
    }

    public function openReopeningRequest(GradeRoster $roster): ?GradeChangeRequest
    {
        return GradeChangeRequest::query()
            ->where('grade_roster_id', $roster->id)
            ->where('request_type', GradeChangeRequest::TypeReopen)
            ->open()
            ->latest('id')
            ->first();
    }

    public function latestReopeningRequest(GradeRoster $roster): ?GradeChangeRequest
    {
        return GradeChangeRequest::query()
            ->where('grade_roster_id', $roster->id)
            ->where('request_type', GradeChangeRequest::TypeReopen)
            ->latest('id')
            ->first();
    }

    public function openCorrectionRequest(GradeRosterRow $row): ?GradeChangeRequest
    {
        return GradeChangeRequest::query()
            ->where('grade_roster_row_id', $row->id)
            ->where('request_type', GradeChangeRequest::TypeCorrection)
            ->open()
            ->latest('id')
            ->first();
    }

    public function submitReopeningRequest(
        GradeRoster $roster,
        User $faculty,
        string $reason,
        ?GradeRosterRow $row = null,
    ): GradeChangeRequest {
        if (! $this->isDesignatedFaculty($roster, $faculty)) {
            throw new AuthorizationException('Only the designated Faculty member can request grade reopening for this class.');
        }

        $roster->loadMissing('termOffering.term');
        if ($roster->termOffering?->term?->state === Term::StateClosed) {
            throw new RuntimeException('This term is closed, so grade entry can no longer be reopened.');
        }

        if (! $this->canRequestReopening($roster, $faculty)) {
            throw new RuntimeException('Grade entry is already open or this class roster is no longer eligible for a reopening request.');
        }

        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
            throw new RuntimeException('Provide a reason between 10 and 1000 characters explaining why grade entry needs to be reopened.');
        }

        if ($row instanceof GradeRosterRow && (int) $row->grade_roster_id !== (int) $roster->id) {
            throw new RuntimeException('The selected student does not belong to this class roster.');
        }

        $request = DB::transaction(function () use ($roster, $faculty, $reason, $row): GradeChangeRequest {
            $lockedRoster = GradeRoster::query()->with('termOffering.term')->lockForUpdate()->findOrFail($roster->id);

            if (! $this->canRequestReopening($lockedRoster, $faculty)) {
                throw new RuntimeException('This class roster changed and is no longer eligible for a reopening request.');
            }

            $duplicate = GradeChangeRequest::query()
                ->where('grade_roster_id', $lockedRoster->id)
                ->where('request_type', GradeChangeRequest::TypeReopen)
                ->open()
                ->lockForUpdate()
                ->exists();

            if ($duplicate) {
                throw new RuntimeException('A grade reopening request is already pending Registrar review for this class.');
            }

            return GradeChangeRequest::query()->create([
                'grade_roster_id' => $lockedRoster->id,
                'grade_roster_row_id' => $row?->id,
                'faculty_user_id' => $faculty->id,
                'request_type' => GradeChangeRequest::TypeReopen,
                'reason' => $reason,
                'requested_at' => now(),
            ]);
        }, attempts: 3);

        DB::afterCommit(fn () => $this->notifyRegistrarsOfRequest($request));

        return $request;
    }

    public function submitCorrectionRequest(
        GradeRosterRow $row,
        User $faculty,
        string $proposedResult,
        string $reason,
    ): GradeChangeRequest {
        $row->loadMissing(['roster.termOffering.term', 'roster.teachingAssignment']);
        $roster = $row->roster;

        if (! $roster instanceof GradeRoster || ! $this->isDesignatedFaculty($roster, $faculty)) {
            throw new AuthorizationException('Only the designated Faculty member can request a grade correction for this student.');
        }

        if ($roster->termOffering?->term?->state === Term::StateClosed) {
            throw new RuntimeException('This term is closed, so grade correction requests can no longer be submitted here.');
        }

        if (! $this->canRequestCorrection($row, $faculty)) {
            throw new RuntimeException('Grade correction requests are only available for released official student grades.');
        }

        $normalizedProposed = $this->policy->normalize($proposedResult);
        $currentCode = $this->policy->normalize((string) $row->current_outcome_code);

        if ($normalizedProposed === $currentCode) {
            throw new RuntimeException('Choose a different final result. The selected grade is already the student’s official result.');
        }

        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
            throw new RuntimeException('Provide a reason between 10 and 1000 characters explaining why this grade needs correction.');
        }

        $request = DB::transaction(function () use ($row, $faculty, $normalizedProposed, $reason): GradeChangeRequest {
            $lockedRow = GradeRosterRow::query()
                ->with(['roster.termOffering.term', 'roster.teachingAssignment'])
                ->lockForUpdate()
                ->findOrFail($row->id);

            if (! $this->canRequestCorrection($lockedRow, $faculty)) {
                throw new RuntimeException('This student result is no longer eligible for a grade correction request.');
            }

            $currentCode = $this->policy->normalize((string) $lockedRow->current_outcome_code);
            if ($normalizedProposed === $currentCode) {
                throw new RuntimeException('Choose a different final result. The selected grade is already the student’s official result.');
            }

            $duplicate = GradeChangeRequest::query()
                ->where('grade_roster_row_id', $lockedRow->id)
                ->where('request_type', GradeChangeRequest::TypeCorrection)
                ->open()
                ->lockForUpdate()
                ->exists();

            if ($duplicate) {
                throw new RuntimeException('A grade correction request is already pending Registrar review for this student.');
            }

            return GradeChangeRequest::query()->create([
                'grade_roster_id' => $lockedRow->grade_roster_id,
                'grade_roster_row_id' => $lockedRow->id,
                'faculty_user_id' => $faculty->id,
                'request_type' => GradeChangeRequest::TypeCorrection,
                'current_result' => $currentCode,
                'proposed_result' => $normalizedProposed,
                'reason' => $reason,
                'requested_at' => now(),
            ]);
        }, attempts: 3);

        DB::afterCommit(fn () => $this->notifyRegistrarsOfRequest($request));

        return $request;
    }

    /**
     * Resolve open pre-release reopening requests when Registrar returns a roster or authorizes late grade entry.
     */
    public function resolveForRoster(GradeRoster $roster, User $registrar, ?string $reply = null): int
    {
        $openRequests = GradeChangeRequest::query()
            ->where('grade_roster_id', $roster->id)
            ->where('request_type', GradeChangeRequest::TypeReopen)
            ->open()
            ->lockForUpdate()
            ->get();

        if ($openRequests->isEmpty()) {
            return 0;
        }

        $trimmedReply = filled($reply) ? trim((string) $reply) : null;

        foreach ($openRequests as $request) {
            $request->forceFill([
                'closed_at' => now(),
                'closed_by' => $registrar->id,
                'outcome' => GradeChangeRequest::OutcomeResolved,
                'reply' => $trimmedReply,
            ])->save();
        }

        return $openRequests->count();
    }

    /**
     * Resolve open post-release correction requests when Registrar records an authorized grade correction.
     */
    public function resolveForRow(GradeRosterRow $row, User $registrar, string $recordedCode, ?string $reply = null): int
    {
        $openRequests = GradeChangeRequest::query()
            ->with(['roster.section.courseRevision.course', 'row.courseEnrollment.enrollment.studentProfile', 'faculty'])
            ->where('grade_roster_row_id', $row->id)
            ->where('request_type', GradeChangeRequest::TypeCorrection)
            ->open()
            ->lockForUpdate()
            ->get();

        if ($openRequests->isEmpty()) {
            return 0;
        }

        $trimmedReply = filled($reply) ? trim((string) $reply) : null;

        foreach ($openRequests as $request) {
            $request->forceFill([
                'closed_at' => now(),
                'closed_by' => $registrar->id,
                'outcome' => GradeChangeRequest::OutcomeResolved,
                'reply' => $trimmedReply,
            ])->save();

            $this->facultyNotifications->gradeCorrectionRequestResolved($request, $registrar, $recordedCode);
        }

        return $openRequests->count();
    }

    public function decline(GradeChangeRequest $request, User $registrar, string $reply): GradeChangeRequest
    {
        if (! $registrar->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only Registrar staff can decline grade change requests.');
        }

        $request->loadMissing(['roster.section.courseRevision.course', 'row.courseEnrollment.enrollment.studentProfile', 'faculty']);
        $roster = $request->roster;

        if ($roster instanceof GradeRoster) {
            SeparationOfDuties::authorizeNotSelfGradeRoster($registrar, $roster);
        }

        $reply = trim($reply);
        if (mb_strlen($reply) < 10 || mb_strlen($reply) > 1000) {
            throw new RuntimeException('Provide a decline explanation between 10 and 1000 characters.');
        }

        $updated = DB::transaction(function () use ($request, $registrar, $reply): GradeChangeRequest {
            $locked = GradeChangeRequest::query()
                ->with(['roster.section.courseRevision.course', 'row.courseEnrollment.enrollment.studentProfile', 'faculty'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            if ($locked->roster instanceof GradeRoster) {
                SeparationOfDuties::authorizeNotSelfGradeRoster($registrar, $locked->roster);
            }

            if (! $locked->isOpen()) {
                throw new RuntimeException('This grade change request has already been resolved or declined.');
            }

            $locked->forceFill([
                'closed_at' => now(),
                'closed_by' => $registrar->id,
                'outcome' => GradeChangeRequest::OutcomeDeclined,
                'reply' => $reply,
            ])->save();

            $this->facultyNotifications->gradeChangeRequestDeclined($locked, $registrar);

            return $locked->fresh(['roster', 'row', 'faculty', 'closedBy']);
        }, attempts: 3);

        return $updated;
    }

    private function notifyRegistrarsOfRequest(GradeChangeRequest $request): void
    {
        $request->loadMissing([
            'roster.section.courseRevision.course',
            'row.courseEnrollment.enrollment.studentProfile',
            'faculty',
        ]);

        $registrars = User::query()
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn ($query) => $query->where('name', User::StaffRoleRegistrar))
            ->orderBy('id')
            ->get();

        if ($registrars->isEmpty()) {
            return;
        }

        $roster = $request->roster;
        $facultyName = $request->faculty?->getFilamentName() ?? 'Faculty';
        $classLabel = collect([
            $roster?->section?->courseRevision?->course?->code,
            $roster?->section?->code,
        ])->filter()->implode(' · ');

        if ($request->request_type === GradeChangeRequest::TypeCorrection) {
            $student = $request->row?->courseEnrollment?->enrollment?->studentProfile;
            $studentLabel = collect([
                $student?->last_name,
                $student?->first_name,
            ])->filter()->implode(', ');
            $title = "{$facultyName} requested a grade correction";
            $gradeTransition = collect([$request->current_result, $request->proposed_result])->filter()->implode(' → ');
            $bodyPrefix = collect([
                $studentLabel !== '' ? $studentLabel : null,
                $classLabel !== '' ? $classLabel : null,
                $gradeTransition !== '' ? "({$gradeTransition})" : null,
            ])->filter()->implode(' · ');
            $body = trim($bodyPrefix.' — “'.str($request->reason)->limit(160).'”');
            $url = $roster instanceof GradeRoster
                ? GradeRosterResource::getUrl('view', array_filter([
                    'record' => $roster->id,
                    'viewTab' => 'inc-corrections',
                    'result' => $request->grade_roster_row_id,
                ]))
                : null;
            $actionLabel = 'Review correction request';
        } else {
            $title = "{$facultyName} requested grade reopening";
            $body = trim(($classLabel !== '' ? "{$classLabel}: " : '').'“'.str($request->reason)->limit(160).'”');
            $url = $roster instanceof GradeRoster
                ? GradeRosterResource::getUrl('view', [
                    'record' => $roster->id,
                    'viewTab' => 'grade-review',
                ])
                : null;
            $actionLabel = 'Review class grades';
        }

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->warning();

        if ($url !== null) {
            $notification->actions([
                Action::make('reviewGradeChangeRequest')
                    ->label($actionLabel)
                    ->url($url),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleRegistrar)
            ->sendToDatabase($registrars);
    }
}
