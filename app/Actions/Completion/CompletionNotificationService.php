<?php

namespace App\Actions\Completion;

use App\Models\CompletionReadinessVersion;
use App\Models\DegreeConferral;
use App\Models\OperationalEvent;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CompletionNotificationService
{
    /**
     * Reserve a completion-action notification when current requirements gain
     * a blocker or an existing blocker materially changes.
     */
    public function reserveReadinessAfterCommit(
        CompletionReadinessVersion $readiness,
        ?CompletionReadinessVersion $previous,
    ): ?OperationalEvent {
        if (! in_array($readiness->state, [CompletionReadinessProjection::NotEligible, CompletionReadinessProjection::AwaitingResultsOrClearance], true)) {
            return null;
        }

        $currentBlockers = $this->normalizedBlockers($readiness->blockers ?? []);
        $previousBlockers = $this->normalizedBlockers(
            $previous instanceof CompletionReadinessVersion ? $previous->blockers : [],
        );
        if (! $this->hasActionableDelta($currentBlockers, $previousBlockers)) {
            return null;
        }

        return $this->reserve(
            studentId: $readiness->student_profile_id,
            relatedRecord: $readiness,
            eventType: OperationalEvent::TypeCompletionRequiresActionEmail,
            externalId: "completion-readiness:{$readiness->id}:student:{$readiness->student_profile_id}",
            changeLabel: 'Completion requires action',
            context: ['readiness_version_id' => $readiness->id, 'blockers' => $currentBlockers],
        );
    }

    public function reserveConferralAfterCommit(DegreeConferral $conferral): ?OperationalEvent
    {
        return $this->reserve(
            studentId: $conferral->student_profile_id,
            relatedRecord: $conferral,
            eventType: OperationalEvent::TypeConferralRecordedEmail,
            externalId: "degree-conferral:{$conferral->id}:student:{$conferral->student_profile_id}",
            changeLabel: 'Conferral recorded',
            context: ['degree_conferral_id' => $conferral->id],
        );
    }

    /** @param array<string, mixed> $context */
    private function reserve(
        int $studentId,
        Model $relatedRecord,
        string $eventType,
        string $externalId,
        string $changeLabel,
        array $context,
    ): ?OperationalEvent {
        $student = StudentProfile::query()->with('user')->find($studentId);
        $recipient = $student?->user;
        if (! $recipient instanceof User) {
            return null;
        }

        $timestamp = now();
        $event = OperationalEvent::query()->firstOrCreate(
            [
                'event_domain' => OperationalEvent::DomainNotifications,
                'external_id' => $externalId,
            ],
            [
                'integration' => OperationalEvent::IntegrationInApp,
                'channel' => OperationalEvent::ChannelInApp,
                'direction' => OperationalEvent::DirectionOutbound,
                'event_type' => $eventType,
                'event_version' => '1',
                'user_id' => $recipient->id,
                'recipient_snapshot' => ['user_id' => $recipient->id, 'email' => $recipient->email],
                'status' => OperationalEvent::StatusProcessed,
                'occurred_at' => $timestamp,
                'processed_at' => $timestamp,
                'sent_at' => $timestamp,
                'related_record_type' => $relatedRecord->getMorphClass(),
                'related_record_id' => $relatedRecord->getKey(),
                'payload' => [
                    'change_label' => $changeLabel,
                    'action_path' => '/student/academics',
                    'context' => $context,
                    'delivery_attempts' => [],
                ],
            ],
        );

        if ($event->wasRecentlyCreated) {
            DB::afterCommit(fn () => $this->deliverInApp($event->id));
        }

        return $event;
    }

    /** @param array<int, mixed> $blockers
     * @return array<string, array{consequence: string, owner: string, recovery: string}>
     */
    private function normalizedBlockers(array $blockers): array
    {
        return collect($blockers)
            ->filter(fn (mixed $blocker): bool => is_array($blocker) && filled($blocker['code'] ?? null))
            ->mapWithKeys(fn (array $blocker): array => [(string) $blocker['code'] => [
                'consequence' => (string) ($blocker['consequence'] ?? $blocker['reason'] ?? ''),
                'owner' => (string) ($blocker['owner'] ?? ''),
                'recovery' => (string) ($blocker['recovery'] ?? ''),
            ]])
            ->sortKeys()
            ->all();
    }

    /**
     * @param  array<string, array{consequence: string, owner: string, recovery: string}>  $current
     * @param  array<string, array{consequence: string, owner: string, recovery: string}>  $previous
     */
    private function hasActionableDelta(array $current, array $previous): bool
    {
        foreach ($current as $code => $details) {
            if (! array_key_exists($code, $previous) || $previous[$code] !== $details) {
                return true;
            }
        }

        return false;
    }

    private function deliverInApp(int $eventId): void
    {
        $event = OperationalEvent::query()->find($eventId);
        if (! $event instanceof OperationalEvent) {
            return;
        }

        $recipient = User::query()->find($event->user_id);
        if (! $recipient instanceof User) {
            return;
        }

        $isConferral = $event->event_type === OperationalEvent::TypeConferralRecordedEmail;
        $notification = Notification::make()
            ->title($isConferral ? 'Graduation conferral recorded' : 'Completion requires action')
            ->body($isConferral
                ? 'Your official program completion and conferral have been recorded. Open Academics to review your graduation record.'
                : 'One or more completion or clearance items need your attention before graduation. Open Academics to review the requirements.')
            ->actions([
                Action::make('openAcademics')
                    ->label('Open Academics')
                    ->url('/student/academics'),
            ]);

        if ($isConferral) {
            $notification->success();
        } else {
            $notification->warning();
        }

        WorkspaceNotificationMeta::tag($notification, 'student')
            ->sendToDatabase($recipient);
    }
}
