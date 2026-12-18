<?php

namespace Tests\Feature;

use App\Actions\Scheduling\SchedulePublishService;
use App\Actions\Scheduling\ScheduleReleaseNotificationService;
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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Role;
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

    public function test_publication_delivers_one_in_app_release_notification_for_each_distinct_assigned_faculty_without_sending_mail(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $assignedFaculty = $this->staff(User::StaffRoleFaculty);
        $unrelatedFaculty = $this->staff(User::StaffRoleFaculty);
        $unrelatedStudent = $this->staff('student');
        $context = $this->publicationContext($assignedFaculty);

        $published = app(SchedulePublishService::class)->publish($context['run'], $registrar);

        Mail::assertNothingQueued();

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
        }

        $deliveryEvent = OperationalEvent::query()
            ->where('event_type', 'schedule_released_email')
            ->sole();

        $this->assertSame(OperationalEvent::ChannelInApp, $deliveryEvent->channel);
        $this->assertSame(OperationalEvent::StatusProcessed, $deliveryEvent->status);
        $this->assertNotNull($deliveryEvent->sent_at);
        $this->assertSame($assignedFaculty->id, $deliveryEvent->user_id);
        $publishedVersion = PublishedTimetableVersion::query()->where('schedule_run_id', $published->id)->sole();
        $this->assertSame(PublishedTimetableVersion::class, $deliveryEvent->related_record_type);
        $this->assertSame($publishedVersion->id, $deliveryEvent->related_record_id);
        $this->assertSame(
            "schedule-release:timetable-version:{$publishedVersion->id}:user:{$assignedFaculty->id}",
            $deliveryEvent->external_id,
        );

        app(ScheduleReleaseNotificationService::class)->recordPublishedRun($published);

        Mail::assertNothingQueued();
        $this->assertSame(1, $assignedFaculty->notifications()->count());
        $this->assertSame(1, OperationalEvent::query()->where('event_type', 'schedule_released_email')->count());
    }

    public function test_schedule_release_notification_service_is_strictly_faculty_only(): void
    {
        $this->assertFalse(method_exists(ScheduleReleaseNotificationService::class, 'recordOfficialEnrollment'));
    }

    public function test_missing_and_invalid_faculty_emails_still_deliver_in_app_without_queueing_mail_or_reversing_publication(): void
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
            ->where('event_type', 'schedule_released_email')
            ->get();

        $this->assertCount(2, $deliveryEvents);
        foreach ($deliveryEvents as $deliveryEvent) {
            $this->assertSame(OperationalEvent::ChannelInApp, $deliveryEvent->channel);
            $this->assertSame(OperationalEvent::StatusProcessed, $deliveryEvent->status);
            $this->assertNotNull($deliveryEvent->processed_at);
            $this->assertNotNull($deliveryEvent->sent_at);
            $this->assertNull($deliveryEvent->failed_at);
        }

        foreach ($facultyMembers as $faculty) {
            $this->assertSame(1, $faculty->notifications()->count());
        }
    }

    public function test_failed_release_notification_can_be_resent_once_in_app_by_its_recipient_or_registrar(): void
    {
        Mail::fake();
        $recipient = $this->staff(User::StaffRoleFaculty);
        $event = OperationalEvent::factory()->forUser($recipient)->create([
            'event_type' => OperationalEvent::TypeScheduleReleasedEmail,
            'status' => OperationalEvent::StatusFailed,
            'failed_at' => now(),
            'processed_at' => now(),
            'payload' => [
                'term_label' => 'Retry Term',
                'schedule_url' => route('filament.admin.pages.faculty-schedule', [], false),
            ],
        ]);

        $resent = app(ScheduleReleaseNotificationService::class)->resend($event, $recipient);

        $this->assertSame(OperationalEvent::ChannelInApp, $resent->channel);
        $this->assertSame(OperationalEvent::StatusProcessed, $resent->status);
        $this->assertNull($resent->failed_at);
        Mail::assertNothingQueued();
        $this->assertSame(1, $recipient->notifications()->count());

        $this->expectException(ValidationException::class);
        app(ScheduleReleaseNotificationService::class)->resend($resent, $this->staff(User::StaffRoleRegistrar));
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
        $this->assertSame(0, OperationalEvent::query()->where('event_type', 'schedule_released_email')->count());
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
