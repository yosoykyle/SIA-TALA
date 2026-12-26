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

class ScheduleReleasedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public string $operationalEventType = OperationalEvent::TypeScheduleReleasedEmail;

    public function __construct(
        public int $operationalEventId,
        public string $recipientName,
        public string $termLabel,
        public string $scheduleUrl,
        public ?string $deliveryAttemptId = null,
        public bool $isExternallyArranged = false,
        public int $versionNumber = 1,
        public int $classCount = 0,
        public int $meetingCount = 0,
    ) {
        $this->recipientName = trim($recipientName) !== '' ? trim($recipientName) : 'Faculty Member';
        $this->termLabel = trim($termLabel);
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $institution = (string) config('institution.name', 'Servitech Institute Asia Inc.');

        if ($this->isExternallyArranged) {
            $subject = $this->termLabel !== ''
                ? "{$institution} — Externally arranged classes open for {$this->termLabel}"
                : "{$institution} — Externally arranged classes are open";

            return new Envelope(subject: $subject);
        }

        $subject = $this->termLabel !== ''
            ? "{$institution} — Your teaching schedule for {$this->termLabel} is ready"
            : "{$institution} — Your teaching schedule is ready";

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.schedule-released',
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
