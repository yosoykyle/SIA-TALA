<?php

namespace App\Actions\Enrollment;

use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Mail\OfficialEnrollmentMail;
use App\Models\Assessment;
use App\Models\CourseDropRecord;
use App\Models\Enrollment;
use App\Models\EnrollmentAdjustment;
use App\Models\EnrollmentSeatReservation;
use App\Models\OperationalEvent;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentProfile;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegistrationNotificationLedger
{
    public function __construct(private readonly EnrollmentPaymentRequirementProjection $paymentRequirement) {}

    public function recordOfficialEnrollment(Enrollment $enrollment, ?string $paymentSummary = null): OperationalEvent
    {
        $enrollment->loadMissing(['credentialUser', 'term', 'currentCorVersion', 'studentProfile']);

        return $this->record(
            $enrollment->credentialUser,
            OperationalEvent::TypeOfficialEnrollmentEmail,
            'cor:'.$enrollment->current_cor_version_id,
            $enrollment,
            [
                'term_label' => $enrollment->term?->label,
                'cor_version_id' => $enrollment->current_cor_version_id,
                'student_access_active' => $enrollment->studentProfile !== null,
                'finalization_mode' => $enrollment->finalization_mode ?? Enrollment::FinalizationModeManual,
                'payment_summary' => $paymentSummary,
            ],
        );
    }

    public function recordProposalReady(RegistrationProposalVersion $proposal): OperationalEvent
    {
        $proposal->loadMissing(['enrollment.credentialUser', 'enrollment.term']);
        $deadline = TermCalendarWindow::query()
            ->where('window_type', TermCalendarWindow::TypeEnrollment)
            ->whereHas('package', fn ($query) => $query
                ->where('term_id', $proposal->enrollment->term_id)
                ->where('state', TermCalendarPackage::StateActive))
            ->latest('closes_on')
            ->value('closes_on');

        return $this->record(
            $proposal->enrollment->credentialUser,
            OperationalEvent::TypeRegistrationProposalEmail,
            'proposal:'.$proposal->id.':'.$proposal->content_hash,
            $proposal,
            [
                'proposal_version' => $proposal->version,
                'material_revision' => $proposal->supersedes_version_id !== null,
                'term_label' => $proposal->enrollment->term?->label,
                'deadline' => $deadline,
            ],
        );
    }

    public function recordPaymentActionRequired(Assessment $assessment): OperationalEvent
    {
        $assessment->loadMissing(['enrollment.credentialUser', 'obligations']);
        $requirement = $this->paymentRequirement->forEnrollment($assessment->enrollment);
        $deadline = $assessment->obligations
            ->where('required_for_enrollment', true)
            ->sortBy('due_at')
            ->first()?->due_at?->toDateString();

        return $this->record(
            $assessment->enrollment->credentialUser,
            OperationalEvent::TypeRegistrationPaymentActionEmail,
            'assessment:'.$assessment->id.':'.$assessment->content_hash,
            $assessment,
            [
                'assessment_version' => $assessment->version,
                'assessment_id' => $assessment->id,
                'amount_due_now' => $requirement['balance'],
                'deadline' => $deadline,
            ],
        );
    }

    public function recordReservationRelease(EnrollmentSeatReservation $reservation): OperationalEvent
    {
        $reservation->loadMissing('enrollment.credentialUser');

        return $this->record(
            $reservation->enrollment->credentialUser,
            OperationalEvent::TypeRegistrationCaseExpiryEmail,
            'reservation:'.$reservation->id.':released',
            $reservation,
            ['reservation_id' => $reservation->id, 'released_at' => $reservation->released_at?->toIso8601String()],
        );
    }

    /** @param Collection<int, EnrollmentSeatReservation> $reservations */
    public function recordConsolidatedReservationRelease(
        Enrollment $enrollment,
        ?int $proposalVersionId,
        Collection $reservations,
    ): OperationalEvent {
        $enrollment->loadMissing('credentialUser');
        $ids = $reservations
            ->pluck('id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $proposalSegment = $proposalVersionId !== null ? (string) $proposalVersionId : 'none';
        $sourceKey = $ids !== []
            ? "enrollment:{$enrollment->id}:proposal:{$proposalSegment}:batch:".hash('sha256', implode(',', $ids))
            : "enrollment:{$enrollment->id}:proposal:{$proposalSegment}:none";

        return $this->record(
            $enrollment->credentialUser,
            OperationalEvent::TypeRegistrationCaseExpiryEmail,
            $sourceKey,
            $enrollment,
            [
                'enrollment_id' => $enrollment->id,
                'proposal_version_id' => $proposalVersionId,
                'reservation_ids' => $ids,
                'reservation_count' => count($ids),
                'released_at' => $reservations->sortByDesc('released_at')->first()?->released_at?->toIso8601String(),
            ],
        );
    }

    public function recordCaseExpiry(Enrollment $enrollment): OperationalEvent
    {
        $enrollment->loadMissing('credentialUser');

        return $this->record(
            $enrollment->credentialUser,
            OperationalEvent::TypeRegistrationCaseExpiryEmail,
            "case:{$enrollment->id}:".Enrollment::OutcomeNotEnrolled,
            $enrollment,
            [
                'enrollment_id' => $enrollment->id,
                'case_reference' => $enrollment->case_reference,
                'outcome' => $enrollment->canonical_outcome,
            ],
        );
    }

    public function recordAdjustment(EnrollmentAdjustment $adjustment): OperationalEvent
    {
        $adjustment->loadMissing('enrollment.credentialUser');
        $corVersionId = $adjustment->enrollment->current_cor_version_id;

        return $this->record(
            $adjustment->enrollment->credentialUser,
            OperationalEvent::TypeRegistrationAdjustmentEmail,
            "adjustment:{$adjustment->id}:cor:{$corVersionId}",
            $adjustment,
            ['adjustment_id' => $adjustment->id, 'cor_version_id' => $corVersionId, 'financial_effect' => $adjustment->financial_effect],
        );
    }

    public function recordCourseDrop(CourseDropRecord $drop): OperationalEvent
    {
        $drop->loadMissing('enrollment.credentialUser');
        $corVersionId = $drop->enrollment->current_cor_version_id;

        return $this->record(
            $drop->enrollment->credentialUser,
            OperationalEvent::TypeCourseDropEmail,
            "course-drop:{$drop->id}:cor:{$corVersionId}",
            $drop,
            ['course_drop_id' => $drop->id, 'course_enrollment_id' => $drop->course_enrollment_id, 'cor_version_id' => $corVersionId],
        );
    }

    public function recordContinuingWindow(
        StudentProfile $profile,
        TermCalendarPackage $package,
        TermCalendarWindow $window,
    ): OperationalEvent {
        $profile->loadMissing('user');
        $package->loadMissing('term');

        return $this->record(
            $profile->user,
            OperationalEvent::TypeEnrollmentWindowEmail,
            "calendar:{$package->id}:window:{$window->id}",
            $profile,
            [
                'term_id' => $package->term_id,
                'term_label' => $package->term?->label,
                'calendar_package_id' => $package->id,
                'window_id' => $window->id,
                'opens_on' => $window->opens_on->toDateString(),
                'closes_on' => $window->closes_on->toDateString(),
            ],
        );
    }

    public function resend(OperationalEvent $event, User $actor): OperationalEvent
    {
        $outcome = DB::transaction(function () use ($event, $actor): array {
            $locked = OperationalEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->event_type, OperationalEvent::registrationNotificationTypes(), true)
                || $locked->status !== OperationalEvent::StatusFailed) {
                throw ValidationException::withMessages(['notification' => 'Only a failed registration notification may be resent.']);
            }
            if ((int) $locked->user_id !== (int) $actor->id && ! $actor->hasRole(User::StaffRoleRegistrar)) {
                abort(403);
            }
            $recipient = User::query()->findOrFail($locked->user_id);
            $locked->update([
                'status' => OperationalEvent::StatusPending,
                'processed_at' => null,
                'sent_at' => null,
                'failed_at' => null,
                'diagnostics' => null,
            ]);

            return [$locked->fresh(), $recipient];
        }, attempts: 3);
        $this->queue($outcome[0], $outcome[1]);

        return $outcome[0];
    }

    /** @param array<string, mixed> $payload */
    private function record(
        User $recipient,
        string $eventType,
        string $sourceKey,
        Model $related,
        array $payload,
    ): OperationalEvent {
        $isOfficialEnrollment = $eventType === OperationalEvent::TypeOfficialEnrollmentEmail;
        $timestamp = now();
        $event = OperationalEvent::query()->firstOrCreate(
            [
                'event_domain' => OperationalEvent::DomainNotifications,
                'external_id' => "registration:{$eventType}:{$sourceKey}:user:{$recipient->id}",
            ],
            [
                'integration' => $isOfficialEnrollment ? OperationalEvent::IntegrationMail : OperationalEvent::IntegrationInApp,
                'channel' => $isOfficialEnrollment ? OperationalEvent::ChannelEmail : OperationalEvent::ChannelInApp,
                'direction' => OperationalEvent::DirectionOutbound,
                'event_type' => $eventType,
                'event_version' => '1',
                'user_id' => $recipient->id,
                'recipient_snapshot' => ['user_id' => $recipient->id, 'email' => $recipient->email],
                'status' => $isOfficialEnrollment ? OperationalEvent::StatusPending : OperationalEvent::StatusProcessed,
                'occurred_at' => $timestamp,
                'processed_at' => $isOfficialEnrollment ? null : $timestamp,
                'sent_at' => $isOfficialEnrollment ? null : $timestamp,
                'related_record_type' => $related::class,
                'related_record_id' => $related->getKey(),
                'payload' => $payload,
            ],
        );

        if ($event->wasRecentlyCreated) {
            $this->deliverDatabaseNotification($event, $recipient);

            if ($isOfficialEnrollment) {
                $this->queue($event, $recipient);
            }
        }

        return $event;
    }

    private function queue(OperationalEvent $event, User $recipient): void
    {
        if ($event->event_type !== OperationalEvent::TypeOfficialEnrollmentEmail) {
            $timestamp = now();
            $event->update([
                'integration' => OperationalEvent::IntegrationInApp,
                'channel' => OperationalEvent::ChannelInApp,
                'status' => OperationalEvent::StatusProcessed,
                'processed_at' => $timestamp,
                'sent_at' => $timestamp,
                'failed_at' => null,
                'diagnostics' => null,
            ]);
            $this->deliverDatabaseNotification($event, $recipient);

            return;
        }

        try {
            if (filter_var($recipient->email, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Recipient email is invalid.');
            }

            $payload = is_array($event->payload) ? $event->payload : [];
            Mail::to($recipient)->queue(new OfficialEnrollmentMail(
                operationalEventId: $event->id,
                recipientName: $recipient->getFilamentName(),
                termLabel: (string) ($payload['term_label'] ?? 'Current Term'),
                corUrl: route('cor.print', ['enrollment' => $event->related_record_id]),
                paymentSummary: isset($payload['payment_summary']) ? (string) $payload['payment_summary'] : null,
                autoFinalized: ($payload['finalization_mode'] ?? null) === Enrollment::FinalizationModeAutomatic,
            ));
        } catch (Throwable $exception) {
            $event->update([
                'status' => OperationalEvent::StatusFailed,
                'processed_at' => now(),
                'failed_at' => now(),
                'diagnostics' => [
                    'reason' => 'Mail could not be queued.',
                    'exception_type' => class_basename($exception),
                ],
            ]);
        }
    }

    private function deliverDatabaseNotification(OperationalEvent $event, User $recipient): void
    {
        $isStudent = $recipient->hasRole('student');
        $workspaceContext = $isStudent ? 'student' : 'applicant';
        $actionUrl = $isStudent
            ? (WorkspaceNotificationMeta::relativeUrl('filament.student.pages.enrollment') ?? '/student/enrollment')
            : (WorkspaceNotificationMeta::relativeUrl('filament.applicant.pages.enrollment') ?? '/applicant/enrollment');

        if ($event->event_type === OperationalEvent::TypeOfficialEnrollmentEmail) {
            $payload = is_array($event->payload) ? $event->payload : [];
            $termLabel = trim((string) ($payload['term_label'] ?? 'Current Term'));

            $notification = Notification::make()
                ->title('Officially enrolled — COR ready')
                ->body("You are now officially enrolled for {$termLabel}. Open Enrollment to view or print your Certificate of Registration.")
                ->success()
                ->actions([
                    Action::make('openEnrollment')
                        ->label('Open Enrollment')
                        ->url($actionUrl),
                ]);

            WorkspaceNotificationMeta::tag($notification, $workspaceContext)
                ->sendToDatabase($recipient);

            return;
        }

        $content = $this->notificationContent($event);
        $notification = Notification::make()
            ->title($content['heading'])
            ->body($content['message'])
            ->actions([
                Action::make('openEnrollment')
                    ->label($content['action_label'])
                    ->url($actionUrl),
            ]);

        if (in_array($event->event_type, [
            OperationalEvent::TypeRegistrationPaymentActionEmail,
            OperationalEvent::TypeRegistrationCaseExpiryEmail,
        ], true)) {
            $notification->warning();
        } else {
            $notification->info();
        }

        WorkspaceNotificationMeta::tag($notification, $workspaceContext)
            ->sendToDatabase($recipient);
    }

    /** @return array{subject:string,heading:string,message:string,action_label:string} */
    private function notificationContent(OperationalEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $institution = (string) config('institution.name', 'Servitech Institute Asia Inc.');

        return match ($event->event_type) {
            OperationalEvent::TypeEnrollmentWindowEmail => [
                'subject' => "{$institution} — Enrollment is available for your Term",
                'heading' => 'Your enrollment window is open',
                'message' => sprintf(
                    'Enrollment for %s is open through %s. Open Enrollment to review the authoritative checkpoints and next action.',
                    $payload['term_label'] ?? 'your exact Term',
                    $payload['closes_on'] ?? 'the published deadline',
                ),
                'action_label' => 'Open Enrollment',
            ],
            OperationalEvent::TypeRegistrationProposalEmail => [
                'subject' => "{$institution} — Your registration proposal is ready",
                'heading' => 'Review your proposed subjects',
                'message' => sprintf(
                    'The Registrar prepared proposal version %s for %s. Review its subjects, schedule, consequences, and confirmation by %s.',
                    $payload['proposal_version'] ?? 'current',
                    $payload['term_label'] ?? 'your exact Term',
                    $payload['deadline'] ?? 'the published deadline',
                ),
                'action_label' => 'Review Proposal',
            ],
            OperationalEvent::TypeRegistrationPaymentActionEmail => [
                'subject' => "{$institution} — Registration finance action is required",
                'heading' => 'Review your registration finance requirement',
                'message' => sprintf(
                    'Accounting recorded PHP %s due for enrollment by %s. Open Enrollment or Finance to see the authoritative requirement and safe next action.',
                    $payload['amount_due_now'] ?? 'an amount',
                    $payload['deadline'] ?? 'the published deadline',
                ),
                'action_label' => 'Review Requirement',
            ],
            OperationalEvent::TypeRegistrationCaseExpiryEmail => [
                'subject' => (int) ($payload['reservation_count'] ?? 1) > 1
                    ? "{$institution} — Your registration reservations were released"
                    : "{$institution} — Your registration reservation was released",
                'heading' => (int) ($payload['reservation_count'] ?? 1) > 1
                    ? 'Reservation deadlines passed'
                    : 'A reservation deadline passed',
                'message' => (int) ($payload['reservation_count'] ?? 1) > 1
                    ? sprintf(
                        '%d seat reservations were released without deleting your case or finance history. Open Enrollment for the current owner and recovery path.',
                        (int) $payload['reservation_count'],
                    )
                    : 'The reservation was released without deleting your case or finance history. Open Enrollment for the current owner and recovery path.',
                'action_label' => 'Review Registration',
            ],
            OperationalEvent::TypeRegistrationAdjustmentEmail => [
                'subject' => "{$institution} — Your official enrollment was adjusted",
                'heading' => 'An authorized enrollment adjustment was recorded',
                'message' => 'Open Enrollment to review the successor course and COR version. Any Accounting review remains separately identified.',
                'action_label' => 'Review Adjustment',
            ],
            OperationalEvent::TypeCourseDropEmail => [
                'subject' => "{$institution} — Your official Course Drop was recorded",
                'heading' => 'An authorized Course Drop was recorded',
                'message' => 'Open Enrollment to review the updated official courses and COR version. Accounting effects are not inferred by this message.',
                'action_label' => 'Review Course Drop',
            ],
            default => throw new \RuntimeException('Unsupported registration notification type.'),
        };
    }
}
