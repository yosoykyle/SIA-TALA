<?php

namespace Tests\Feature;

use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Scheduling\SchedulePublishService;
use App\Actions\Scheduling\ScheduleReleaseNotificationService;
use App\Listeners\RecordOperationalMailSent;
use App\Mail\FacultySubstitutionMail;
use App\Mail\ScheduleReleasedMail;
use App\Mail\ScheduleRevisionMail;
use App\Models\CandidateScheduleRow;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\FacultyQualification;
use App\Models\OperationalEvent;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermOffering;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Envelope as SymfonyEnvelope;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

final class TAL94E2bScheduleReleasedNotificationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(config('database.test_database'), DB::connection()->getDatabaseName());

        foreach ([User::StaffRoleRegistrar, User::StaffRoleFaculty, 'student'] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_publication_queues_school_first_email_and_delivers_in_app_once_per_distinct_assigned_faculty(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $assignedFaculty = $this->staff(User::StaffRoleFaculty);
        $unrelatedFaculty = $this->staff(User::StaffRoleFaculty);
        $unrelatedStudent = $this->staff('student');
        $context = $this->publicationContext($assignedFaculty);

        $published = app(SchedulePublishService::class)->publish($context['run'], $registrar);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleReleasedMail::class, function (ScheduleReleasedMail $mail) use ($assignedFaculty, $context): bool {
            $rendered = $mail->render();
            $institution = (string) config('institution.name', 'Servitech Institute Asia Inc.');

            $this->assertInstanceOf(ShouldQueue::class, $mail);
            $this->assertSame("{$institution} — Your teaching schedule for {$context['term']->label} is ready", $mail->envelope()->subject);
            $this->assertStringContainsString('Open My Schedule', $rendered);
            $this->assertStringContainsString('Staff Workspace', $rendered);
            $this->assertStringContainsString('Office of the Registrar', $rendered);
            $this->assertStringNotContainsString('Hello!', $rendered);
            $this->assertStringNotContainsString('Regards, Laravel', $rendered);
            $this->assertStringNotContainsString('via TALA', $rendered);
            $this->assertNotNull($mail->deliveryAttemptId);

            return $mail->hasTo($assignedFaculty->email) && ! $mail->isExternallyArranged;
        });

        $notification = $assignedFaculty->notifications()->latest('created_at')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Official timetable', (string) data_get($notification->data, 'title'));
        $this->assertStringContainsString($context['term']->label, (string) data_get($notification->data, 'body'));
        $this->assertSame('Open My Schedule', data_get($notification->data, 'actions.0.label'));
        $this->assertSame(
            route('filament.admin.pages.faculty-schedule', ['termId' => $context['term']->id], absolute: false),
            data_get($notification->data, 'actions.0.url'),
        );
        $this->assertSame(User::StaffRoleFaculty, data_get($notification->data, 'viewData.tala_workspace'));

        foreach ([$registrar, $unrelatedFaculty, $unrelatedStudent] as $nonRecipient) {
            $this->assertSame(0, $nonRecipient->notifications()->count());
            Mail::assertNotQueued(ScheduleReleasedMail::class, fn (ScheduleReleasedMail $mail): bool => $mail->hasTo($nonRecipient->email));
        }

        $deliveryEvent = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeScheduleReleasedEmail)
            ->sole();

        $this->assertSame(OperationalEvent::ChannelEmail, $deliveryEvent->channel);
        $this->assertSame(OperationalEvent::IntegrationMail, $deliveryEvent->integration);
        $this->assertSame(OperationalEvent::StatusPending, $deliveryEvent->status);
        $this->assertNull($deliveryEvent->sent_at);
        $this->assertSame($assignedFaculty->id, $deliveryEvent->user_id);
        $publishedVersion = PublishedTimetableVersion::query()->where('schedule_run_id', $published->id)->sole();
        $this->assertSame(PublishedTimetableVersion::class, $deliveryEvent->related_record_type);
        $this->assertSame($publishedVersion->id, $deliveryEvent->related_record_id);
        $this->assertSame(
            "schedule-release:timetable-version:{$publishedVersion->id}:user:{$assignedFaculty->id}",
            $deliveryEvent->external_id,
        );

        app(ScheduleReleaseNotificationService::class)->recordPublishedRun($published);

        Mail::assertQueuedCount(1);
        $this->assertSame(1, $assignedFaculty->notifications()->count());
        $this->assertSame(1, OperationalEvent::query()->where('event_type', OperationalEvent::TypeScheduleReleasedEmail)->count());
    }

    public function test_externally_arranged_class_opening_queues_school_first_faculty_email_and_in_app_idempotently(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $adviser = $this->staff(User::StaffRoleFaculty);
        $student = $this->staff('student');
        $term = Term::factory()->create(['label' => 'Special Term 2026']);
        $offering = TermOffering::factory()->for($term)->create([
            'modality' => TermOffering::ModalityFaceToFace,
        ]);
        $specification = CourseSpecification::factory()->create([
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'course_specification_id' => $specification->id,
            'confirmed_at' => now(),
            'state' => Section::StateOpen,
        ]);

        app(ManageTeachingAssignment::class)->designate($section, $adviser, $registrar, 'OJT-ADV-1');

        $service = app(ScheduleReleaseNotificationService::class);
        $service->recordExternallyArrangedOpened($term, new EloquentCollection([$section]));
        $service->recordExternallyArrangedOpened($term, new EloquentCollection([$section]));

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleReleasedMail::class, function (ScheduleReleasedMail $mail) use ($adviser): bool {
            $rendered = $mail->render();
            $this->assertTrue($mail->isExternallyArranged);
            $this->assertStringContainsString('Externally arranged classes open', $rendered);
            $this->assertStringContainsString('Open My Schedule', $rendered);
            $this->assertStringNotContainsString('Hello!', $rendered);
            $this->assertStringNotContainsString('Regards, Laravel', $rendered);
            $this->assertStringNotContainsString('via TALA', $rendered);

            return $mail->hasTo($adviser->email);
        });
        Mail::assertNotQueued(ScheduleReleasedMail::class, fn (ScheduleReleasedMail $mail): bool => $mail->hasTo($student->email));

        $event = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeScheduleReleasedEmail)
            ->where('user_id', $adviser->id)
            ->sole();
        $this->assertSame(OperationalEvent::ChannelEmail, $event->channel);
        $this->assertSame(OperationalEvent::StatusPending, $event->status);
        $this->assertSame(1, $adviser->notifications()->count());
        $this->assertSame(0, $student->notifications()->count());
    }

    public function test_schedule_release_notification_service_is_strictly_faculty_only(): void
    {
        $this->assertFalse(method_exists(ScheduleReleaseNotificationService::class, 'recordOfficialEnrollment'));
    }

    public function test_missing_and_invalid_faculty_emails_fail_delivery_safely_without_reversing_publication_while_still_delivering_in_app(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $facultyMembers = [];

        foreach (['', 'not-an-email-address'] as $email) {
            $faculty = $this->staff(User::StaffRoleFaculty, ['email' => $email]);
            $facultyMembers[] = $faculty;
            $context = $this->publicationContext($faculty);
            $published = app(SchedulePublishService::class)->publish($context['run'], $registrar);

            $this->assertSame(ScheduleGenerationRun::StatusPublished, $published->status);
        }

        Mail::assertNothingQueued();
        $deliveryEvents = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeScheduleReleasedEmail)
            ->get();

        $this->assertCount(2, $deliveryEvents);
        foreach ($deliveryEvents as $deliveryEvent) {
            $this->assertSame(OperationalEvent::ChannelEmail, $deliveryEvent->channel);
            $this->assertSame(OperationalEvent::StatusFailed, $deliveryEvent->status);
            $this->assertNotNull($deliveryEvent->processed_at);
            $this->assertNull($deliveryEvent->sent_at);
            $this->assertNotNull($deliveryEvent->failed_at);
            $this->assertSame('Recipient email is missing or invalid.', data_get($deliveryEvent->diagnostics, 'reason'));
        }

        foreach ($facultyMembers as $faculty) {
            $this->assertSame(1, $faculty->notifications()->count());
        }
    }

    public function test_failed_release_notification_can_be_resent_once_by_its_recipient_or_registrar(): void
    {
        Mail::fake();
        $recipient = $this->staff(User::StaffRoleFaculty);
        $event = OperationalEvent::factory()->forUser($recipient)->create([
            'event_type' => OperationalEvent::TypeScheduleReleasedEmail,
            'channel' => OperationalEvent::ChannelEmail,
            'integration' => OperationalEvent::IntegrationMail,
            'status' => OperationalEvent::StatusFailed,
            'failed_at' => now(),
            'processed_at' => now(),
            'payload' => [
                'term_label' => 'Retry Term',
                'schedule_url' => route('filament.admin.pages.faculty-schedule'),
            ],
        ]);

        $resent = app(ScheduleReleaseNotificationService::class)->resend($event, $recipient);

        $this->assertSame(OperationalEvent::ChannelEmail, $resent->channel);
        $this->assertSame(OperationalEvent::StatusPending, $resent->status);
        $this->assertNull($resent->failed_at);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleReleasedMail::class, fn (ScheduleReleasedMail $mail): bool => $mail->hasTo($recipient->email));

        $this->expectException(ValidationException::class);
        app(ScheduleReleaseNotificationService::class)->resend($resent, $this->staff(User::StaffRoleRegistrar));
    }

    public function test_record_operational_mail_sent_transitions_all_faculty_schedule_email_events_from_pending_to_processed_and_failed_callback_marks_failed(): void
    {
        $faculty = $this->staff(User::StaffRoleFaculty);
        $listener = new RecordOperationalMailSent;

        foreach ([
            OperationalEvent::TypeScheduleReleasedEmail,
            OperationalEvent::TypeScheduleRevisionEmail,
            OperationalEvent::TypeFacultySubstitutionEmail,
        ] as $eventType) {
            $attemptId = (string) Str::uuid();
            $event = OperationalEvent::factory()->forUser($faculty)->create([
                'event_type' => $eventType,
                'channel' => OperationalEvent::ChannelEmail,
                'integration' => OperationalEvent::IntegrationMail,
                'status' => OperationalEvent::StatusPending,
                'processed_at' => null,
                'sent_at' => null,
                'failed_at' => null,
                'payload' => [
                    'delivery_attempts' => [[
                        'attempt_id' => $attemptId,
                        'status' => OperationalEvent::StatusPending,
                    ]],
                ],
            ]);

            $email = (new Email)
                ->from(new Address('registrar@servitech.example', 'Servitech Institute Asia Inc.'))
                ->to(new Address($faculty->email, $faculty->name))
                ->subject('Test Schedule Mail')
                ->text('Body');
            $symfonySent = new SymfonySentMessage(
                $email,
                new SymfonyEnvelope(new Address('registrar@servitech.example'), [new Address($faculty->email)]),
            );

            $listener->handle(new MessageSent(new SentMessage($symfonySent), [
                'operationalEventId' => $event->id,
                'operationalEventType' => $eventType,
                'deliveryAttemptId' => $attemptId,
            ]));

            $fresh = $event->fresh();
            $this->assertSame(OperationalEvent::StatusProcessed, $fresh->status, "Expected {$eventType} to transition to PROCESSED.");
            $this->assertNotNull($fresh->sent_at);
            $this->assertNotNull($fresh->processed_at);
            $this->assertNotEmpty(data_get($fresh->payload, 'delivery.transport_message_id'));
            $this->assertSame(OperationalEvent::StatusProcessed, data_get($fresh->payload, 'delivery_attempts.0.status'));
        }

        // Verify failed() callback on each Faculty schedule mailable transitions PENDING -> FAILED safely.
        $failureCases = [
            [
                OperationalEvent::TypeScheduleReleasedEmail,
                fn (int $id, string $attemptId): ScheduleReleasedMail => new ScheduleReleasedMail(
                    operationalEventId: $id,
                    recipientName: $faculty->name,
                    termLabel: 'First Semester',
                    scheduleUrl: route('filament.admin.pages.faculty-schedule'),
                    deliveryAttemptId: $attemptId,
                ),
            ],
            [
                OperationalEvent::TypeScheduleRevisionEmail,
                fn (int $id, string $attemptId): ScheduleRevisionMail => new ScheduleRevisionMail(
                    operationalEventId: $id,
                    recipientName: $faculty->name,
                    revisionPayload: ['term_label' => 'First Semester', 'changes' => []],
                    deliveryAttemptId: $attemptId,
                ),
            ],
            [
                OperationalEvent::TypeFacultySubstitutionEmail,
                fn (int $id, string $attemptId): FacultySubstitutionMail => new FacultySubstitutionMail(
                    operationalEventId: $id,
                    recipientName: $faculty->name,
                    eventAction: FacultySubstitutionMail::ActionAssigned,
                    recipientRoleInSubstitution: FacultySubstitutionMail::RoleSubstitute,
                    termLabel: 'First Semester',
                    dateRange: 'Oct 1–3, 2026',
                    classSummaries: ['CS101 (BSCS-1A)'],
                    scheduleUrl: route('filament.admin.pages.faculty-schedule'),
                    deliveryAttemptId: $attemptId,
                ),
            ],
        ];

        foreach ($failureCases as [$eventType, $factory]) {
            $attemptId = (string) Str::uuid();
            $event = OperationalEvent::factory()->forUser($faculty)->create([
                'event_type' => $eventType,
                'channel' => OperationalEvent::ChannelEmail,
                'integration' => OperationalEvent::IntegrationMail,
                'status' => OperationalEvent::StatusPending,
                'processed_at' => null,
                'sent_at' => null,
                'failed_at' => null,
                'payload' => [
                    'delivery_attempts' => [[
                        'attempt_id' => $attemptId,
                        'status' => OperationalEvent::StatusPending,
                    ]],
                ],
            ]);

            $mailable = $factory((int) $event->id, $attemptId);
            $mailable->failed(new RuntimeException('SMTP transport unreachable'));

            $fresh = $event->fresh();
            $this->assertSame(OperationalEvent::StatusFailed, $fresh->status);
            $this->assertNotNull($fresh->failed_at);
            $this->assertNull($fresh->sent_at);
            $this->assertSame('RuntimeException', data_get($fresh->diagnostics, 'exception_type'));
            $this->assertSame(OperationalEvent::StatusFailed, data_get($fresh->payload, 'delivery_attempts.0.status'));
        }
    }

    public function test_publication_transaction_rollback_creates_no_release_mail_or_delivery_evidence(): void
    {
        Mail::fake();

        $faculty = $this->staff(User::StaffRoleFaculty);
        $context = $this->publicationContext($faculty);
        $eventName = 'eloquent.created: '.SectionMeeting::class;

        Event::listen($eventName, function (SectionMeeting $meeting): void {
            if ($meeting->meeting_sequence === 2) {
                throw new RuntimeException('Forced publication rollback.');
            }
        });

        try {
            app(SchedulePublishService::class)->publish(
                $context['run'],
                $this->staff(User::StaffRoleRegistrar),
            );
            $this->fail('Expected the publication transaction to roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Forced publication rollback.', $exception->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertSame(ScheduleGenerationRun::StatusUnderReview, $context['run']->fresh()->status);
        $this->assertSame(0, $context['run']->sectionMeetings()->count());
        $this->assertSame(0, OperationalEvent::query()->where('event_type', OperationalEvent::TypeScheduleReleasedEmail)->count());
        Mail::assertNothingQueued();
    }

    /**
     * @return array{term:Term,run:ScheduleGenerationRun}
     */
    private function publicationContext(User $faculty): array
    {
        $term = Term::factory()->create(['label' => 'TAL-94E2b Publication Term']);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
        ]);
        foreach ([1, 2, 3, 4, 5, 6] as $day) {
            $package->teachingGridRows()->create([
                'day_of_week' => $day,
                'starts_at' => '07:00:00',
                'ends_at' => '21:00:00',
                'breaks' => [],
            ]);
        }
        $room = Room::factory()->create([
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $offering = TermOffering::factory()
            ->for($term)
            ->create(['modality' => TermOffering::ModalityFaceToFace]);
        $specification = CourseSpecification::factory()->create();
        $component = CourseComponent::factory()
            ->for($specification)
            ->create([
                'weekly_contact_hours' => 2.00,
                'meeting_pattern' => '2x60',
            ]);
        $section = Section::factory()
            ->for($offering, 'termOffering')
            ->create(['capacity' => 30]);
        $group = SectionDeliveryGroup::factory()
            ->for($section)
            ->create([
                'expected_count' => 30,
                'modality' => TermOffering::ModalityFaceToFace,
            ]);

        FacultyQualification::factory()
            ->for($faculty, 'faculty')
            ->for($specification->course)
            ->create(['is_active' => true]);

        $demand = SchedulingDemand::factory()
            ->for($offering)
            ->for($component)
            ->for($group)
            ->create([
                'modality' => TermOffering::ModalityFaceToFace,
                'meeting_count' => 2,
                'required_duration_minutes' => 60,
            ]);
        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'requested_by' => null,
            'input_snapshot' => [],
            'input_hash' => hash('sha256', (string) Str::uuid()),
            'solver_version' => 'tal94e2b-test-solver',
        ]);

        foreach ([
            [1, 1, '08:00:00', '09:00:00'],
            [2, 2, '10:00:00', '11:00:00'],
        ] as [$sequence, $day, $startsAt, $endsAt]) {
            CandidateScheduleRow::query()->create([
                'schedule_run_id' => $run->id,
                'scheduling_demand_id' => $demand->id,
                'meeting_sequence' => $sequence,
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'day_of_week' => $day,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'time_block_key' => "D{$day}-".str_replace(':', '', mb_substr($startsAt, 0, 5)),
                'status' => CandidateScheduleRow::StatusOk,
                'scores' => [],
                'warnings' => [],
                'violations' => [],
            ]);
        }

        return compact('term', 'run');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function staff(string $role, array $attributes = []): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            ...$attributes,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
