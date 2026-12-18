<?php

namespace App\Actions\Scheduling;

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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            $sectionId = (int) ($meeting->schedulingDemand?->sectionDeliveryGroup?->section_id ?? 0);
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
            );
        }

        // Also send in-app alerts to Faculty who only have externally arranged (OJT/practicum) classes in this term.
        $this->notifyExternallyArrangedOnlyFaculty($term, $facultyIds, $sourceKey);
    }

    /**
     * Notify designated / co-faculty teachers in-app when externally arranged (OJT/practicum) classes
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

        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'the current term';
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);

        foreach ($facultyById as $facultyId => $faculty) {
            $classCount = count($countsByFaculty[$facultyId] ?? []);
            $classWord = Str::plural('class', $classCount);
            $key = "external-classes-open:term:{$term->id}:user:{$facultyId}";

            if ($faculty->notifications()->where('data->viewData->tala_key', $key)->exists()) {
                continue;
            }

            $notification = Notification::make()
                ->title('Externally arranged classes open')
                ->body("{$classCount} externally arranged {$classWord} for {$termLabel} are now open for enrollment under your teaching load.")
                ->success()
                ->viewData(['tala_key' => $key]);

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
            )->sendToDatabase($faculty);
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
            $timestamp = now();
            $locked->forceFill([
                'integration' => OperationalEvent::IntegrationInApp,
                'channel' => OperationalEvent::ChannelInApp,
                'status' => OperationalEvent::StatusProcessed,
                'processed_at' => $timestamp,
                'sent_at' => $timestamp,
                'failed_at' => null,
                'diagnostics' => null,
            ])->save();

            return ['event' => $locked->fresh(), 'recipient' => $recipient];
        }, 3);

        $this->deliverInAppFromEvent($outcome['event'], $outcome['recipient']);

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
    ): void {
        $timestamp = now();
        $deliveryEvent = OperationalEvent::query()->firstOrCreate(
            [
                'event_domain' => OperationalEvent::DomainNotifications,
                'external_id' => $externalId,
            ],
            [
                'integration' => OperationalEvent::IntegrationInApp,
                'channel' => OperationalEvent::ChannelInApp,
                'direction' => OperationalEvent::DirectionOutbound,
                'event_type' => OperationalEvent::TypeScheduleReleasedEmail,
                'event_version' => '1',
                'user_id' => $recipient->id,
                'recipient_snapshot' => [
                    'user_id' => (int) $recipient->id,
                    'email' => (string) $recipient->email,
                ],
                'status' => OperationalEvent::StatusProcessed,
                'occurred_at' => $timestamp,
                'processed_at' => $timestamp,
                'sent_at' => $timestamp,
                'failed_at' => null,
                'related_record_type' => $relatedRecordType,
                'related_record_id' => $relatedRecordId,
                'diagnostics' => null,
                'payload' => [
                    'trigger' => $trigger,
                    'term_id' => $termId,
                    'term_label' => $termLabel,
                    'schedule_url' => $inAppScheduleUrl ?? $emailScheduleUrl,
                ],
            ],
        );

        if (! $deliveryEvent->wasRecentlyCreated) {
            return;
        }

        $loadSummary = '';
        if ($classCount > 0 && $meetingCount > 0) {
            $classWord = Str::plural('class', $classCount);
            $meetingWord = Str::plural('meeting', $meetingCount);
            $loadSummary = " — {$classCount} {$classWord} ({$meetingCount} weekly {$meetingWord}) assigned to you";
        } elseif ($meetingCount > 0) {
            $meetingWord = Str::plural('meeting', $meetingCount);
            $loadSummary = " — {$meetingCount} weekly {$meetingWord} assigned to you";
        }

        $notification = Notification::make()
            ->title("Official timetable v{$versionNumber} published")
            ->body("Your official teaching schedule for {$termLabel} is now live{$loadSummary}.")
            ->success();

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

    /**
     * @param  list<int>  $alreadyNotifiedFacultyIds
     */
    private function notifyExternallyArrangedOnlyFaculty(Term $term, array $alreadyNotifiedFacultyIds, string $sourceKey): void
    {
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
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => (int) $term->id]);

        foreach ($assignments->groupBy('faculty_user_id') as $facultyId => $rows) {
            $faculty = $rows->first()?->faculty;
            if (! $faculty instanceof User || $faculty->status !== User::StatusActive || ! $faculty->hasRole(User::StaffRoleFaculty)) {
                continue;
            }

            $key = "schedule-release-external:{$sourceKey}:user:{$facultyId}";
            if ($faculty->notifications()->where('data->viewData->tala_key', $key)->exists()) {
                continue;
            }

            $classCount = $rows->pluck('section_id')->unique()->count();
            $classWord = Str::plural('class', $classCount);

            $notification = Notification::make()
                ->title('Official timetable published')
                ->body("Your {$classCount} externally arranged {$classWord} for {$termLabel} are now live on your schedule.")
                ->success()
                ->viewData(['tala_key' => $key]);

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
            )->sendToDatabase($faculty);
        }
    }

    private function deliverInAppFromEvent(OperationalEvent $deliveryEvent, User $recipient): void
    {
        $payload = is_array($deliveryEvent->payload) ? $deliveryEvent->payload : [];
        $termId = is_numeric($payload['term_id'] ?? null) ? (int) $payload['term_id'] : null;
        $termLabel = trim((string) ($payload['term_label'] ?? '')) !== ''
            ? (string) $payload['term_label']
            : 'the current term';
        $inAppScheduleUrl = WorkspaceNotificationMeta::relativeUrl(
            'filament.admin.pages.faculty-schedule',
            $termId !== null ? ['termId' => $termId] : [],
        );

        $notification = Notification::make()
            ->title('Official timetable published')
            ->body("Your official teaching schedule for {$termLabel} is now live.")
            ->success();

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
