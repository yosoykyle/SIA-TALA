<?php

namespace Tests\Feature;

use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Actions\Scheduling\PublishedScheduleRevisionService;
use App\Actions\Scheduling\ResolveTimetableRevisionRegistrationImpact;
use App\Actions\Scheduling\ScheduleRevisionNotificationService;
use App\Actions\SystemAdministration\GovernanceEvidenceProjection;
use App\Filament\Pages\GovernanceAudit;
use App\Mail\FacultySubstitutionMail;
use App\Mail\ScheduleRevisionMail;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FacultyQualification;
use App\Models\FacultySubstitution;
use App\Models\OperationalEvent;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\ScheduleRevisionEvent;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermOffering;
use App\Models\TimetableRevision;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TAL94D3bScheduleRevisionNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private int $contextCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('test_tala_db', DB::connection()->getDatabaseName());

        foreach ([
            User::StaffRoleRegistrar,
            User::StaffRoleAcademicHead,
            User::StaffRoleSystemSuperAdmin,
            User::StaffRoleFaculty,
            'student',
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_committed_revision_queues_once_per_unique_affected_user_and_records_pending_evidence(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $academicHead = $this->staff(User::StaffRoleAcademicHead);
        $superAdmin = $this->staff(User::StaffRoleSystemSuperAdmin);
        $unrelatedFaculty = $this->staff(User::StaffRoleFaculty);
        $context = $this->context(meetingCount: 2);
        $firstStudent = $this->activeBinding($context, $context['meetings']);
        $secondStudent = $this->activeBinding($context, [$context['meetings'][0]]);
        $inactiveStudent = $this->activeBinding($context, [$context['meetings'][1]], active: false);
        $reason = 'The original rooms are unavailable due to confidential maintenance details.';

        $events = $this->publishPreparedRevision(
            $context['run'],
            $registrar,
            ScheduleRevisionEvent::ChangeRoom,
            collect($context['meetings'])->map(fn (SectionMeeting $meeting): array => [
                'section_meeting_id' => $meeting->id,
                'room_id' => $context['replacementRoom']->id,
            ])->all(),
            $reason,
        );

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleRevisionMail::class, function (ScheduleRevisionMail $mail) use ($context): bool {
            $rendered = $mail->render();
            $this->assertStringContainsString($context['course']->code, $rendered);
            $this->assertStringContainsString('Open My Schedule', $rendered);
            $this->assertStringContainsString('Staff Workspace', $rendered);
            $this->assertStringContainsString('Office of the Registrar', $rendered);
            $this->assertStringNotContainsString('Hello!', $rendered);
            $this->assertStringNotContainsString('Regards, Laravel', $rendered);
            $this->assertStringNotContainsString('via TALA', $rendered);

            return $mail->hasTo($context['faculty']->email);
        });
        foreach ([$firstStudent, $secondStudent, $registrar, $academicHead, $superAdmin, $unrelatedFaculty, $inactiveStudent] as $nonEmailRecipient) {
            Mail::assertNotQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($nonEmailRecipient->email));
        }

        foreach ([$context['faculty'], $firstStudent, $secondStudent] as $recipient) {
            $this->assertSame(1, $recipient->notifications()->count());
        }
        foreach ([$registrar, $academicHead, $superAdmin, $unrelatedFaculty, $inactiveStudent] as $nonRecipient) {
            $this->assertSame(0, $nonRecipient->notifications()->count());
        }

        $deliveryEvents = OperationalEvent::query()->where('event_type', OperationalEvent::TypeScheduleRevisionEmail)->get();
        $this->assertCount(3, $deliveryEvents);
        $this->assertSame(
            collect([$context['faculty']->id, $firstStudent->id, $secondStudent->id])->sort()->values()->all(),
            $deliveryEvents->pluck('user_id')->sort()->values()->all(),
        );
        $facultyEvent = $deliveryEvents->firstWhere('user_id', $context['faculty']->id);
        $this->assertNotNull($facultyEvent);
        $this->assertSame(OperationalEvent::ChannelEmail, $facultyEvent->channel);
        $this->assertSame(OperationalEvent::StatusPending, $facultyEvent->status);

        foreach ([$firstStudent, $secondStudent] as $student) {
            $studentEvent = $deliveryEvents->firstWhere('user_id', $student->id);
            $this->assertNotNull($studentEvent);
            $this->assertSame(OperationalEvent::ChannelInApp, $studentEvent->channel);
            $this->assertSame(OperationalEvent::StatusProcessed, $studentEvent->status);
        }
        $this->assertSame(3, $deliveryEvents->pluck('external_id')->unique()->count());
        $this->assertStringContainsString($reason, $deliveryEvents->toJson());
        $this->assertStringNotContainsString($academicHead->email, $deliveryEvents->toJson());

        app(ScheduleRevisionNotificationService::class)->recordAndQueue($events);

        Mail::assertQueuedCount(1);
        $this->assertSame(1, $context['faculty']->notifications()->count());
        $this->assertSame(3, OperationalEvent::query()->where('event_type', OperationalEvent::TypeScheduleRevisionEmail)->count());
    }

    public function test_faculty_reassignment_notifies_previous_and_replacement_faculty_once(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $context = $this->context();
        $replacementFaculty = $this->staff(User::StaffRoleFaculty);
        FacultyQualification::factory()
            ->for($replacementFaculty, 'faculty')
            ->for($context['course'])
            ->create(['is_active' => true]);

        $this->publishPreparedRevision(
            $context['run'],
            $registrar,
            ScheduleRevisionEvent::ChangeFacultyReassignment,
            [[
                'section_meeting_id' => $context['meetings'][0]->id,
                'faculty_user_id' => $replacementFaculty->id,
            ]],
            'Approved faculty reassignment.',
        );

        Mail::assertQueuedCount(2);
        Mail::assertQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($context['faculty']->email));
        Mail::assertQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($replacementFaculty->email));
        $this->assertSame(1, $context['faculty']->notifications()->count());
        $this->assertSame(1, $replacementFaculty->notifications()->count());
    }

    public function test_time_and_modality_changes_notify_the_affected_faculty(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $timeContext = $this->context();
        app(PublishedScheduleRevisionService::class)->revise(
            $timeContext['run'],
            $registrar,
            ScheduleRevisionEvent::ChangeTime,
            [[
                'section_meeting_id' => $timeContext['meetings'][0]->id,
                'day_of_week' => 2,
                'starts_at' => '09:00:00',
                'ends_at' => '12:00:00',
            ]],
            'Approved meeting-time change.',
        );

        $modalityContext = $this->context();
        $modalityContext['meetings'][0]->forceFill([
            'modality' => TermOffering::ModalityOnline,
            'room_id' => null,
        ])->save();
        app(PublishedScheduleRevisionService::class)->revise(
            $modalityContext['run'],
            $registrar,
            ScheduleRevisionEvent::ChangeDeliveryModality,
            [[
                'section_meeting_id' => $modalityContext['meetings'][0]->id,
                'modality' => TermOffering::ModalityFaceToFace,
                'room_id' => $modalityContext['room']->id,
            ]],
            'Approved modality correction.',
        );

        Mail::assertQueuedCount(2);
        Mail::assertQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($timeContext['faculty']->email));
        Mail::assertQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($modalityContext['faculty']->email));
        $this->assertSame(1, $timeContext['faculty']->notifications()->count());
        $this->assertSame(1, $modalityContext['faculty']->notifications()->count());
    }

    public function test_failed_revision_creates_no_delivery_evidence_or_mail(): void
    {
        Mail::fake();

        $context = $this->context();

        try {
            app(PublishedScheduleRevisionService::class)->revise(
                $context['run'],
                $this->staff(User::StaffRoleRegistrar),
                ScheduleRevisionEvent::ChangeRoom,
                [[
                    'section_meeting_id' => $context['meetings'][0]->id,
                    'room_id' => $context['room']->id,
                ]],
                'This no-op change must fail validation.',
            );
            $this->fail('Expected the invalid revision to be rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, ScheduleRevisionEvent::query()->count());
            $this->assertSame(0, OperationalEvent::query()->where('event_type', 'schedule_revision_email')->count());
            Mail::assertNothingQueued();
        }
    }

    public function test_in_app_notifications_contain_only_the_recipient_schedule_changes(): void
    {
        Mail::fake();

        $context = $this->context(meetingCount: 2);
        $student = $this->activeBinding($context, [$context['meetings'][0]]);
        $otherStudent = $this->activeBinding($context, [$context['meetings'][1]]);
        $reason = 'Private operational justification that must not leave the audit boundary.';

        $this->publishPreparedRevision(
            $context['run'],
            $this->staff(User::StaffRoleRegistrar),
            ScheduleRevisionEvent::ChangeRoom,
            collect($context['meetings'])->map(fn (SectionMeeting $meeting): array => [
                'section_meeting_id' => $meeting->id,
                'room_id' => $context['replacementRoom']->id,
            ])->all(),
            $reason,
        );

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleRevisionMail::class, function (ScheduleRevisionMail $mail) use ($context, $otherStudent): bool {
            $rendered = $mail->render();
            $this->assertStringNotContainsString($otherStudent->email, $rendered);

            return $mail->hasTo($context['faculty']->email);
        });
        Mail::assertNotQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo($student->email) || $mail->hasTo($otherStudent->email));

        $studentNotice = $student->notifications()->latest('created_at')->first();
        $this->assertNotNull($studentNotice);
        $this->assertSame('student', data_get($studentNotice->data, 'viewData.tala_workspace'));
        $this->assertSame('/student/schedule-view', data_get($studentNotice->data, 'actions.0.url'));
        $this->assertStringContainsString($context['course']->code, (string) data_get($studentNotice->data, 'body'));
        $this->assertStringNotContainsString($otherStudent->email, (string) data_get($studentNotice->data, 'body'));

        $facultyNotice = $context['faculty']->notifications()->latest('created_at')->first();
        $this->assertNotNull($facultyNotice);
        $this->assertSame(User::StaffRoleFaculty, data_get($facultyNotice->data, 'viewData.tala_workspace'));
        $this->assertSame(
            route('filament.admin.pages.faculty-schedule', ['termId' => $context['term']->id], absolute: false),
            data_get($facultyNotice->data, 'actions.0.url'),
        );
        $this->assertStringContainsString($context['course']->code, (string) data_get($facultyNotice->data, 'body'));
    }

    public function test_invalid_faculty_email_does_not_roll_back_revision_and_failed_faculty_revision_email_is_resendable_while_student_stays_in_app_only(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $context = $this->context();
        $context['faculty']->forceFill(['email' => 'not-an-email'])->save();
        $student = $this->activeBinding($context, [$context['meetings'][0]]);

        $events = $this->publishPreparedRevision(
            $context['run'],
            $registrar,
            ScheduleRevisionEvent::ChangeRoom,
            [[
                'section_meeting_id' => $context['meetings'][0]->id,
                'room_id' => $context['replacementRoom']->id,
            ]],
            'Room change with invalid faculty email.',
        );

        $this->assertCount(1, $events);
        Mail::assertNothingQueued();

        $facultyEvent = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeScheduleRevisionEmail)
            ->where('user_id', $context['faculty']->id)
            ->sole();
        $this->assertSame(OperationalEvent::ChannelEmail, $facultyEvent->channel);
        $this->assertSame(OperationalEvent::StatusFailed, $facultyEvent->status);
        $this->assertSame(1, $context['faculty']->notifications()->count());
        $this->assertSame(1, $student->notifications()->count());

        // Fixing faculty email allows Registrar resend to queue the email.
        $context['faculty']->forceFill(['email' => 'repaired.faculty@servitech.example'])->save();
        $resent = app(ScheduleRevisionNotificationService::class)->resend($facultyEvent->fresh(), $registrar);
        $this->assertSame(OperationalEvent::ChannelEmail, $resent->channel);
        $this->assertSame(OperationalEvent::StatusPending, $resent->status);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ScheduleRevisionMail::class, fn (ScheduleRevisionMail $mail): bool => $mail->hasTo('repaired.faculty@servitech.example'));

        // Student revision resend never emails students.
        $studentEvent = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeScheduleRevisionEmail)
            ->where('user_id', $student->id)
            ->sole();
        $studentEvent->forceFill(['status' => OperationalEvent::StatusFailed, 'failed_at' => now()])->save();
        $studentResent = app(ScheduleRevisionNotificationService::class)->resend($studentEvent->fresh(), $registrar);
        $this->assertSame(OperationalEvent::ChannelInApp, $studentResent->channel);
        $this->assertSame(OperationalEvent::StatusProcessed, $studentResent->status);
        Mail::assertQueuedCount(1);
    }

    public function test_temporary_faculty_substitution_assigned_replaced_and_ended_queue_school_first_faculty_emails_only(): void
    {
        Mail::fake();

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $context = $this->context();
        $term = $context['term'];
        $term->forceFill([
            'starts_on' => now()->subDays(5)->toDateString(),
            'ends_on' => now()->addDays(60)->toDateString(),
        ])->save();

        $student = $this->activeBinding($context, [$context['meetings'][0]]);
        $firstSub = $this->staff(User::StaffRoleFaculty);
        $secondSub = $this->staff(User::StaffRoleFaculty);
        foreach ([$firstSub, $secondSub] as $sub) {
            FacultyQualification::factory()
                ->for($sub, 'faculty')
                ->for($context['course'])
                ->create(['is_active' => true]);
        }

        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $context['run']->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'source_versions' => [],
            'content_hash' => hash('sha256', 'sub-email-test-'.$term->id),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
        PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => $context['section']->id,
            'scheduling_demand_id' => $context['demand']->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $context['faculty']->id,
            'room_id' => $context['room']->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
            'modality' => TermOffering::ModalityFaceToFace,
            'location_label' => $context['room']->code,
        ]);

        $startsOn = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $endsOn = $startsOn->addDays(3);
        $service = app(ManageFacultySubstitution::class);

        // 1) Assigned -> original faculty + first substitute get queued school-first email; student gets In-App only.
        $created = $service->createBatch(
            version: $version,
            actor: $registrar,
            originalFacultyId: (int) $context['faculty']->id,
            startsOn: $startsOn,
            endsOn: $endsOn,
            reason: 'Medical leave coverage.',
            sectionSubstitutes: [[
                'section_id' => (int) $context['section']->id,
                'substitute_faculty_user_id' => (int) $firstSub->id,
            ]],
        );
        $initial = $created->sole();

        Mail::assertQueued(FacultySubstitutionMail::class, 2);
        Mail::assertQueued(FacultySubstitutionMail::class, function (FacultySubstitutionMail $mail) use ($firstSub): bool {
            if (! $mail->hasTo($firstSub->email) || $mail->eventAction !== FacultySubstitutionMail::ActionAssigned) {
                return false;
            }

            $rendered = $mail->render();
            $this->assertStringContainsString('Substitute teaching assignment', $rendered);
            $this->assertStringContainsString('Open My Schedule', $rendered);
            $this->assertStringContainsString('Office of the Registrar', $rendered);
            $this->assertStringNotContainsString('Hello!', $rendered);
            $this->assertStringNotContainsString('Regards, Laravel', $rendered);
            $this->assertStringNotContainsString('via TALA', $rendered);

            return true;
        });
        Mail::assertQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($context['faculty']->email)
            && $mail->eventAction === FacultySubstitutionMail::ActionAssigned);
        Mail::assertNotQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($student->email));
        $this->assertSame(1, $student->notifications()->count());

        // 2) Replaced -> previous sub, new sub, and original faculty get queued email (+3 = 5 total); student still never emailed.
        $successor = $service->replace(
            substitution: $initial,
            version: $version,
            actor: $registrar,
            newSubstituteFacultyId: (int) $secondSub->id,
            reason: 'First substitute had a conflict.',
        );

        Mail::assertQueued(FacultySubstitutionMail::class, 5);
        Mail::assertQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($firstSub->email)
            && $mail->eventAction === FacultySubstitutionMail::ActionReplaced
            && $mail->recipientRoleInSubstitution === FacultySubstitutionMail::RolePreviousSubstitute);
        Mail::assertQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($secondSub->email)
            && $mail->eventAction === FacultySubstitutionMail::ActionReplaced
            && $mail->recipientRoleInSubstitution === FacultySubstitutionMail::RoleSubstitute);
        Mail::assertQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($context['faculty']->email)
            && $mail->eventAction === FacultySubstitutionMail::ActionReplaced
            && $mail->recipientRoleInSubstitution === FacultySubstitutionMail::RoleOriginal);
        Mail::assertNotQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($student->email));

        // 3) Ended early with invalid email on second substitute -> does NOT roll back ending; original emailed (+1 = 6 total), second sub recorded FAILED.
        $secondSub->forceFill(['email' => 'invalid-email'])->save();
        $ended = $service->endEarly($successor->fresh(), $registrar);
        $this->assertSame(FacultySubstitution::StatusEnded, $ended->status);

        Mail::assertQueued(FacultySubstitutionMail::class, 6);
        Mail::assertQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($context['faculty']->email)
            && $mail->eventAction === FacultySubstitutionMail::ActionEnded);
        Mail::assertNotQueued(FacultySubstitutionMail::class, fn (FacultySubstitutionMail $mail): bool => $mail->hasTo($student->email));

        $failedSubEvent = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeFacultySubstitutionEmail)
            ->where('user_id', $secondSub->id)
            ->where('status', OperationalEvent::StatusFailed)
            ->sole();
        $this->assertSame(OperationalEvent::ChannelEmail, $failedSubEvent->channel);
        $this->assertSame('Recipient email is missing or invalid.', data_get($failedSubEvent->diagnostics, 'reason'));
    }

    public function test_governance_system_events_safely_project_delivery_states(): void
    {
        $superAdmin = $this->staff(User::StaffRoleSystemSuperAdmin);
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $relatedUser = User::factory()->create([
            'first_name' => 'Related',
            'middle_name' => null,
            'last_name' => 'User',
        ]);
        OperationalEvent::factory()->forUser($relatedUser)->create([
            'event_type' => 'schedule_revision_pending',
            'status' => 'PENDING',
        ]);
        OperationalEvent::factory()->forUser($relatedUser)->create([
            'event_type' => 'schedule_revision_processed',
            'status' => 'PROCESSED',
        ]);
        OperationalEvent::factory()->failed()->forUser($relatedUser)->create([
            'event_type' => 'schedule_revision_failed',
        ]);

        Livewire::test(GovernanceAudit::class)
            ->assertOk()
            ->call('setActiveTab', GovernanceEvidenceProjection::SystemEvents)
            ->assertSee((string) $relatedUser->fresh()->name)
            ->assertSee('Schedule Revision Pending')
            ->assertSee('Schedule Revision Processed')
            ->assertSee('Schedule Revision Failed');

        $statuses = collect(
            app(GovernanceEvidenceProjection::class)
                ->paginate(GovernanceEvidenceProjection::SystemEvents, 1, 25, null, [])
                ->items()
        )->keyBy('type')->map(fn (array $row): string => (string) ($row['status'] ?? ''))->all();

        $this->assertSame('Pending', $statuses['Schedule Revision Pending'] ?? null);
        $this->assertSame('Recorded', $statuses['Schedule Revision Processed'] ?? null);
        $this->assertSame('Attention', $statuses['Schedule Revision Failed'] ?? null);
    }

    /** @return array<string, mixed> */
    private function context(int $meetingCount = 1): array
    {
        $this->contextCounter++;
        $term = Term::factory()->create([
            'label' => 'TAL-94D3b Term '.$this->contextCounter,
            'state' => Term::StateActive,
            'default_max_units' => 21.00,
        ]);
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
        $faculty = $this->staff(User::StaffRoleFaculty);
        $room = Room::factory()->create([
            'code' => 'D3B-R'.$this->contextCounter.'A',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $replacementRoom = Room::factory()->create([
            'code' => 'D3B-R'.$this->contextCounter.'B',
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 40,
            'is_active' => true,
        ]);
        $program = Program::factory()->create(['code' => 'D3B'.$this->contextCounter]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['code' => 'D3BC'.$this->contextCounter]);
        $specification = CourseSpecification::factory()->for($course)->create([
            'state' => CourseSpecification::StateActive,
            'allowed_modalities' => [TermOffering::ModalityFaceToFace, TermOffering::ModalityOnline],
            'credit_units' => 3.00,
            'same_faculty_default' => true,
        ]);
        $component = CourseComponent::factory()->for($specification)->create([
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3.00,
            'meeting_pattern' => $meetingCount === 2 ? '2x90' : '1x180',
            'room_type_default' => Room::TypeLectureRoom,
            'required_room_feature_keys' => [],
            'requires_consecutive_block' => false,
            'sequence' => 1,
        ]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($specification, 'courseSpecification')->create([
            'term_type' => $term->type,
            'term_label' => $term->label,
            'sequence' => 1,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => TermOffering::StateScheduled,
            'expected_count' => 30,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'code' => 'D3B-S'.$this->contextCounter,
            'capacity' => 30,
            'state' => Section::StateOpen,
        ]);
        $group = SectionDeliveryGroup::factory()->for($section)->create([
            'name' => 'TAL-94D3b Group '.$this->contextCounter,
            'expected_count' => 30,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        FacultyQualification::factory()->for($faculty, 'faculty')->for($course)->create(['is_active' => true]);
        $demand = SchedulingDemand::factory()
            ->for($offering)
            ->for($component)
            ->for($group)
            ->create([
                'required_duration_minutes' => $meetingCount === 2 ? 90 : 180,
                'meeting_count' => $meetingCount,
                'modality' => TermOffering::ModalityFaceToFace,
                'validation_state' => SchedulingDemand::ValidationReadyForReview,
            ]);
        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => null,
            'input_snapshot' => ['scheduling_demands' => [['scheduling_demand_id' => $demand->id]]],
            'input_hash' => hash('sha256', (string) Str::uuid()),
            'solver_version' => 'tal94d3b-test-solver',
            'published_at' => now()->subDay(),
            'publication_version' => 1,
        ]);
        $meetings = [];

        foreach (range(1, $meetingCount) as $sequence) {
            $meetings[] = SectionMeeting::query()->create([
                'schedule_run_id' => $run->id,
                'scheduling_demand_id' => $demand->id,
                'meeting_sequence' => $sequence,
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'day_of_week' => (($sequence - 1) * 2) + 1,
                'starts_at' => '08:00:00',
                'ends_at' => $meetingCount === 2 ? '09:30:00' : '11:00:00',
                'modality' => TermOffering::ModalityFaceToFace,
                'state' => SectionMeeting::StateActive,
                'published_at' => now()->subDay(),
            ]);
        }

        return compact(
            'term',
            'faculty',
            'room',
            'replacementRoom',
            'program',
            'course',
            'offering',
            'section',
            'group',
            'demand',
            'run',
            'meetings',
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<SectionMeeting>  $meetings
     */
    private function activeBinding(array $context, array $meetings, bool $active = true): User
    {
        $user = $this->staff('student');
        $student = StudentProfile::factory()->for($user)->create(['program_id' => $context['program']->id]);
        $enrollment = Enrollment::factory()
            ->for($student)
            ->for($context['term'])
            ->create([
                'credential_user_id' => $user->id,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'status' => 'officially_enrolled',
            ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $context['offering']->id,
            'section_id' => $context['section']->id,
            'is_current' => $active,
            'status' => $active ? CourseEnrollment::StatusActive : CourseEnrollment::StatusDropped,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);

        return $user;
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return EloquentCollection<int, ScheduleRevisionEvent>
     */
    private function publishPreparedRevision(
        ScheduleGenerationRun $run,
        User $registrar,
        string $changeType,
        array $changes,
        string $reason,
    ): EloquentCollection {
        try {
            return app(PublishedScheduleRevisionService::class)->revise($run, $registrar, $changeType, $changes, $reason);
        } catch (ValidationException $exception) {
            if (! array_key_exists('revision', $exception->errors())) {
                throw $exception;
            }
        }

        $revision = TimetableRevision::query()
            ->where('state', TimetableRevision::StateDraft)
            ->whereHas('sourceVersion', fn ($query) => $query->where('schedule_run_id', $run->id))
            ->latest('id')
            ->firstOrFail();
        $sourceReference = 'timetable-revision:'.$revision->id;

        foreach ($revision->impact_snapshot['affected_registration_case_ids'] ?? [] as $caseId) {
            $case = Enrollment::query()->findOrFail($caseId);
            $opened = RegistrationCaseEvent::query()
                ->where('enrollment_id', $case->id)
                ->where('event_type', 'TimetableRevisionImpactReviewOpened')
                ->where('authority_reference', $sourceReference)
                ->sole();
            app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
                $revision,
                $case,
                $opened,
                $registrar,
                ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement,
                'TAL94D3B-ACK-'.$case->id,
            );
        }

        return app(PublishedScheduleRevisionService::class)->revise($run, $registrar, $changeType, $changes, $reason);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, mixed> */
    private function mailPayload(): array
    {
        return [
            'revision_event_ids' => [1],
            'change_types' => [ScheduleRevisionEvent::ChangeRoom],
            'effective_date' => now()->toDateString(),
            'changes' => [[
                'revision_event_id' => 1,
                'section_meeting_id' => 1,
                'meeting_sequence' => 1,
                'change_type' => ScheduleRevisionEvent::ChangeRoom,
                'change_label' => 'Room Change',
                'course' => 'TEST101',
                'section' => 'TEST-A',
                'before' => [
                    'faculty' => 'Previous Faculty',
                    'room' => 'ROOM-A',
                    'day' => 'Monday',
                    'starts_at' => '08:00',
                    'ends_at' => '11:00',
                    'modality' => TermOffering::ModalityFaceToFace,
                    'state' => SectionMeeting::StateActive,
                ],
                'after' => [
                    'faculty' => 'Previous Faculty',
                    'room' => 'ROOM-B',
                    'day' => 'Monday',
                    'starts_at' => '08:00',
                    'ends_at' => '11:00',
                    'modality' => TermOffering::ModalityFaceToFace,
                    'state' => SectionMeeting::StateActive,
                ],
            ]],
        ];
    }
}
