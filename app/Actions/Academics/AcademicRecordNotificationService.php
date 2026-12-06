<?php

namespace App\Actions\Academics;

use App\Actions\Grades\FacultyGradeNotifications;
use App\Actions\Grades\GradeWindowService;
use App\Filament\Student\Pages\Academics;
use App\Filament\Student\Pages\Enrollment;
use App\Filament\Student\Pages\Profile;
use App\Mail\AcademicRecordChangedMail;
use App\Models\AcademicDecision;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\IncDeadlineAmendment;
use App\Models\OperationalEvent;
use App\Models\StudentLifecycleChange;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AcademicRecordNotificationService
{
    public function recordAfterCommit(GradeOutcomeEvent $resultEvent, string $changeLabel): ?OperationalEvent
    {
        $resultEvent->loadMissing('row.courseEnrollment.enrollment.credentialUser', 'row.roster.teachingAssignment');
        $student = $resultEvent->row?->courseEnrollment?->enrollment?->credentialUser;

        if (! $student instanceof User) {
            return null;
        }

        $type = match ($resultEvent->event_type) {
            GradeOutcomeEvent::TypeInitialRelease => OperationalEvent::TypeGradeRosterReleasedEmail,
            GradeOutcomeEvent::TypeIncResolution => OperationalEvent::TypeIncResolvedEmail,
            GradeOutcomeEvent::TypePostedCorrection => OperationalEvent::TypeGradeCorrectionReleasedEmail,
            default => OperationalEvent::TypeAcademicProgressLifecycleEmail,
        };
        $event = $this->recordForRecipientAfterCommit($student, $type, $resultEvent, $changeLabel, '/student/academics?view=record#course-result-'.$resultEvent->row->course_enrollment_id);

        if ($resultEvent->event_type === GradeOutcomeEvent::TypeInitialRelease && $resultEvent->result_code === 'INC') {
            $this->recordForRecipientAfterCommit($student, OperationalEvent::TypeIncReleasedEmail, $resultEvent, 'An INC result and completion deadline', '/student/academics?view=record#course-result-'.$resultEvent->row->course_enrollment_id);
            $facultyId = $resultEvent->row->roster?->teachingAssignment?->faculty_user_id;
            $faculty = is_numeric($facultyId) ? User::query()->find((int) $facultyId) : null;

            if ($faculty instanceof User) {
                $this->recordForRecipientAfterCommit($faculty, OperationalEvent::TypeIncReleasedEmail, $resultEvent, 'A student in your class has an INC result to follow up', route('filament.admin.pages.faculty-grade-roster', ['roster' => $resultEvent->row->grade_roster_id], false), audience: AcademicRecordChangedMail::AudienceFaculty);
            }
        }

        return $event;
    }

    /**
     * Email the designated faculty member that a class needs final grades.
     *
     * Sent at most once per class and teacher for the class's term (the dedupe
     * key ignores membership changes), and only once the faculty member can act:
     * grade entry is open for the class or the class is already overdue.
     */
    public function recordSubmissionRequiredAfterCommit(GradeRoster $roster): ?OperationalEvent
    {
        $roster->loadMissing(['teachingAssignment', 'termOffering']);
        $faculty = User::query()->find($roster->teachingAssignment?->faculty_user_id);

        if (! $faculty instanceof User
            || ! in_array($roster->state, [GradeRoster::StateDraft, GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted], true)) {
            return null;
        }

        $actionable = $roster->state === GradeRoster::StateLateNotSubmitted
            || app(GradeWindowService::class)->isOpen($roster, 'final');

        if (! $actionable) {
            return null;
        }

        return $this->recordForRecipientAfterCommit(
            $faculty,
            OperationalEvent::TypeGradeSubmissionRequiredEmail,
            $roster,
            'A class needs your final grades',
            route('filament.admin.pages.faculty-grade-roster', ['roster' => $roster->id], false),
            'term:'.($roster->termOffering?->term_id ?? 'none'),
            AcademicRecordChangedMail::AudienceFaculty,
        );
    }

    public function recordRosterReturnedAfterCommit(GradeRoster $roster): ?OperationalEvent
    {
        $roster->loadMissing(['teachingAssignment', 'section.courseRevision.course']);
        $faculty = User::query()->find($roster->teachingAssignment?->faculty_user_id);

        if (! $faculty instanceof User) {
            return null;
        }

        $event = $this->recordForRecipientAfterCommit(
            $faculty,
            OperationalEvent::TypeGradeRosterReturnedEmail,
            $roster,
            'The Registrar returned your class for changes',
            route('filament.admin.pages.faculty-grade-roster', ['roster' => $roster->id], false),
            "version:{$roster->current_version_number}",
            AcademicRecordChangedMail::AudienceFaculty,
        );

        app(FacultyGradeNotifications::class)->classReturned($roster, $faculty);

        return $event;
    }

    public function recordIncDeadlineAmendedAfterCommit(IncDeadlineAmendment $amendment): void
    {
        $amendment->loadMissing('incompleteEvent.row.courseEnrollment.enrollment.credentialUser', 'incompleteEvent.row.roster.teachingAssignment');
        $student = $amendment->incompleteEvent?->row?->courseEnrollment?->enrollment?->credentialUser;
        $faculty = User::query()->find($amendment->incompleteEvent?->row?->roster?->teachingAssignment?->faculty_user_id);

        foreach ([$student, $faculty] as $recipient) {
            if ($recipient instanceof User) {
                $isStudent = $recipient->hasRole('student');
                $this->recordForRecipientAfterCommit(
                    $recipient,
                    OperationalEvent::TypeIncDeadlineAmendedEmail,
                    $amendment,
                    $isStudent ? 'An authorized INC deadline amendment' : 'The deadline for a student’s INC result changed',
                    $isStudent ? '/student/academics?view=record#course-result-'.$amendment->incompleteEvent->row->course_enrollment_id : route('filament.admin.pages.faculty-grade-roster', ['roster' => $amendment->incompleteEvent->row->grade_roster_id], false),
                    audience: $isStudent ? AcademicRecordChangedMail::AudienceStudent : AcademicRecordChangedMail::AudienceFaculty,
                );
            }
        }
    }

    public function resend(OperationalEvent $event, User $actor): OperationalEvent
    {
        return DB::transaction(function () use ($event, $actor): OperationalEvent {
            $event = OperationalEvent::query()->lockForUpdate()->findOrFail($event->id);

            if (! in_array($event->event_type, OperationalEvent::academicNotificationTypes(), true)
                || ! in_array($event->status, [OperationalEvent::StatusFailed, OperationalEvent::StatusPending], true)) {
                throw ValidationException::withMessages(['notification' => 'Only failed or pending academic notification mail may be resent.']);
            }

            if ((int) $event->user_id !== (int) $actor->id && ! $actor->hasRole(User::StaffRoleRegistrar)) {
                throw new AuthorizationException('You are not authorized to resend this academic notification.');
            }

            if (! $this->retryableQuery(OperationalEvent::query())->whereKey($event->id)->exists()) {
                throw ValidationException::withMessages(['notification' => 'This class no longer needs this submission reminder. Open its Class list & grades page instead.']);
            }

            $event->update([
                'status' => OperationalEvent::StatusPending,
                'processed_at' => null,
                'failed_at' => null,
                'diagnostics' => null,
            ]);
            DB::afterCommit(fn () => $this->queue($event->id));

            return $event->fresh();
        }, attempts: 3);
    }

    /** @param Builder<OperationalEvent> $events
     * @return Builder<OperationalEvent>
     */
    public function retryableQuery(Builder $events): Builder
    {
        $rostersNeedingSubmission = GradeRoster::query()->select('id')
            ->whereIn('state', [GradeRoster::StateDraft, GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted])
            ->whereHas('teachingAssignment', fn (Builder $assignment): Builder => $assignment
                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                ->whereColumn('class_offering_teaching_assignments.faculty_user_id', 'operational_events.user_id'));

        return $events->whereIn('event_type', OperationalEvent::academicNotificationTypes())
            ->whereIn('status', [OperationalEvent::StatusFailed, OperationalEvent::StatusPending])
            ->where(fn (Builder $query): Builder => $query
                ->where('event_type', '!=', OperationalEvent::TypeGradeSubmissionRequiredEmail)
                ->orWhere(fn (Builder $reminder): Builder => $reminder
                    ->where('event_type', OperationalEvent::TypeGradeSubmissionRequiredEmail)
                    ->where('related_record_type', (new GradeRoster)->getMorphClass())
                    ->whereIn('related_record_id', $rostersNeedingSubmission)));
    }

    public function recordLifecycleAfterCommit(StudentLifecycleChange $change, bool $suppressNotification = false): ?OperationalEvent
    {
        if ($suppressNotification) {
            return null;
        }

        $change->loadMissing('studentProfile.user');
        $recipient = $change->studentProfile?->user;
        $actionPath = $change->state === StudentLifecycleChange::StateApplied
            ? Profile::getUrl(['change' => $change->id], isAbsolute: false, panel: 'student').'#school-record-changes'
            : Enrollment::getUrl(['term' => $change->term_id], isAbsolute: false, panel: 'student');

        return $recipient instanceof User
            ? $this->recordForRecipientAfterCommit($recipient, OperationalEvent::TypeAcademicProgressLifecycleEmail, $change, 'A school record update', $actionPath, "state:{$change->state}")
            : null;
    }

    /**
     * Emails the Student when the Registrar confirms the Irregular status (#99 Scope 11).
     */
    public function recordIrregularConfirmedAfterCommit(AcademicDecision $decision, string $statusLabel): ?OperationalEvent
    {
        $decision->loadMissing('studentProfile.user');
        $recipient = $decision->studentProfile?->user;

        return $recipient instanceof User
            ? $this->recordForRecipientAfterCommit(
                $recipient,
                OperationalEvent::TypeAcademicProgressLifecycleEmail,
                $decision,
                'Your enrollment status: '.$statusLabel,
                Academics::getUrl(isAbsolute: false, panel: 'student'),
            )
            : null;
    }

    private function recordForRecipientAfterCommit(
        User $recipient,
        string $eventType,
        Model $related,
        string $changeLabel,
        string $actionPath,
        ?string $scope = null,
        string $audience = AcademicRecordChangedMail::AudienceStudent,
    ): OperationalEvent {
        $externalId = implode(':', array_filter([
            'academic-notification',
            $eventType,
            $related->getMorphClass(),
            $related->getKey(),
            'user',
            $recipient->id,
            $scope,
        ], fn (mixed $value): bool => $value !== null && $value !== ''));

        $event = OperationalEvent::query()->firstOrCreate(
            ['event_domain' => OperationalEvent::DomainNotifications, 'external_id' => $externalId],
            [
                'integration' => OperationalEvent::IntegrationMail,
                'channel' => OperationalEvent::ChannelEmail,
                'direction' => OperationalEvent::DirectionOutbound,
                'event_type' => $eventType,
                'event_version' => '1',
                'user_id' => $recipient->id,
                'recipient_snapshot' => ['user_id' => $recipient->id, 'email' => $recipient->email],
                'status' => OperationalEvent::StatusPending,
                'occurred_at' => now(),
                'related_record_type' => $related->getMorphClass(),
                'related_record_id' => $related->getKey(),
                'payload' => ['change_label' => $changeLabel, 'action_path' => $actionPath, 'audience' => $audience, 'delivery_attempts' => []],
            ],
        );

        if ($event->wasRecentlyCreated) {
            DB::afterCommit(fn () => $this->queue($event->id));
        }

        return $event;
    }

    /**
     * Faculty get faculty wording; events recorded before the audience was stored
     * are recognised by their Class list & grades link.
     */
    private function audienceFor(OperationalEvent $event): string
    {
        $audience = data_get($event->payload, 'audience');

        if (in_array($audience, [AcademicRecordChangedMail::AudienceStudent, AcademicRecordChangedMail::AudienceFaculty], true)) {
            return $audience;
        }

        return str_contains((string) data_get($event->payload, 'action_path', ''), 'faculty-grade-roster')
            ? AcademicRecordChangedMail::AudienceFaculty
            : AcademicRecordChangedMail::AudienceStudent;
    }

    private function queue(int $eventId): void
    {
        $event = OperationalEvent::query()->findOrFail($eventId);
        $recipient = User::query()->findOrFail($event->user_id);
        $attemptId = (string) Str::uuid();
        $payload = is_array($event->payload) ? $event->payload : [];
        $payload['delivery_attempts'] = [...($payload['delivery_attempts'] ?? []), [
            'attempt_id' => $attemptId,
            'status' => OperationalEvent::StatusPending,
            'queued_at' => now()->toIso8601String(),
        ]];
        $event->update(['payload' => $payload]);

        try {
            if (filter_var($recipient->email, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Recipient email is invalid.');
            }

            Mail::to($recipient)->queue(new AcademicRecordChangedMail(
                operationalEventId: $event->id,
                operationalEventType: $event->event_type,
                deliveryAttemptId: $attemptId,
                recipientName: $recipient->getFilamentName(),
                changeLabel: (string) data_get($event->payload, 'change_label', 'An academic record update'),
                actionUrl: url((string) data_get($event->payload, 'action_path', '/student/academics')),
                audience: $this->audienceFor($event),
            ));
        } catch (Throwable $exception) {
            $payload = is_array($event->fresh()->payload) ? $event->fresh()->payload : [];
            $payload['delivery_attempts'] = collect($payload['delivery_attempts'] ?? [])->map(function (array $attempt) use ($attemptId): array {
                return ($attempt['attempt_id'] ?? null) === $attemptId
                    ? [...$attempt, 'status' => OperationalEvent::StatusFailed, 'failed_at' => now()->toIso8601String()]
                    : $attempt;
            })->all();
            $event->update([
                'status' => OperationalEvent::StatusFailed,
                'processed_at' => now(),
                'failed_at' => now(),
                'diagnostics' => ['reason' => 'Mail could not be queued.', 'exception_type' => class_basename($exception)],
                'payload' => $payload,
            ]);
        }
    }
}
