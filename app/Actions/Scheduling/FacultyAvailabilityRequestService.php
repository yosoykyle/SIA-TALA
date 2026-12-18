<?php

namespace App\Actions\Scheduling;

use App\Filament\Pages\MyAvailability;
use App\Models\FacultyAvailabilityDeadline;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\OperationalEvent;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FacultyAvailabilityRequestService
{
    public static function notifyTeachingStatusChanged(
        User $faculty,
        Term $term,
        bool $excluded,
        ?string $reason = null,
    ): void {
        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'this term';
        $availabilityUrl = MyAvailability::getUrl(['termId' => (int) $term->id], isAbsolute: false);

        if ($excluded) {
            $reasonSuffix = filled($reason) ? ' ('.trim((string) $reason).')' : '';

            WorkspaceNotificationMeta::tag(
                Notification::make()
                    ->title("Teaching status updated for {$termLabel}")
                    ->body("The Registrar marked you as not teaching for {$termLabel}{$reasonSuffix}. You will not be assigned classes. Contact the Registrar if this needs to be changed.")
                    ->warning()
                    ->actions([
                        Action::make('openMyAvailability')
                            ->label('Open My Availability')
                            ->url($availabilityUrl),
                    ]),
                User::StaffRoleFaculty,
                WorkspaceNotificationMeta::CategoryFacultySchedule,
            )->sendToDatabase($faculty);

            return;
        }

        WorkspaceNotificationMeta::tag(
            Notification::make()
                ->title("Teaching status restored for {$termLabel}")
                ->body("The Registrar restored your teaching eligibility for {$termLabel}. Review or submit your availability so you can be scheduled for classes.")
                ->info()
                ->actions([
                    Action::make('openMyAvailability')
                        ->label('Open My Availability')
                        ->url($availabilityUrl),
                ]),
            User::StaffRoleFaculty,
            WorkspaceNotificationMeta::CategoryFacultySchedule,
        )->sendToDatabase($faculty);
    }

    /**
     * @param  list<int>  $facultyUserIds
     * @return EloquentCollection<int, OperationalEvent>
     */
    public function request(TermCalendarPackage $package, array $facultyUserIds, User $actor, ?string $expectedPackageToken = null, ?int $expectedDeadlineId = null): EloquentCollection
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)) {
            abort(403);
        }

        if ($package->state !== TermCalendarPackage::StateActive || $package->facultyAvailabilityDueAt() === null) {
            throw ValidationException::withMessages([
                'calendar_package' => 'Activate a term calendar with a faculty availability due date before sending reminders.',
            ]);
        }

        $facultyUserIds = collect($facultyUserIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($facultyUserIds === []) {
            throw ValidationException::withMessages([
                'faculty_user_ids' => 'Select at least one affected Faculty member.',
            ]);
        }

        $faculty = User::query()
            ->whereKey($facultyUserIds)
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn ($query) => $query->where('name', User::StaffRoleFaculty))
            ->orderBy('id')
            ->get();

        if ($faculty->count() !== count($facultyUserIds)) {
            throw ValidationException::withMessages([
                'faculty_user_ids' => 'Every selected recipient must be an active Faculty account.',
            ]);
        }

        $created = [];
        $compatiblePackageIds = [];
        $expectedPackageToken ??= $package->concurrencyToken();
        $expectedDeadlineId ??= (int) FacultyAvailabilityDeadline::query()->where('term_id', $package->term_id)->latest('id')->value('id');

        DB::transaction(function () use ($package, $faculty, &$created, &$compatiblePackageIds, $expectedPackageToken, $expectedDeadlineId): void {
            Term::query()->whereKey($package->term_id)->lockForUpdate()->firstOrFail();
            if (FacultyAvailabilityDeclaration::query()->where('term_id', $package->term_id)->whereIn('faculty_user_id', $faculty->modelKeys())->exists()) {
                throw ValidationException::withMessages(['faculty_user_ids' => 'A selected Faculty member has already declared for this Term. Routine saves and corrections do not create another request email.']);
            }
            $locked = TermCalendarPackage::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
            if ($locked->state !== TermCalendarPackage::StateActive || $locked->facultyAvailabilityDueAt() === null) {
                throw ValidationException::withMessages(['calendar_package' => 'The calendar or deadline changed. Review the Active exact-Term core and recorded deadline before requesting availability.']);
            }
            if (! hash_equals($locked->concurrencyToken(), $expectedPackageToken)
                || (int) FacultyAvailabilityDeadline::query()->where('term_id', $locked->term_id)->latest('id')->value('id') !== $expectedDeadlineId) {
                throw ValidationException::withMessages(['calendar_package' => 'The calendar or deadline source changed. Reopen the request form and review the current facts.']);
            }
            $deadline = $locked->facultyAvailabilityDueAt();
            $deadlineSourceId = FacultyAvailabilityDeadline::query()->where('term_id', $locked->term_id)->latest('id')->value('id');
            $compatiblePackageIds = $locked->compatibleCoreSourceIds();

            foreach ($faculty as $recipient) {
                $existingActive = OperationalEvent::query()
                    ->where('related_record_type', TermCalendarPackage::class)
                    ->whereIn('related_record_id', $compatiblePackageIds)
                    ->where('user_id', $recipient->id)
                    ->where('event_type', OperationalEvent::TypeFacultyAvailabilityRequestedEmail)
                    ->where('status', '!=', OperationalEvent::StatusFailed)
                    ->exists();

                if ($existingActive) {
                    continue;
                }

                $externalId = "faculty-availability-request:term:{$locked->term_id}:generation:{$locked->version}:user:{$recipient->id}";
                $existingFailed = OperationalEvent::query()
                    ->where('related_record_type', TermCalendarPackage::class)
                    ->whereIn('related_record_id', $compatiblePackageIds)
                    ->where('user_id', $recipient->id)
                    ->where('event_type', OperationalEvent::TypeFacultyAvailabilityRequestedEmail)
                    ->where('status', OperationalEvent::StatusFailed)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($existingFailed instanceof OperationalEvent) {
                    $timestamp = now();
                    $existingFailed->forceFill([
                        'integration' => OperationalEvent::IntegrationInApp,
                        'channel' => OperationalEvent::ChannelInApp,
                        'related_record_id' => $locked->id,
                        'recipient_snapshot' => [
                            'user_id' => (int) $recipient->id,
                            'email' => (string) $recipient->email,
                        ],
                        'status' => OperationalEvent::StatusProcessed,
                        'occurred_at' => $timestamp,
                        'processed_at' => $timestamp,
                        'sent_at' => $timestamp,
                        'failed_at' => null,
                        'diagnostics' => null,
                        'payload' => [
                            'term_id' => (int) $locked->term_id,
                            'request_generation' => (int) $locked->version,
                            'due_at' => $deadline->toIso8601String(),
                            'deadline_source_id' => $deadlineSourceId,
                            'availability_url' => MyAvailability::getUrl(['termId' => $locked->term_id], isAbsolute: false),
                        ],
                    ])->save();

                    $created[] = ['event' => $existingFailed->fresh(), 'recipient' => $recipient];

                    continue;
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
                        'event_type' => OperationalEvent::TypeFacultyAvailabilityRequestedEmail,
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
                        'related_record_type' => TermCalendarPackage::class,
                        'related_record_id' => $locked->id,
                        'payload' => [
                            'term_id' => (int) $locked->term_id,
                            'request_generation' => (int) $locked->version,
                            'due_at' => $deadline->toIso8601String(),
                            'deadline_source_id' => $deadlineSourceId,
                            'availability_url' => MyAvailability::getUrl(['termId' => $locked->term_id], isAbsolute: false),
                        ],
                    ],
                );

                if ($event->wasRecentlyCreated) {
                    $created[] = ['event' => $event, 'recipient' => $recipient];
                } elseif ($event->status === OperationalEvent::StatusFailed) {
                    $event->forceFill([
                        'integration' => OperationalEvent::IntegrationInApp,
                        'channel' => OperationalEvent::ChannelInApp,
                        'recipient_snapshot' => [
                            'user_id' => (int) $recipient->id,
                            'email' => (string) $recipient->email,
                        ],
                        'status' => OperationalEvent::StatusProcessed,
                        'occurred_at' => $timestamp,
                        'processed_at' => $timestamp,
                        'sent_at' => $timestamp,
                        'failed_at' => null,
                        'diagnostics' => null,
                        'payload' => [
                            'term_id' => (int) $locked->term_id,
                            'request_generation' => (int) $locked->version,
                            'due_at' => $deadline->toIso8601String(),
                            'deadline_source_id' => $deadlineSourceId,
                            'availability_url' => MyAvailability::getUrl(['termId' => $locked->term_id], isAbsolute: false),
                        ],
                    ])->save();

                    $created[] = ['event' => $event->fresh(), 'recipient' => $recipient];
                }
            }
        }, 3);

        foreach ($created as $delivery) {
            $this->deliverInApp($delivery['event'], $delivery['recipient'], $package);
        }

        return OperationalEvent::query()
            ->where('related_record_type', TermCalendarPackage::class)
            ->whereIn('related_record_id', $compatiblePackageIds)
            ->where('event_type', OperationalEvent::TypeFacultyAvailabilityRequestedEmail)
            ->whereIn('user_id', $facultyUserIds)
            ->orderBy('id')
            ->get();
    }

    public function resend(OperationalEvent $event, User $actor): OperationalEvent
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)) {
            abort(403);
        }

        $outcome = DB::transaction(function () use ($event): array {
            $locked = OperationalEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->event_type !== OperationalEvent::TypeFacultyAvailabilityRequestedEmail
                || $locked->status !== OperationalEvent::StatusFailed) {
                throw ValidationException::withMessages([
                    'notification' => 'Only a failed Faculty availability request can be resent.',
                ]);
            }

            $recipient = User::query()->whereKey($locked->user_id)->firstOrFail();
            $package = TermCalendarPackage::query()->whereKey($locked->related_record_id)->firstOrFail();
            $timestamp = now();
            $locked->forceFill([
                'integration' => OperationalEvent::IntegrationInApp,
                'channel' => OperationalEvent::ChannelInApp,
                'recipient_snapshot' => [
                    'user_id' => (int) $recipient->id,
                    'email' => (string) $recipient->email,
                ],
                'status' => OperationalEvent::StatusProcessed,
                'processed_at' => $timestamp,
                'sent_at' => $timestamp,
                'failed_at' => null,
                'diagnostics' => null,
            ])->save();

            return ['event' => $locked->fresh(), 'recipient' => $recipient, 'package' => $package];
        }, 3);

        $this->deliverInApp($outcome['event'], $outcome['recipient'], $outcome['package']);

        return $outcome['event']->fresh();
    }

    private function deliverInApp(OperationalEvent $event, User $recipient, TermCalendarPackage $package): void
    {
        $package->loadMissing('term');
        $payload = is_array($event->payload) ? $event->payload : [];
        $termLabel = trim((string) $package->term?->label) !== '' ? (string) $package->term->label : 'the upcoming term';
        $dueLabel = filled($payload['due_at'] ?? null)
            ? CarbonImmutable::parse((string) $payload['due_at'])
                ->timezone(config('app.display_timezone'))
                ->format('M j, Y g:i A')
            : null;
        $availabilityUrl = MyAvailability::getUrl(['termId' => (int) $package->term_id], isAbsolute: false);

        $body = $dueLabel !== null
            ? "Submit your teaching availability for {$termLabel} by {$dueLabel} so the Registrar can schedule your classes."
            : "Submit your teaching availability for {$termLabel} so the Registrar can schedule your classes.";

        WorkspaceNotificationMeta::tag(
            Notification::make()
                ->title("Teaching availability requested for {$termLabel}")
                ->body($body)
                ->info()
                ->actions([
                    Action::make('openMyAvailability')
                        ->label('Submit availability')
                        ->url($availabilityUrl),
                ]),
            User::StaffRoleFaculty,
            WorkspaceNotificationMeta::CategoryFacultySchedule,
        )->sendToDatabase($recipient);
    }
}
