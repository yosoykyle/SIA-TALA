<?php

namespace App\Actions\Scheduling;

use App\Mail\ScheduleReleasedMail;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\OperationalEvent;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\Section;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ScheduleReleaseNotificationService
{
    public function recordPublishedRun(ScheduleGenerationRun $run): void
    {
        if ($run->status !== ScheduleGenerationRun::StatusPublished) {
            return;
        }

        $meetings = SectionMeeting::query()
            ->where('schedule_run_id', $run->id)
            ->where('state', SectionMeeting::StateActive)
            ->whereNotNull('faculty_user_id')
            ->with('schedulingDemand.sectionDeliveryGroup:id,section_id')
            ->get(['id', 'faculty_user_id', 'scheduling_demand_id']);

        $meetingStatsByFaculty = [];
        foreach ($meetings as $meeting) {
            $facultyId = (int) $meeting->faculty_user_id;
            $meetingStatsByFaculty[$facultyId] ??= ['meetings' => 0, 'sections' => []];
            $meetingStatsByFaculty[$facultyId]['meetings']++;
            $sectionId = (int) ($meeting->schedulingDemand?->sectionDeliveryGroup->section_id ?? 0);
            if ($sectionId > 0) {
                $meetingStatsByFaculty[$facultyId]['sections'][$sectionId] = true;
            }
        }

        $facultyIds = array_keys($meetingStatsByFaculty);

        $recipients = User::query()
            ->whereKey($facultyIds)
            ->with('roles')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => $user->hasRole(User::StaffRoleFaculty));

        $run->loadMissing('term');
        $term = $run->term;

        if (! $term instanceof Term) {
            return;
        }

        $publishedVersion = PublishedTimetableVersion::query()
            ->where('schedule_run_id', $run->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->first();
        $relatedRecordType = $publishedVersion instanceof PublishedTimetableVersion
            ? PublishedTimetableVersion::class
            : ScheduleGenerationRun::class;
        $relatedRecordId = $publishedVersion instanceof PublishedTimetableVersion
            ? (int) $publishedVersion->id
            : (int) $run->id;
        $sourceKey = $publishedVersion instanceof PublishedTimetableVersion
            ? "timetable-version:{$publishedVersion->id}"
            : "published-run:{$run->id}";
        $versionNumber = $publishedVersion instanceof PublishedTimetableVersion
            ? (int) $publishedVersion->version
            : ((int) ($run->publication_version ?? 1) ?: 1);

        $emailScheduleUrl = route('filament.admin.pages.faculty-schedule', ['termId' => (int) $run->term_id]);
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => (int) $run->term_id]);

        foreach ($recipients as $recipient) {
            $stats = $meetingStatsByFaculty[(int) $recipient->id] ?? ['meetings' => 0, 'sections' => []];
            $meetingCount = (int) $stats['meetings'];
            $classCount = count($stats['sections']);

            $this->recordRecipient(
                recipient: $recipient,
                externalId: "schedule-release:{$sourceKey}:user:{$recipient->id}",
                relatedRecordType: $relatedRecordType,
                relatedRecordId: $relatedRecordId,
                trigger: 'published_run',
                termId: (int) $run->term_id,
                termLabel: (string) $term->label,
                emailScheduleUrl: $emailScheduleUrl,
                inAppScheduleUrl: $inAppScheduleUrl,
                versionNumber: $versionNumber,
                classCount: $classCount,
                meetingCount: $meetingCount,
                isExternallyArranged: false,
            );
        }

        $this->notifyExternallyArrangedOnlyFaculty(
            term: $term,
            alreadyNotifiedFacultyIds: $facultyIds,
            sourceKey: $sourceKey,
            relatedRecordType: $relatedRecordType,
            relatedRecordId: $relatedRecordId,
            versionNumber: $versionNumber,
        );
    }

    /**
     * Notify designated / co-faculty teachers (Email + In-App) when externally arranged (OJT/practicum) classes
     * are opened for student enrollment without a weekly classroom timetable.
     *
     * @param  Collection<int, Section>  $externalSections
     */
    public function recordExternallyArrangedOpened(Term $term, Collection $externalSections): void
    {
        if ($externalSections->isEmpty()) {
            return;
        }

        $sectionIds = $externalSections->pluck('id')->map(static fn (mixed $id): int => (int) $id)->filter()->unique()->values()->all();
        if ($sectionIds === []) {
            return;
        }

        $assignments = ClassOfferingTeachingAssignment::query()
            ->whereIn('section_id', $sectionIds)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->with('faculty.roles')
            ->get();

        $countsByFaculty = [];
        $facultyById = [];
        foreach ($assignments as $assignment) {
            $faculty = $assignment->faculty;
            if (! $faculty instanceof User || $faculty->status !== User::StatusActive || ! $faculty->hasRole(User::StaffRoleFaculty)) {
                continue;
            }
            $facultyId = (int) $faculty->id;
            $facultyById[$facultyId] = $faculty;
            $countsByFaculty[$facultyId][(int) $assignment->section_id] = true;
        }

        if ($facultyById === []) {
            return;
        }

        $publishedVersion = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('id')
            ->first();
        $relatedRecordType = $publishedVersion instanceof PublishedTimetableVersion
            ? PublishedTimetableVersion::class
            : Term::class;
        $relatedRecordId = $publishedVersion instanceof PublishedTimetableVersion
            ? (int) $publishedVersion->id
            : (int) $term->id;
        $sourceKey = $publishedVersion instanceof PublishedTimetableVersion
            ? "timetable-version:{$publishedVersion->id}"
            : "term:{$term->id}";
        $versionNumber = $publishedVersion instanceof PublishedTimetableVersion
            ? (int) $publishedVersion->version
            : 1;

        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'the current term';
        $emailScheduleUrl = route('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);

        foreach ($facultyById as $facultyId => $faculty) {
            $classCount = count($countsByFaculty[$facultyId] ?? []);

            $this->recordRecipient(
                recipient: $faculty,
                externalId: "external-classes-open:{$sourceKey}:user:{$facultyId}",
                relatedRecordType: $relatedRecordType,
                relatedRecordId: $relatedRecordId,
                trigger: 'externally_arranged_opened',
                termId: (int) $term->id,
                termLabel: $termLabel,
                emailScheduleUrl: $emailScheduleUrl,
                inAppScheduleUrl: $inAppScheduleUrl,
                versionNumber: $versionNumber,
                classCount: $classCount,
                meetingCount: 0,
                isExternallyArranged: true,
            );
        }
    }

    public function resend(OperationalEvent $event, User $actor): OperationalEvent
    {
        $outcome = DB::transaction(function () use ($event, $actor): array {
            $locked = OperationalEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->event_type !== OperationalEvent::TypeScheduleReleasedEmail
                || $locked->status !== OperationalEvent::StatusFailed) {
                throw ValidationException::withMessages([
                    'notification' => 'Only a failed timetable release notification can be resent.',
                ]);
            }

            if ((int) $locked->user_id !== (int) $actor->id
                && ! $actor->hasRole(User::StaffRoleRegistrar)) {
                abort(403);
            }

            $recipient = User::query()->whereKey($locked->user_id)->firstOrFail();
            $locked->forceFill([
                'integration' => OperationalEvent::IntegrationMail,
                'channel' => OperationalEvent::ChannelEmail,
                'recipient_snapshot' => [
                    'user_id' => (int) $recipient->id,
                    'email' => (string) $recipient->email,
                ],
                'status' => OperationalEvent::StatusPending,
                'processed_at' => null,
                'sent_at' => null,
                'failed_at' => null,
                'diagnostics' => null,
            ])->save();

            return ['event' => $locked->fresh(), 'recipient' => $recipient];
        }, 3);

        $this->queue($outcome['event'], $outcome['recipient']);

        return $outcome['event']->fresh();
    }

    /**
     * @param  class-string  $relatedRecordType
     */
    private function recordRecipient(
        User $recipient,
        string $externalId,
        string $relatedRecordType,
        int $relatedRecordId,
        string $trigger,
        int $termId,
        string $termLabel,
        string $emailScheduleUrl,
        ?string $inAppScheduleUrl,
        int $versionNumber,
        int $classCount,
        int $meetingCount,
        bool $isExternallyArranged,
    ): void {
        $timestamp = now();
        $deliveryEvent = OperationalEvent::query()->firstOrCreate(
            [
                'event_domain' => OperationalEvent::DomainNotifications,
                'external_id' => $externalId,
            ],
            [
                'integration' => OperationalEvent::IntegrationMail,
                'channel' => OperationalEvent::ChannelEmail,
                'direction' => OperationalEvent::DirectionOutbound,
                'event_type' => OperationalEvent::TypeScheduleReleasedEmail,
                'event_version' => '1',
                'user_id' => $recipient->id,
                'recipient_snapshot' => [
                    'user_id' => (int) $recipient->id,
                    'email' => (string) $recipient->email,
                ],
                'status' => OperationalEvent::StatusPending,
                'occurred_at' => $timestamp,
                'processed_at' => null,
                'sent_at' => null,
                'failed_at' => null,
                'related_record_type' => $relatedRecordType,
                'related_record_id' => $relatedRecordId,
                'diagnostics' => null,
                'payload' => [
                    'trigger' => $trigger,
                    'term_id' => $termId,
                    'term_label' => $termLabel,
                    'schedule_url' => $emailScheduleUrl,
                    'is_externally_arranged' => $isExternallyArranged,
                    'version_number' => $versionNumber,
                    'class_count' => $classCount,
                    'meeting_count' => $meetingCount,
                    'delivery_attempts' => [],
                ],
            ],
        );

        if (! $deliveryEvent->wasRecentlyCreated) {
            return;
        }

        $this->queue($deliveryEvent, $recipient);

        $this->sendDatabaseNotification(
            recipient: $recipient,
            externalId: $externalId,
            termLabel: $termLabel,
            inAppScheduleUrl: $inAppScheduleUrl,
            versionNumber: $versionNumber,
            classCount: $classCount,
            meetingCount: $meetingCount,
            isExternallyArranged: $isExternallyArranged,
            trigger: $trigger,
        );
    }

    /**
     * @param  list<int>  $alreadyNotifiedFacultyIds
     * @param  class-string  $relatedRecordType
     */
    private function notifyExternallyArrangedOnlyFaculty(
        Term $term,
        array $alreadyNotifiedFacultyIds,
        string $sourceKey,
        string $relatedRecordType,
        int $relatedRecordId,
        int $versionNumber,
    ): void {
        $externalSections = Section::query()
            ->whereHas('termOffering', fn ($query) => $query
                ->where('term_id', $term->id)
                ->where('state', '!=', TermOffering::StateCancelled))
            ->whereNotNull('confirmed_at')
            ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
            ->externallyArranged()
            ->get(['id']);

        if ($externalSections->isEmpty()) {
            return;
        }

        $assignments = ClassOfferingTeachingAssignment::query()
            ->whereIn('section_id', $externalSections->pluck('id'))
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->when($alreadyNotifiedFacultyIds !== [], fn ($query) => $query->whereNotIn('faculty_user_id', $alreadyNotifiedFacultyIds))
            ->with('faculty.roles')
            ->get();

        if ($assignments->isEmpty()) {
            return;
        }

        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'the current term';
        $emailScheduleUrl = route('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);

        foreach ($assignments->groupBy('faculty_user_id') as $facultyId => $rows) {
            $faculty = $rows->first()?->faculty;
            if (! $faculty instanceof User || $faculty->status !== User::StatusActive || ! $faculty->hasRole(User::StaffRoleFaculty)) {
                continue;
            }

            $classCount = $rows->pluck('section_id')->unique()->count();

            $this->recordRecipient(
                recipient: $faculty,
                externalId: "schedule-release-external:{$sourceKey}:user:{$facultyId}",
                relatedRecordType: $relatedRecordType,
                relatedRecordId: $relatedRecordId,
                trigger: 'published_run_external_only',
                termId: (int) $term->id,
                termLabel: $termLabel,
                emailScheduleUrl: $emailScheduleUrl,
                inAppScheduleUrl: $inAppScheduleUrl,
                versionNumber: $versionNumber,
                classCount: $classCount,
                meetingCount: 0,
                isExternallyArranged: true,
            );
        }
    }

    private function queue(OperationalEvent $deliveryEvent, User $recipient): void
    {
        $email = trim((string) $recipient->email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->markFailed($deliveryEvent, 'Recipient email is missing or invalid.');

            return;
        }

        $attemptId = (string) Str::uuid();
        $payload = is_array($deliveryEvent->payload) ? $deliveryEvent->payload : [];
        $attempts = is_array($payload['delivery_attempts'] ?? null) ? $payload['delivery_attempts'] : [];
        $attempts[] = [
            'attempt_id' => $attemptId,
            'status' => OperationalEvent::StatusPending,
            'recipient_email' => $email,
            'queued_at' => now()->toIso8601String(),
        ];
        $payload['delivery_attempts'] = $attempts;
        $deliveryEvent->forceFill(['payload' => $payload])->save();

        try {
            $termId = is_numeric($payload['term_id'] ?? null) ? (int) $payload['term_id'] : null;
            $fallbackUrl = $termId !== null
                ? route('filament.admin.pages.faculty-schedule', ['termId' => $termId])
                : route('filament.admin.pages.faculty-schedule');
            $scheduleUrl = filled($payload['schedule_url'] ?? null)
                ? (string) $payload['schedule_url']
                : $fallbackUrl;
            if (! Str::startsWith($scheduleUrl, ['http://', 'https://'])) {
                $scheduleUrl = $fallbackUrl;
            }

            Mail::to($recipient)->queue(new ScheduleReleasedMail(
                operationalEventId: (int) $deliveryEvent->id,
                recipientName: (string) $recipient->name,
                termLabel: (string) ($payload['term_label'] ?? ''),
                scheduleUrl: $scheduleUrl,
                deliveryAttemptId: $attemptId,
                isExternallyArranged: (bool) ($payload['is_externally_arranged'] ?? false),
                versionNumber: is_numeric($payload['version_number'] ?? null) ? (int) $payload['version_number'] : 1,
                classCount: is_numeric($payload['class_count'] ?? null) ? (int) $payload['class_count'] : 0,
                meetingCount: is_numeric($payload['meeting_count'] ?? null) ? (int) $payload['meeting_count'] : 0,
            ));
        } catch (Throwable $exception) {
            $this->markFailed($deliveryEvent, 'Mail could not be queued.', $exception, $attemptId);
        }
    }

    private function markFailed(
        OperationalEvent $deliveryEvent,
        string $reason,
        ?Throwable $exception = null,
        ?string $attemptId = null,
    ): void {
        $timestamp = now();
        $diagnostics = ['reason' => $reason];

        if ($exception instanceof Throwable) {
            $diagnostics['exception_type'] = class_basename($exception);
        }

        $payload = is_array($deliveryEvent->payload) ? $deliveryEvent->payload : [];
        if ($attemptId !== null && is_array($payload['delivery_attempts'] ?? null)) {
            $payload['delivery_attempts'] = collect($payload['delivery_attempts'])
                ->map(function (mixed $attempt) use ($attemptId, $timestamp, $reason, $exception): mixed {
                    if (! is_array($attempt) || ($attempt['attempt_id'] ?? null) !== $attemptId) {
                        return $attempt;
                    }

                    return [
                        ...$attempt,
                        'status' => OperationalEvent::StatusFailed,
                        'failed_at' => $timestamp->toIso8601String(),
                        'reason' => $reason,
                        'exception_type' => $exception instanceof Throwable ? class_basename($exception) : null,
                    ];
                })
                ->all();
        }

        $deliveryEvent->forceFill([
            'status' => OperationalEvent::StatusFailed,
            'processed_at' => $timestamp,
            'sent_at' => null,
            'failed_at' => $timestamp,
            'diagnostics' => $diagnostics,
            'payload' => $payload,
        ])->save();
    }

    private function sendDatabaseNotification(
        User $recipient,
        string $externalId,
        string $termLabel,
        ?string $inAppScheduleUrl,
        int $versionNumber,
        int $classCount,
        int $meetingCount,
        bool $isExternallyArranged,
        string $trigger,
    ): void {
        if ($isExternallyArranged) {
            $classWord = Str::plural('class', $classCount);
            $title = $trigger === 'externally_arranged_opened'
                ? 'Externally arranged classes open'
                : 'Official timetable published';
            $body = $trigger === 'externally_arranged_opened'
                ? "{$classCount} externally arranged {$classWord} for {$termLabel} are now open for enrollment under your teaching load."
                : "Your {$classCount} externally arranged {$classWord} for {$termLabel} are now live on your schedule.";
        } else {
            $loadSummary = '';
            if ($classCount > 0 && $meetingCount > 0) {
                $classWord = Str::plural('class', $classCount);
                $meetingWord = Str::plural('meeting', $meetingCount);
                $loadSummary = " — {$classCount} {$classWord} ({$meetingCount} weekly {$meetingWord}) assigned to you";
            } elseif ($meetingCount > 0) {
                $meetingWord = Str::plural('meeting', $meetingCount);
                $loadSummary = " — {$meetingCount} weekly {$meetingWord} assigned to you";
            }

            $title = "Official timetable v{$versionNumber} published";
            $body = "Your official teaching schedule for {$termLabel} is now live{$loadSummary}.";
        }

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->success()
            ->viewData(['tala_key' => $externalId]);

        if ($inAppScheduleUrl !== null) {
            $notification->actions([
                Action::make('openFacultySchedule')
                    ->label('Open My Schedule')
                    ->url($inAppScheduleUrl),
            ]);
        }

        WorkspaceNotificationMeta::tag(
            $notification,
            User::StaffRoleFaculty,
            WorkspaceNotificationMeta::CategoryFacultySchedule,
        )->sendToDatabase($recipient);
    }
}
