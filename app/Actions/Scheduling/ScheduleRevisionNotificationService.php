<?php

namespace App\Actions\Scheduling;

use App\Mail\ScheduleRevisionMail;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\OperationalEvent;
use App\Models\Room;
use App\Models\ScheduleRevisionEvent;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ScheduleRevisionNotificationService
{
    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     */
    public function recordAndQueue(EloquentCollection $events): void
    {
        if ($events->isEmpty()) {
            return;
        }

        $events->load([
            'term',
            'sectionMeeting.schedulingDemand.courseComponent.courseSpecification.course',
            'sectionMeeting.schedulingDemand.sectionDeliveryGroup.section',
        ]);

        $eventIds = $events->modelKeys();
        sort($eventIds);
        $eventsByRecipient = $this->eventsByRecipient($events);
        $recipientKinds = $eventsByRecipient['kinds'];
        $recipients = User::query()
            ->whereKey(array_keys($eventsByRecipient['events']))
            ->with('roles')
            ->orderBy('id')
            ->get()
            ->filter(function (User $user) use ($recipientKinds): bool {
                $kinds = $recipientKinds[(int) $user->id] ?? [];

                return (isset($kinds['student']) && $user->hasRole('student'))
                    || (isset($kinds['faculty']) && $user->hasRole(User::StaffRoleFaculty));
            });
        $roomLabels = $this->roomLabels($events);
        $facultyLabels = $this->facultyLabels($events);
        $eventSetHash = hash('sha256', implode(',', $eventIds));

        foreach ($recipients as $recipient) {
            $recipientEvents = new EloquentCollection(array_values($eventsByRecipient['events'][(int) $recipient->id]));
            $kinds = $recipientKinds[(int) $recipient->id] ?? [];
            $recipientRole = isset($kinds['faculty']) && $recipient->hasRole(User::StaffRoleFaculty) && ! isset($kinds['student'])
                ? 'faculty'
                : (isset($kinds['student']) && $recipient->hasRole('student') ? 'student' : 'faculty');
            $sendFacultyEmail = $recipientRole === 'faculty' && $recipient->hasRole(User::StaffRoleFaculty);
            $payload = $this->payload($recipientEvents, $roomLabels, $facultyLabels, $recipient, $recipientRole);
            if ($sendFacultyEmail) {
                $payload['delivery_attempts'] = [];
            }

            $externalId = "schedule-revision:{$eventSetHash}:user:{$recipient->id}";
            $timestamp = now();

            $deliveryEvent = OperationalEvent::query()->firstOrCreate(
                [
                    'event_domain' => OperationalEvent::DomainNotifications,
                    'external_id' => $externalId,
                ],
                [
                    'integration' => $sendFacultyEmail ? OperationalEvent::IntegrationMail : OperationalEvent::IntegrationInApp,
                    'channel' => $sendFacultyEmail ? OperationalEvent::ChannelEmail : OperationalEvent::ChannelInApp,
                    'direction' => OperationalEvent::DirectionOutbound,
                    'event_type' => OperationalEvent::TypeScheduleRevisionEmail,
                    'event_version' => '1',
                    'user_id' => $recipient->id,
                    'recipient_snapshot' => [
                        'user_id' => (int) $recipient->id,
                        'email' => (string) $recipient->email,
                    ],
                    'status' => $sendFacultyEmail ? OperationalEvent::StatusPending : OperationalEvent::StatusProcessed,
                    'occurred_at' => $timestamp,
                    'processed_at' => $sendFacultyEmail ? null : $timestamp,
                    'sent_at' => $sendFacultyEmail ? null : $timestamp,
                    'failed_at' => null,
                    'related_record_type' => ScheduleRevisionEvent::class,
                    'related_record_id' => $eventIds[0],
                    'diagnostics' => null,
                    'payload' => $payload,
                ],
            );

            if (! $deliveryEvent->wasRecentlyCreated) {
                continue;
            }

            if ($sendFacultyEmail) {
                $this->queue($deliveryEvent, $recipient);
            }

            $this->sendDatabaseNotification($recipient, $recipientEvents, $payload, $recipientRole, $externalId);
        }
    }

    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     * @param  array<string, mixed>  $payload
     */
    private function sendDatabaseNotification(
        User $recipient,
        EloquentCollection $events,
        array $payload,
        string $recipientRole,
        string $externalId,
    ): void {
        $allCancelled = $events->every(
            fn (ScheduleRevisionEvent $event): bool => $event->change_type === ScheduleRevisionEvent::ChangeSectionCancellation,
        );
        $changesCount = count($payload['changes'] ?? $events->all());
        $termLabel = trim((string) ($payload['term_label'] ?? ''));
        $termId = (int) ($payload['term_id'] ?? 0);
        $eventsById = $events->keyBy('id');

        $title = match (true) {
            $allCancelled => $changesCount > 1 ? 'Classes cancelled' : 'Class cancelled',
            $changesCount > 1 => 'Your class schedule was updated',
            default => 'Class schedule update',
        };

        $changeHighlights = collect($payload['changes'] ?? [])
            ->take(2)
            ->map(function (array $item) use ($eventsById, $recipient, $recipientRole): string {
                $course = trim((string) ($item['course'] ?? 'Class'));
                $section = trim((string) ($item['section'] ?? ''));
                $before = is_array($item['before'] ?? null) ? $item['before'] : [];
                $after = is_array($item['after'] ?? null) ? $item['after'] : [];
                $changeType = $item['change_type'] ?? null;

                if ((bool) ($item['is_cancelled'] ?? false)) {
                    $detail = 'Cancelled';
                } elseif ($changeType === ScheduleRevisionEvent::ChangeRoom) {
                    $beforeRoom = trim((string) ($before['room'] ?? ''));
                    $afterRoom = trim((string) ($after['room'] ?? 'Updated'));
                    $detail = $beforeRoom !== '' && $beforeRoom !== $afterRoom
                        ? "Room {$beforeRoom} → {$afterRoom}"
                        : "Room → {$afterRoom}";
                } elseif ($changeType === ScheduleRevisionEvent::ChangeFacultyReassignment) {
                    $rawEvent = $eventsById->get((int) ($item['revision_event_id'] ?? 0));
                    $oldFacultyId = (int) ($rawEvent?->old_snapshot_json['faculty_user_id'] ?? 0);
                    $newFacultyId = (int) ($rawEvent?->new_snapshot_json['faculty_user_id'] ?? 0);

                    if ($recipientRole === 'faculty' && $newFacultyId === (int) $recipient->id && $oldFacultyId !== (int) $recipient->id) {
                        $detail = 'Assigned to you';
                    } elseif ($recipientRole === 'faculty' && $oldFacultyId === (int) $recipient->id && $newFacultyId !== (int) $recipient->id) {
                        $detail = 'Reassigned to '.($after['faculty'] ?? 'another teacher');
                    } else {
                        $detail = 'Teacher → '.($after['faculty'] ?? 'Updated');
                    }
                } elseif ($changeType === ScheduleRevisionEvent::ChangeTime) {
                    $beforeSlot = trim(($before['day'] ?? '').' '.($before['starts_at'] ?? '').'–'.($before['ends_at'] ?? ''));
                    $afterSlot = trim(($after['day'] ?? '').' '.($after['starts_at'] ?? '').'–'.($after['ends_at'] ?? ''));
                    $detail = $beforeSlot !== '' && $beforeSlot !== '–' && $beforeSlot !== $afterSlot
                        ? "{$beforeSlot} → {$afterSlot}"
                        : $afterSlot;
                } elseif ($changeType === ScheduleRevisionEvent::ChangeDeliveryModality) {
                    $beforeMod = trim((string) ($before['modality'] ?? ''));
                    $afterMod = trim((string) ($after['modality'] ?? 'Updated'));
                    $detail = $beforeMod !== '' && $beforeMod !== $afterMod
                        ? "{$beforeMod} → {$afterMod}"
                        : "Mode → {$afterMod}";
                } else {
                    $detail = 'Updated';
                }

                return ($section !== '' ? "{$course} ({$section})" : $course).": {$detail}";
            })
            ->filter()
            ->values();

        $subjectSummary = $changesCount === 1
            ? '1 scheduled meeting'
            : "{$changesCount} scheduled meetings";
        if ($changeHighlights->isNotEmpty()) {
            $suffix = $changesCount > $changeHighlights->count()
                ? ' (+'.($changesCount - $changeHighlights->count()).' more)'
                : '';
            $prefix = $termLabel !== '' ? "{$termLabel}: " : '';
            $body = $prefix.$changeHighlights->implode('; ').$suffix.'.';
        } else {
            $body = $termLabel !== ''
                ? "{$subjectSummary} changed in {$termLabel}. Review your updated schedule for room, teacher, or time details."
                : "{$subjectSummary} changed. Review your updated schedule for room, teacher, or time details.";
        }

        $url = $recipientRole === 'faculty'
            ? WorkspaceNotificationMeta::relativeUrl(
                'filament.admin.pages.faculty-schedule',
                $termId > 0 ? ['termId' => $termId] : [],
            )
            : WorkspaceNotificationMeta::relativeUrl('filament.student.pages.schedule-view');

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->color($allCancelled ? 'danger' : 'warning')
            ->viewData(['tala_key' => $externalId]);

        if ($allCancelled) {
            $notification->danger();
        } else {
            $notification->warning();
        }

        if ($url !== null) {
            $notification->actions([
                Action::make('viewSchedule')
                    ->label('View schedule')
                    ->url($url),
            ]);
        }

        $workspaceContext = $recipientRole === 'faculty' ? User::StaffRoleFaculty : 'student';
        $category = $recipientRole === 'faculty' ? WorkspaceNotificationMeta::CategoryFacultySchedule : null;

        WorkspaceNotificationMeta::tag($notification, $workspaceContext, $category)
            ->sendToDatabase($recipient);
    }

    public function resend(OperationalEvent $event, User $actor): OperationalEvent
    {
        $outcome = DB::transaction(function () use ($event, $actor): array {
            $locked = OperationalEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->event_type !== OperationalEvent::TypeScheduleRevisionEmail
                || $locked->status !== OperationalEvent::StatusFailed) {
                throw ValidationException::withMessages([
                    'notification' => 'Only a failed timetable revision notification can be resent.',
                ]);
            }

            if ((int) $locked->user_id !== (int) $actor->id
                && ! $actor->hasRole(User::StaffRoleRegistrar)) {
                abort(403);
            }

            $recipient = User::query()->with('roles')->whereKey($locked->user_id)->firstOrFail();
            $payload = is_array($locked->payload) ? $locked->payload : [];
            $isFacultyEmailRecipient = (($payload['recipient_role'] ?? null) !== 'student')
                && $recipient->hasRole(User::StaffRoleFaculty);

            if ($isFacultyEmailRecipient) {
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
            } else {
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
            }

            return [
                'event' => $locked->fresh(),
                'recipient' => $recipient,
                'send_email' => $isFacultyEmailRecipient,
            ];
        }, 3);

        if ($outcome['send_email']) {
            $this->queue($outcome['event'], $outcome['recipient']);
        } else {
            $this->deliverInAppFromEvent($outcome['event'], $outcome['recipient']);
        }

        return $outcome['event']->fresh();
    }

    private function queue(OperationalEvent $event, User $recipient): void
    {
        $email = trim((string) $recipient->email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->markFailed($event, 'Recipient email is missing or invalid.');

            return;
        }

        $attemptId = (string) Str::uuid();
        $payload = is_array($event->payload) ? $event->payload : [];
        $attempts = is_array($payload['delivery_attempts'] ?? null) ? $payload['delivery_attempts'] : [];
        $attempts[] = [
            'attempt_id' => $attemptId,
            'status' => OperationalEvent::StatusPending,
            'recipient_email' => $email,
            'queued_at' => now()->toIso8601String(),
        ];
        $payload['delivery_attempts'] = $attempts;
        $event->forceFill(['payload' => $payload])->save();

        try {
            Mail::to($recipient)->queue(new ScheduleRevisionMail(
                operationalEventId: (int) $event->id,
                recipientName: (string) $recipient->name,
                revisionPayload: $payload,
                deliveryAttemptId: $attemptId,
            ));
        } catch (Throwable $exception) {
            $this->markFailed($event, 'Mail could not be queued.', $exception, $attemptId);
        }
    }

    private function markFailed(
        OperationalEvent $event,
        string $reason,
        ?Throwable $exception = null,
        ?string $attemptId = null,
    ): void {
        $timestamp = now();
        $diagnostics = ['reason' => $reason];

        if ($exception instanceof Throwable) {
            $diagnostics['exception_type'] = class_basename($exception);
        }

        $payload = is_array($event->payload) ? $event->payload : [];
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

        $event->forceFill([
            'status' => OperationalEvent::StatusFailed,
            'processed_at' => $timestamp,
            'sent_at' => null,
            'failed_at' => $timestamp,
            'diagnostics' => $diagnostics,
            'payload' => $payload,
        ])->save();
    }

    private function deliverInAppFromEvent(OperationalEvent $event, User $recipient): void
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $recipientRole = ($payload['recipient_role'] ?? null) === 'student' ? 'student' : 'faculty';
        $termId = (int) ($payload['term_id'] ?? 0);
        $termLabel = trim((string) ($payload['term_label'] ?? ''));

        $url = $recipientRole === 'faculty'
            ? WorkspaceNotificationMeta::relativeUrl(
                'filament.admin.pages.faculty-schedule',
                $termId > 0 ? ['termId' => $termId] : [],
            )
            : WorkspaceNotificationMeta::relativeUrl('filament.student.pages.schedule-view');

        $notification = Notification::make()
            ->title('Class schedule update')
            ->body($termLabel !== ''
                ? "Your class schedule in {$termLabel} was updated. Open your schedule to review the latest room, teacher, or time details."
                : 'Your class schedule was updated. Open your schedule to review the latest room, teacher, or time details.')
            ->warning();

        if ($url !== null) {
            $notification->actions([
                Action::make('viewSchedule')
                    ->label('View schedule')
                    ->url($url),
            ]);
        }

        $workspaceContext = $recipientRole === 'faculty' ? User::StaffRoleFaculty : 'student';
        $category = $recipientRole === 'faculty' ? WorkspaceNotificationMeta::CategoryFacultySchedule : null;

        WorkspaceNotificationMeta::tag($notification, $workspaceContext, $category)
            ->sendToDatabase($recipient);
    }

    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     * @return array{events:array<int, array<int, ScheduleRevisionEvent>>,kinds:array<int, array<string, true>>}
     */
    private function eventsByRecipient(EloquentCollection $events): array
    {
        $eventsByRecipient = [];
        $recipientKinds = [];
        $eventsBySection = $events
            ->groupBy(fn (ScheduleRevisionEvent $event): int => (int) $event->sectionMeeting?->schedulingDemand?->sectionDeliveryGroup?->section_id)
            ->filter(fn (EloquentCollection $events, int $sectionId): bool => $sectionId > 0);
        $officialRegistrations = CourseEnrollment::query()
            ->with('enrollment.credentialUser')
            ->whereIn('section_id', $eventsBySection->keys())
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->get();

        foreach ($officialRegistrations as $registration) {
            $userId = (int) $registration->enrollment?->credential_user_id;
            if ($userId <= 0) {
                continue;
            }

            foreach ($eventsBySection->get((int) $registration->section_id, new EloquentCollection) as $event) {
                $eventsByRecipient[$userId][(int) $event->id] = $event;
                $recipientKinds[$userId]['student'] = true;
            }
        }

        foreach ($events as $event) {
            foreach ([$event->old_snapshot_json['faculty_user_id'] ?? null, $event->new_snapshot_json['faculty_user_id'] ?? null] as $facultyId) {
                $userId = (int) $facultyId;

                if ($userId <= 0) {
                    continue;
                }

                $eventsByRecipient[$userId][(int) $event->id] = $event;
                $recipientKinds[$userId]['faculty'] = true;
            }
        }

        return [
            'events' => $eventsByRecipient,
            'kinds' => $recipientKinds,
        ];
    }

    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     * @return array<int, string>
     */
    private function roomLabels(EloquentCollection $events): array
    {
        $roomIds = $events
            ->flatMap(fn (ScheduleRevisionEvent $event): array => [
                $event->old_snapshot_json['room_id'] ?? null,
                $event->new_snapshot_json['room_id'] ?? null,
            ])
            ->filter()
            ->unique()
            ->values();

        return Room::query()
            ->whereKey($roomIds)
            ->get()
            ->mapWithKeys(fn (Room $room): array => [(int) $room->id => $room->displayLabel()])
            ->all();
    }

    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     * @return array<int, string>
     */
    private function facultyLabels(EloquentCollection $events): array
    {
        $facultyIds = $events
            ->flatMap(fn (ScheduleRevisionEvent $event): array => [
                $event->old_snapshot_json['faculty_user_id'] ?? null,
                $event->new_snapshot_json['faculty_user_id'] ?? null,
            ])
            ->filter()
            ->unique()
            ->values();

        return User::query()
            ->whereKey($facultyIds)
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();
    }

    /**
     * @param  EloquentCollection<int, ScheduleRevisionEvent>  $events
     * @param  array<int, string>  $roomLabels
     * @param  array<int, string>  $facultyLabels
     * @return array<string, mixed>
     */
    private function payload(
        EloquentCollection $events,
        array $roomLabels,
        array $facultyLabels,
        User $recipient,
        string $recipientRole = 'student',
    ): array {
        $events = $events->sortBy('id')->values();
        $firstTerm = $events->first()?->term;
        $termId = $firstTerm instanceof Term ? (int) $firstTerm->id : (int) ($events->first()?->term_id ?? 0);
        $termLabel = $firstTerm instanceof Term ? (string) $firstTerm->label : '';
        $sectionIds = $events
            ->map(fn (ScheduleRevisionEvent $event): int => (int) $event->sectionMeeting?->schedulingDemand?->sectionDeliveryGroup?->section_id)
            ->filter()
            ->unique()
            ->values();
        $enrollmentContexts = $recipientRole === 'student'
            ? CourseEnrollment::query()
                ->with('enrollment.currentCorVersion')
                ->whereIn('section_id', $sectionIds)
                ->where('status', CourseEnrollment::StatusActive)
                ->where('is_current', true)
                ->whereHas('enrollment', fn ($query) => $query->where('credential_user_id', $recipient->id))
                ->get()
                ->pluck('enrollment')
                ->filter()
                ->unique('id')
                ->map(fn ($enrollment): array => [
                    'enrollment_id' => (int) $enrollment->id,
                    'cor_version_id' => $enrollment->current_cor_version_id,
                    'enrollment_url' => route('filament.student.pages.enrollment'),
                    'cor_url' => $enrollment->current_cor_version_id !== null
                        ? route('cor.print', ['enrollment' => $enrollment->id])
                        : null,
                ])
                ->values()
                ->all()
            : [];

        $scheduleUrl = $recipientRole === 'faculty'
            ? route('filament.admin.pages.faculty-schedule', $termId > 0 ? ['termId' => $termId] : [])
            : route('filament.student.pages.schedule-view');

        $reasons = $events
            ->pluck('reason')
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'recipient_role' => $recipientRole,
            'term_id' => $termId > 0 ? $termId : null,
            'term_label' => $termLabel,
            'schedule_url' => $scheduleUrl,
            'revision_event_ids' => $events->modelKeys(),
            'change_types' => $events->pluck('change_type')->unique()->values()->all(),
            'effective_date' => $events->pluck('effective_date')->filter()->sort()->first()?->toDateString(),
            'reason' => $reasons !== [] ? implode(' ', $reasons) : null,
            'affected_enrollments' => $enrollmentContexts,
            'changes' => $events->map(function (ScheduleRevisionEvent $event) use ($roomLabels, $facultyLabels): array {
                $meeting = $event->sectionMeeting;
                $demand = $meeting?->schedulingDemand;
                $courseComponent = $demand instanceof SchedulingDemand ? $demand->courseComponent : null;
                $courseSpecification = $courseComponent instanceof CourseComponent ? $courseComponent->courseSpecification : null;
                $course = $courseSpecification instanceof CourseSpecification ? $courseSpecification->course : null;
                $deliveryGroup = $demand instanceof SchedulingDemand ? $demand->sectionDeliveryGroup : null;
                $section = $deliveryGroup instanceof SectionDeliveryGroup ? $deliveryGroup->section : null;

                return [
                    'revision_event_id' => (int) $event->id,
                    'section_meeting_id' => (int) $event->section_meeting_id,
                    'meeting_sequence' => (int) ($event->new_snapshot_json['meeting_sequence'] ?? $event->old_snapshot_json['meeting_sequence'] ?? 0),
                    'change_type' => (string) $event->change_type,
                    'change_label' => ScheduleRevisionEvent::changeTypeOptions()[$event->change_type] ?? str((string) $event->change_type)->headline()->toString(),
                    'is_cancelled' => $event->change_type === ScheduleRevisionEvent::ChangeSectionCancellation
                        || ($event->new_snapshot_json['state'] ?? null) === SectionMeeting::StateCancelled,
                    'reason' => filled($event->reason) ? trim((string) $event->reason) : null,
                    'effective_date' => $event->effective_date?->toDateString(),
                    'course' => $course instanceof Course ? $course->code : 'Assigned subject',
                    'course_title' => $courseSpecification instanceof CourseSpecification ? (string) $courseSpecification->title : null,
                    'section' => $section instanceof Section ? $section->code : 'Class section',
                    'before' => $this->assignment($event->old_snapshot_json, $roomLabels, $facultyLabels),
                    'after' => $this->assignment($event->new_snapshot_json, $roomLabels, $facultyLabels),
                ];
            })->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, string>  $roomLabels
     * @param  array<int, string>  $facultyLabels
     * @return array<string, string>
     */
    private function assignment(array $snapshot, array $roomLabels, array $facultyLabels): array
    {
        $facultyId = (int) ($snapshot['faculty_user_id'] ?? 0);
        $roomId = (int) ($snapshot['room_id'] ?? 0);
        $day = (int) ($snapshot['day_of_week'] ?? 0);
        $modalityKey = (string) ($snapshot['modality'] ?? '');
        $stateKey = (string) ($snapshot['state'] ?? '');

        return [
            'faculty' => $facultyId > 0 ? ($facultyLabels[$facultyId] ?? 'Assigned instructor') : 'Unassigned',
            'room' => $roomId === 0 ? 'No physical room' : ($roomLabels[$roomId] ?? 'Assigned room'),
            'day' => SectionMeeting::dayOptions()[$day] ?? 'Scheduled day',
            'starts_at' => $this->formatClockTime((string) ($snapshot['starts_at'] ?? '')),
            'ends_at' => $this->formatClockTime((string) ($snapshot['ends_at'] ?? '')),
            'modality' => TermOffering::modalityOptions()[$modalityKey]
                ?? ($modalityKey !== '' ? str($modalityKey)->headline()->toString() : 'Not specified'),
            'state' => $stateKey === SectionMeeting::StateCancelled
                ? 'Cancelled'
                : ($stateKey !== '' ? str($stateKey)->headline()->toString() : 'Active'),
        ];
    }

    private function formatClockTime(string $time): string
    {
        $trimmed = trim($time);

        if ($trimmed === '') {
            return '';
        }

        foreach (['H:i:s', 'H:i', 'g:i A', 'g:i a'] as $format) {
            try {
                return CarbonImmutable::createFromFormat($format, $trimmed)->format('g:i A');
            } catch (Throwable) {
                continue;
            }
        }

        return substr($trimmed, 0, 5);
    }
}
