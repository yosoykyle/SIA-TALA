<?php

namespace App\Mail;

use App\Models\OperationalEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

class FacultySubstitutionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const ActionAssigned = 'assigned';

    public const ActionReplaced = 'replaced';

    public const ActionEnded = 'ended';

    public const ActionEndedByRevision = 'ended_by_revision';

    public const RoleSubstitute = 'substitute';

    public const RoleOriginal = 'original';

    public const RolePreviousSubstitute = 'previous_substitute';

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public string $operationalEventType = OperationalEvent::TypeFacultySubstitutionEmail;

    /**
     * @param  list<string>  $classSummaries
     */
    public function __construct(
        public int $operationalEventId,
        public string $recipientName,
        public string $eventAction,
        public string $recipientRoleInSubstitution,
        public string $termLabel,
        public string $dateRange,
        public array $classSummaries,
        public string $scheduleUrl,
        public ?string $counterpartName = null,
        public ?string $reason = null,
        public ?string $accessNote = null,
        public ?string $deliveryAttemptId = null,
    ) {
        $this->recipientName = trim($recipientName) !== '' ? trim($recipientName) : 'Faculty Member';
        $this->termLabel = trim($termLabel);
        $this->dateRange = trim($dateRange);
        $this->counterpartName = filled($counterpartName) ? trim((string) $counterpartName) : null;
        $this->reason = filled($reason) ? trim((string) $reason) : null;
        $this->accessNote = filled($accessNote) ? trim((string) $accessNote) : null;
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $institution = (string) config('institution.name', 'Servitech Institute Asia Inc.');
        $title = match (true) {
            $this->eventAction === self::ActionAssigned && $this->recipientRoleInSubstitution === self::RoleSubstitute => 'Substitute teaching assignment',
            $this->eventAction === self::ActionAssigned => 'Temporary substitute assigned',
            $this->eventAction === self::ActionReplaced && $this->recipientRoleInSubstitution === self::RolePreviousSubstitute => 'Substitute assignment reassigned',
            $this->eventAction === self::ActionReplaced && $this->recipientRoleInSubstitution === self::RoleSubstitute => 'Substitute teaching assignment',
            $this->eventAction === self::ActionReplaced => 'Temporary substitute updated',
            $this->recipientRoleInSubstitution === self::RoleSubstitute => 'Substitute assignment ended',
            default => 'Temporary substitution ended',
        };

        $subject = $this->termLabel !== ''
            ? "{$institution} — {$title} — {$this->termLabel}"
            : "{$institution} — {$title}";

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.faculty-substitution',
        );
    }

    public function failed(Throwable $exception): void
    {
        $deliveryEvent = OperationalEvent::query()
            ->whereKey($this->operationalEventId)
            ->where('event_type', $this->operationalEventType)
            ->where('status', OperationalEvent::StatusPending)
            ->first();

        if (! $deliveryEvent instanceof OperationalEvent) {
            return;
        }

        $timestamp = now();
        $payload = is_array($deliveryEvent->payload) ? $deliveryEvent->payload : [];
        $attemptId = $this->deliveryAttemptId;

        if ($attemptId !== null && is_array($payload['delivery_attempts'] ?? null)) {
            $payload['delivery_attempts'] = collect($payload['delivery_attempts'])
                ->map(function (mixed $attempt) use ($attemptId, $timestamp, $exception): mixed {
                    if (! is_array($attempt) || ($attempt['attempt_id'] ?? null) !== $attemptId) {
                        return $attempt;
                    }

                    return [
                        ...$attempt,
                        'status' => OperationalEvent::StatusFailed,
                        'failed_at' => $timestamp->toIso8601String(),
                        'exception_type' => class_basename($exception),
                    ];
                })
                ->all();
        }

        $deliveryEvent->forceFill([
            'status' => OperationalEvent::StatusFailed,
            'processed_at' => $timestamp,
            'sent_at' => null,
            'failed_at' => $timestamp,
            'diagnostics' => [
                'reason' => 'Mail delivery failed.',
                'exception_type' => class_basename($exception),
            ],
            'payload' => $payload,
        ])->save();
    }
}
