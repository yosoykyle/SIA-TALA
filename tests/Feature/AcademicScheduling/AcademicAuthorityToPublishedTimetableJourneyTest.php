<?php

namespace Tests\Feature\AcademicScheduling;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Calendar\TermCalendarPackageReadinessService;
use App\Actions\Enrollment\RecordRegistrationSourceImpactReview;
use App\Actions\Integrations\SchedulingSolver\LocalStubSchedulingSolverClient;
use App\Actions\Integrations\SchedulingSolver\SchedulingSolverRequest;
use App\Actions\Scheduling\AdjustCandidateMeeting;
use App\Actions\Scheduling\ConfirmClassOffering;
use App\Actions\Scheduling\FacultyAvailabilityRequestService;
use App\Actions\Scheduling\GenerateSchedulingDemand;
use App\Actions\Scheduling\ReadyTermPlanningProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeadline;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Actions\Scheduling\ResolveTimetableRevisionRegistrationImpact;
use App\Actions\Scheduling\ReviewTimetableCandidate;
use App\Actions\Scheduling\RevisePublishedTimetable;
use App\Actions\Scheduling\ScheduleCloudResultIngestor;
use App\Actions\Scheduling\SchedulePublishService;
use App\Actions\Scheduling\ScheduleReleaseNotificationService;
use App\Actions\Scheduling\ScheduleSolverSnapshotService;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\MyAvailability;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\Programs\ProgramResource;
use App\Mail\ScheduleReleasedMail;
use App\Models\CalendarEvent;
use App\Models\CandidateScheduleRow;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\OperationalEvent;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalItem;
use App\Models\RegistrationProposalVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\TimetableRevision;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AcademicAuthorityToPublishedTimetableJourneyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::query()->firstOrCreate([
            'name' => User::StaffRoleRegistrar,
            'guard_name' => 'web',
        ]);
        Role::query()->firstOrCreate([
            'name' => User::StaffRoleAcademicHead,
            'guard_name' => 'web',
        ]);
        Role::query()->firstOrCreate([
            'name' => User::StaffRoleFaculty,
            'guard_name' => 'web',
        ]);
        Permission::findOrCreate('manage-schedules', 'web');
        Role::findByName(User::StaffRoleRegistrar, 'web')->givePermissionTo('manage-schedules');
    }

    public function test_complete_authority_to_publication_journey_preserves_correction_recovery_and_projections(): void
    {
        Mail::fake();
        config()->set('tala_integrations.scheduling_solver.driver', 'local_stub');
        $registrar = $this->registrar();
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $program = Program::factory()->create();
        $term = Term::factory()->create([
            'state' => Term::StateDraft,
            'default_max_units' => 21,
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create();
        $this->completeCalendar($package);
        app(ActivateTermCalendarPackage::class)->execute($package, $registrar);
        $term->refresh();
        CalendarEvent::factory()->for($term)->create([
            'event_type' => CalendarEvent::TypeWindow,
            'process_key' => 'scheduling',
            'state' => CalendarEvent::StateActive,
            'start_at' => now()->subDay(),
            'end_at' => now()->addMonth(),
        ]);

        $course = Course::factory()->create(['code' => 'S3-JOURNEY']);
        $specification = CourseSpecification::factory()->for($course)->create([
            'state' => CourseSpecification::StateActive,
            'credit_units' => 1,
        ]);
        CourseComponent::factory()->for($specification)->create([
            'weekly_contact_hours' => 1,
            'meeting_pattern' => '1x60',
            'room_type_default' => Room::TypeLectureRoom,
            'required_room_feature_keys' => [],
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'state' => CurriculumVersion::StateActive,
        ]);
        $entry = CurriculumEntry::factory()
            ->for($curriculum)
            ->for($specification, 'courseSpecification')
            ->create([
                'term_type' => $term->type,
                'term_label' => $term->label,
            ]);
        $cohort = TermCohort::factory()->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'confirmed_count' => 20,
        ]);
        $offering = TermOffering::factory()->for($term)->for($entry, 'curriculumEntry')->create([
            'state' => TermOffering::StatePendingScheduling,
            'expected_count' => 20,
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $specification->id,
            'class_reference' => 'SYNTH-S3-CLASS-001',
            'source' => Section::SourceRegular,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'capacity' => 20,
        ]);
        SectionDeliveryGroup::factory()->for($section)->create([
            'expected_count' => 20,
            'state' => SectionDeliveryGroup::StateReady,
        ]);
        $room = Room::factory()->create([
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $replacementRoom = Room::factory()->create([
            'room_type' => Room::TypeLectureRoom,
            'capacity' => 30,
            'is_active' => true,
        ]);
        FacultyQualification::factory()->for($faculty, 'faculty')->for($course)->create(['is_active' => true]);

        app(ConfirmClassOffering::class)->execute($section, $registrar, [$cohort->id => 20]);
        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            $term,
            $faculty,
            $faculty,
            'Available',
            [],
        );
        $demandSummary = app(GenerateSchedulingDemand::class)->forTerm($registrar, $term);

        $this->assertSame(
            1,
            $demandSummary['ready'],
            json_encode(SchedulingDemand::query()->first()?->readiness_findings, JSON_THROW_ON_ERROR),
        );
        $this->assertTrue(app(ReadyTermPlanningProjection::class)->forTerm($term)['ready']);

        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusQueued,
            'requested_by' => $registrar->id,
            'input_snapshot' => ['capture' => 'pending'],
            'input_hash' => hash('sha256', 'slice-3-journey-pending'),
            'solver_version' => 'pending-dispatch',
            'candidate_state' => 'Queued',
        ]);
        $snapshot = app(ScheduleSolverSnapshotService::class)->captureForRun($run);
        $solverResult = app(LocalStubSchedulingSolverClient::class)
            ->solve(new SchedulingSolverRequest($snapshot, 'slice3-journey'))
            ->payload();
        $this->assertSame(ScheduleGenerationRun::ContractVersion, $snapshot['contract_version']);
        $this->assertSame('feasible', $solverResult['solver_status'], json_encode($solverResult['assignments'], JSON_THROW_ON_ERROR));
        $ingestSummary = app(ScheduleCloudResultIngestor::class)->ingest($run, $solverResult);
        $this->assertSame(
            ScheduleGenerationRun::StatusUnderReview,
            $run->fresh()->status,
            json_encode($ingestSummary, JSON_THROW_ON_ERROR),
        );
        $candidate = $run->fresh('candidateRows')->candidateRows->sole();

        $this->assertSame(ScheduleGenerationRun::StatusUnderReview, $run->fresh()->status);

        try {
            app(AdjustCandidateMeeting::class)->execute(
                $candidate,
                $registrar,
                ['day_of_week' => 7],
                'Prove invalid local correction is atomic.',
            );
            $this->fail('An invalid local correction created a successor candidate.');
        } catch (ValidationException) {
            $this->assertSame(1, ScheduleGenerationRun::query()->where('term_id', $term->id)->count());
        }

        $candidateSuccessor = app(AdjustCandidateMeeting::class)->execute(
            $candidate,
            $registrar,
            [
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'day_of_week' => 1,
                'starts_at' => '10:00:00',
                'ends_at' => '11:00:00',
            ],
            'Apply one valid attributable local correction.',
            'SYNTH-CORRECTION-001',
        );
        $this->assertNull($candidateSuccessor->quality_measures);
        $this->assertNull($candidateSuccessor->runtime_ms);
        $this->assertArrayNotHasKey('solver_result', $candidateSuccessor->diagnostics);
        $this->assertSame('LocalAdjustment', $candidateSuccessor->diagnostics['candidate_origin']);
        $this->assertSame('feasible', data_get($candidateSuccessor->diagnostics, 'source_solver_evidence.result.solver_status'));
        $this->assertTrue(data_get($candidateSuccessor->diagnostics, 'current_revalidation.summary.complete'));
        $accepted = app(ReviewTimetableCandidate::class)->accept(
            $candidateSuccessor,
            $registrar,
            'The complete corrected candidate passed Registrar review.',
        );
        $publishedRun = app(SchedulePublishService::class)->publish(
            $accepted,
            $registrar,
            'Publish the reviewed synthetic timetable.',
            authorityReference: null,
        );
        $publishedVersion = PublishedTimetableVersion::query()
            ->where('schedule_run_id', $publishedRun->id)
            ->sole();
        $this->assertNull($publishedVersion->authority_reference);
        $this->assertSame($registrar->id, $publishedVersion->published_by);
        $this->assertNotNull($publishedVersion->published_at);
        $publishedMeeting = $publishedVersion->meetings()->sole();

        $this->assertSame(PublishedTimetableVersion::StatePublished, $publishedVersion->state);
        $this->assertSame($faculty->id, $publishedMeeting->faculty_user_id);
        Mail::assertQueued(ScheduleReleasedMail::class, 1);
        $this->assertSame(1, $faculty->notifications()->count());

        $this->actingAs($registrar)
            ->get(route('timetable.version.print', $publishedVersion))
            ->assertOk()
            ->assertSee('PUBLISHED TIMETABLE')
            ->assertSee('Published version v1')
            ->assertDontSee('TALA-TT-')
            ->assertDontSee('Approval reference')
            ->assertSee('Office of the Registrar')
            ->assertSee('margin: 0.5in', escape: false)
            ->assertDontSee('fi-sidebar');

        $failedDelivery = OperationalEvent::query()
            ->where('related_record_type', PublishedTimetableVersion::class)
            ->where('related_record_id', $publishedVersion->id)
            ->sole();
        $failedDelivery->forceFill([
            'status' => OperationalEvent::StatusFailed,
            'failed_at' => now(),
        ])->save();
        app(ScheduleReleaseNotificationService::class)->resend($failedDelivery, $registrar);
        Mail::assertQueued(ScheduleReleasedMail::class, 2);
        $this->assertSame(OperationalEvent::StatusPending, $failedDelivery->fresh()->status);
        $this->assertSame(1, $faculty->notifications()->count());

        $successorVersion = app(RevisePublishedTimetable::class)->execute(
            $publishedVersion,
            $registrar,
            [$publishedMeeting->id => ['room_id' => $replacementRoom->id]],
            'SYNTH-TIMETABLE-SIGNOFF-002',
            'Move the class after an attributable room correction.',
        );

        $this->assertSame(PublishedTimetableVersion::StateSuperseded, $publishedVersion->fresh()->state);
        $this->assertSame($replacementRoom->id, $successorVersion->meetings->sole()->room_id);
        $this->assertSame($publishedMeeting->id, $successorVersion->meetings->sole()->supersedes_meeting_id);
    }

    public function test_exact_terms_activate_independently_after_failed_first_calendar_readiness(): void
    {
        $registrar = $this->registrar();
        $first = TermCalendarPackage::factory()->create();
        $second = TermCalendarPackage::factory()->create([
            'term_id' => Term::factory()->state(['type' => Term::TypeSecondSemester]),
        ]);

        $readiness = app(TermCalendarPackageReadinessService::class)->for($first);
        $this->assertFalse($readiness['ready']);
        $this->assertContains('teaching_grid_empty', collect($readiness['blockers'])->pluck('code')->all());

        foreach ([$first, $second] as $package) {
            $this->completeCalendar($package);
            app(ActivateTermCalendarPackage::class)->execute($package->fresh(), $registrar);
        }

        $this->assertSame(TermCalendarPackage::StateActive, $first->fresh()->state);
        $this->assertSame(TermCalendarPackage::StateActive, $second->fresh()->state);
        $this->assertSame(Term::StateActive, $first->term->fresh()->state);
        $this->assertSame(Term::StateActive, $second->term->fresh()->state);
    }

    public function test_special_term_never_activates_from_an_invented_default_schedule(): void
    {
        $registrar = $this->registrar();
        $special = TermCalendarPackage::factory()->create([
            'term_id' => Term::factory()->state(['type' => Term::TypeSpecialTerm]),
            'special_term_schedule_basis' => null,
        ]);
        $this->completeCalendar($special);

        try {
            app(ActivateTermCalendarPackage::class)->execute($special->fresh(), $registrar);
            $this->fail('Special Term without its approved schedule basis was activated.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'approved schedule basis',
                implode(' ', $exception->errors()['readiness']),
            );
        }

        $special->update([
            'special_term_schedule_basis' => 'SYNTH-ST-2026 approved class-hour and class-day schedule',
        ]);

        $active = app(ActivateTermCalendarPackage::class)->execute($special->fresh(), $registrar);
        $this->assertSame(TermCalendarPackage::StateActive, $active->state);
    }

    public function test_published_timetable_revision_creates_a_complete_immutable_successor(): void
    {
        $registrar = $this->registrar();
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => $registrar->id,
            'input_snapshot' => ['term_id' => $term->id],
            'input_hash' => hash('sha256', 'immutable-revision-input'),
            'contract_version' => 'legacy-revision-fixture',
            'solver_version' => ScheduleGenerationRun::SolverVersion,
            'model_version' => 'cp-sat-v2',
            'quality_policy' => ScheduleGenerationRun::QualityPolicyLexicographic,
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);
        $version = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'authority_reference' => 'SYNTH-SIGNOFF-001',
            'source_versions' => ['contract_version' => ScheduleGenerationRun::ContractVersion],
            'content_hash' => hash('sha256', 'published-version-one'),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
        $meeting = PublishedTimetableMeeting::query()->create([
            'published_timetable_version_id' => $version->id,
            'section_id' => Section::factory()->create()->id,
            'faculty_user_id' => $faculty->id,
            'room_id' => Room::factory()->create()->id,
            'meeting_sequence' => 1,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:30:00',
            'modality' => 'FACE_TO_FACE',
            'location_label' => 'Room 101',
        ]);
        $section = Section::query()->findOrFail($meeting->section_id);
        $credential = User::factory()->create(['status' => User::StatusActive]);
        $case = Enrollment::factory()->create([
            'credential_user_id' => $credential->id,
            'student_profile_id' => null,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'current_proposal_version_id' => null,
        ]);
        $proposal = RegistrationProposalVersion::factory()->for($case)->create([
            'state' => RegistrationProposalVersion::StateConfirmed,
            'published_timetable_version_id' => $version->id,
            'curriculum_version_id' => $section->termOffering->curriculumEntry->curriculum_version_id,
            'prepared_by' => $registrar->id,
        ]);
        RegistrationProposalItem::factory()->for($proposal, 'proposalVersion')->create([
            'term_offering_id' => $section->term_offering_id,
            'section_id' => $section->id,
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id]);

        $changes = [$meeting->id => ['starts_at' => '10:00:00', 'ends_at' => '11:30:00']];
        try {
            app(RevisePublishedTimetable::class)->execute(
                $version,
                $registrar,
                $changes,
                'SYNTH-SIGNOFF-002',
                'Approved room-conflict correction.',
            );
            $this->fail('A timetable revision with unresolved placement impacts must remain Draft.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('revision', $exception->errors());
        }

        $revision = TimetableRevision::query()->where('source_version_id', $version->id)->sole();
        $opened = RegistrationCaseEvent::query()
            ->where('enrollment_id', $case->id)
            ->where('event_type', 'TimetableRevisionImpactReviewOpened')
            ->where('authority_reference', 'timetable-revision:'.$revision->id)
            ->sole();
        $this->assertSame(TimetableRevision::StateDraft, $revision->state);
        $this->assertSame(PublishedTimetableVersion::StatePublished, $version->fresh()->state);
        $this->assertSame(1, PublishedTimetableVersion::query()->where('term_id', $term->id)->count());

        try {
            app(RecordRegistrationSourceImpactReview::class)->resolve(
                $case,
                $opened,
                $registrar,
                'Retained without validated impact evidence.',
            );
            $this->fail('A timetable impact review was resolved through the generic source-review path.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('impact_review', $exception->errors());
        }

        app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
            $revision,
            $case,
            $opened,
            $registrar,
            ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement,
            'SYNTH-PLACEMENT-ACK-001',
        );
        $successor = app(RevisePublishedTimetable::class)->execute(
            $version,
            $registrar,
            $changes,
            'SYNTH-SIGNOFF-002',
            'Approved room-conflict correction.',
        );

        $this->assertSame(PublishedTimetableVersion::StateSuperseded, $version->fresh()->state);
        $this->assertSame('08:00:00', (string) $meeting->fresh()->starts_at);
        $this->assertSame(2, $successor->version);
        $this->assertSame($version->id, $successor->supersedes_version_id);
        $this->assertSame('10:00:00', (string) $successor->meetings->sole()->starts_at);
        $this->assertSame($meeting->id, $successor->meetings->sole()->supersedes_meeting_id);
        $this->assertDatabaseHas('registration_case_events', [
            'enrollment_id' => $case->id,
            'event_type' => 'TimetableRevisionImpactReviewOpened',
            'authority_reference' => 'timetable-revision:'.$revision->id,
        ]);
        $this->assertSame(1, RegistrationCaseEvent::query()
            ->where('enrollment_id', $case->id)
            ->where('event_type', 'TimetableRevisionImpactReviewOpened')
            ->count());
        $this->assertSame(TimetableRevision::StatePublished, $revision->fresh()->state);
        $this->assertSame($successor->id, $revision->fresh()->successor_version_id);
    }

    public function test_canonical_workbenches_are_connected_and_academic_head_is_read_only(): void
    {
        $registrar = $this->registrar();
        $academicHead = User::factory()->create(['status' => User::StatusActive]);
        $academicHead->assignRole(User::StaffRoleAcademicHead);
        $term = Term::factory()->create();
        $program = Program::factory()->create(['code' => 'S3-WB', 'name' => 'Workbench Program']);

        Livewire::actingAs($registrar)
            ->test(CatalogCurriculaWorkbench::class)
            ->assertNoRedirect()
            ->assertSee('Workbench Program')
            ->assertSee(ProgramResource::getUrl('view', ['record' => $program]));

        $termPlanning = Livewire::actingAs($registrar)
            ->test(TermTimetable::class, ['termId' => $term->id])
            ->assertSet('termId', $term->id)
            ->assertSee('Timetable')
            ->assertSeeHtml(e(TermCalendar::getUrl(['termId' => $term->id])));

        // Activate calendar to unlock Step 2 and verify direct TermClasses navigation link + default cohorts view.
        TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id])
            ->assertSeeHtml(e(TermClasses::getUrl(['termId' => $term->id])));
        Livewire::actingAs($registrar)
            ->test(TermClasses::class, ['termId' => $term->id])
            ->assertSeeHtml(e(TermClasses::getUrl(['termId' => $term->id, 'classesView' => 'cohorts'])));

        foreach ([TermCalendar::class, TermClasses::class, TermResources::class, TermTimetable::class] as $destination) {
            Livewire::actingAs($academicHead)
                ->test($destination, ['termId' => $term->id])
                ->assertSet('termId', $term->id)
                ->assertViewHas('readOnly', true);
        }
        Livewire::actingAs($academicHead)
            ->test(TermCalendar::class, ['termId' => $term->id])
            ->assertActionHidden('saveAndActivateCalendar')
            ->assertActionDoesNotExist('recordCalendarPackage')
            ->assertActionDoesNotExist('activateCalendarPackage');

        $this->assertSame(
            ['class' => 'tala-term-planning-page'],
            $termPlanning->instance()->getExtraBodyAttributes(),
        );

        Livewire::actingAs($academicHead)
            ->test(CatalogCurriculaWorkbench::class, ['programId' => $program->id, 'oversightTermId' => $term->id])
            ->assertRedirect(ProgramResource::getUrl('view', ['record' => $program, 'oversightTermId' => $term->id]));
    }

    public function test_timetable_impact_records_system_sources_for_changed_and_cancelled_outcomes(): void
    {
        $registrar = $this->registrar();
        $term = Term::factory()->create();
        $version = PublishedTimetableVersion::factory()->for($term)->create();
        $case = Enrollment::factory()->for($term)->create();
        $section = Section::factory()->create();
        $revision = TimetableRevision::factory()->for($version, 'sourceVersion')->create([
            'term_id' => $term->id,
            'impact_snapshot' => ['affected_registration_case_ids' => [$case->id], 'changed_section_ids' => [$section->id]],
            'changes_snapshot' => [],
        ]);
        $opened = RegistrationCaseEvent::factory()->for($case)->create([
            'event_type' => 'TimetableRevisionImpactReviewOpened',
            'authority_reference' => 'timetable-revision:'.$revision->id,
            'recorded_at' => now()->subMinute(),
        ]);
        $proposal = RegistrationProposalVersion::factory()->for($case)->create([
            'created_at' => now(),
            'prepared_at' => now(),
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id]);

        try {
            app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
                $revision,
                $case,
                $opened,
                $registrar,
                ResolveTimetableRevisionRegistrationImpact::OutcomeRetainedWithAcknowledgement,
                '',
            );
            $this->fail('Retaining the placement requires acknowledgement evidence for the changed meeting facts.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('evidence_reference', $exception->errors());
        }

        $changed = app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
            $revision,
            $case,
            $opened,
            $registrar,
            ResolveTimetableRevisionRegistrationImpact::OutcomeRegistrationChanged,
            '',
        );
        $this->assertSame('registration-proposal:'.$proposal->id, json_decode($changed->reason, true)['evidence_reference']);

        $cancelledCase = Enrollment::factory()->for($term)->create([
            'canonical_outcome' => Enrollment::OutcomeCancelledByRegistrar,
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);
        $cancelledRevision = TimetableRevision::factory()->for($version, 'sourceVersion')->create([
            'term_id' => $term->id,
            'impact_snapshot' => ['affected_registration_case_ids' => [$cancelledCase->id], 'changed_section_ids' => [$section->id]],
            'changes_snapshot' => [],
        ]);
        $cancelledOpened = RegistrationCaseEvent::factory()->for($cancelledCase)->create([
            'event_type' => 'TimetableRevisionImpactReviewOpened',
            'authority_reference' => 'timetable-revision:'.$cancelledRevision->id,
            'recorded_at' => now()->subMinute(),
        ]);
        $cancellation = RegistrationCaseEvent::factory()->for($cancelledCase)->create([
            'sequence' => 2,
            'event_type' => Enrollment::OutcomeCancelledByRegistrar,
            'from_outcome' => Enrollment::OutcomeInProgress,
            'to_outcome' => Enrollment::OutcomeCancelledByRegistrar,
            'recorded_at' => now(),
        ]);
        $cancelled = app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
            $cancelledRevision,
            $cancelledCase,
            $cancelledOpened,
            $registrar,
            ResolveTimetableRevisionRegistrationImpact::OutcomeCaseCancelled,
            '',
        );
        $this->assertSame('registration-case-event:'.$cancellation->id, json_decode($cancelled->reason, true)['evidence_reference']);

        $foreignCase = Enrollment::factory()->for($term)->create();
        $foreignOpened = RegistrationCaseEvent::factory()->for($foreignCase)->create([
            'event_type' => 'TimetableRevisionImpactReviewOpened',
            'authority_reference' => 'timetable-revision:'.$revision->id,
        ]);
        try {
            app(ResolveTimetableRevisionRegistrationImpact::class)->execute(
                $revision,
                $case,
                $foreignOpened,
                $registrar,
                ResolveTimetableRevisionRegistrationImpact::OutcomeRegistrationChanged,
                '',
            );
            $this->fail('A foreign review event must not resolve this case.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('impact_review', $exception->errors());
        }
        $this->assertSame(1, $case->registrationEvents()->where('event_type', 'TimetableRevisionImpactReviewResolved')->count());
    }

    public function test_term_planning_resolves_default_term_directly_and_rejects_invalid_term_id(): void
    {
        $registrar = $this->registrar();
        $today = now();
        $first = Term::factory()->create([
            'label' => 'First Term',
            'state' => Term::StateActive,
            'starts_on' => $today->copy()->subMonths(6)->toDateString(),
            'ends_on' => $today->copy()->subDays(10)->toDateString(),
        ]);
        TermCalendarPackage::factory()->create([
            'term_id' => $first->id,
            'state' => TermCalendarPackage::StateActive,
        ]);

        Livewire::actingAs($registrar)
            ->test(TermOverview::class)
            ->assertSeeHtml('href="'.e(TermOverview::getUrl(['academicYearId' => $first->academic_year_id])).'"');

        Livewire::withQueryParams(['academicYearId' => $first->academic_year_id])
            ->actingAs($registrar)
            ->test(TermOverview::class)
            ->assertSeeHtml('href="'.e(TermCalendar::getUrl(['termId' => $first->id])).'"');

        Livewire::actingAs($registrar)
            ->test(TermCalendar::class)
            ->assertSet('termId', $first->id);

        $second = Term::factory()->create([
            'label' => 'Second Term',
            'state' => Term::StateActive,
            'starts_on' => $today->copy()->subDays(5)->toDateString(),
            'ends_on' => $today->copy()->addMonths(4)->toDateString(),
        ]);
        TermCalendarPackage::factory()->create([
            'term_id' => $second->id,
            'state' => TermCalendarPackage::StateActive,
        ]);

        Livewire::withQueryParams([])
            ->actingAs($registrar)
            ->test(TermOverview::class)
            ->assertSeeHtml('href="'.e(TermOverview::getUrl(['academicYearId' => $second->academic_year_id])).'"');

        Livewire::withQueryParams(['academicYearId' => $second->academic_year_id])
            ->actingAs($registrar)
            ->test(TermOverview::class)
            ->assertSeeHtml('href="'.e(TermCalendar::getUrl(['termId' => $second->id])).'"');

        Livewire::actingAs($registrar)
            ->test(TermCalendar::class)
            ->assertSet('termId', $second->id);

        Livewire::withQueryParams(['termId' => 999999])
            ->actingAs($registrar)
            ->test(TermOverview::class)
            ->assertStatus(404);
    }

    public function test_candidate_acceptance_and_rejection_are_attributable_non_official_decisions(): void
    {
        $registrar = $this->registrar();
        $term = Term::factory()->create();
        $accepted = $this->candidateRun($term, 'accepted-candidate');

        $accepted = app(ReviewTimetableCandidate::class)->accept(
            $accepted,
            $registrar,
            'Registrar reviewed complete coverage and current validation evidence.',
        );

        $this->assertSame('Accepted', $accepted->candidate_state);
        $this->assertSame(ScheduleGenerationRun::StatusUnderReview, $accepted->status);
        $this->assertSame($registrar->id, $accepted->candidate_reviewed_by);
        $this->assertNull($accepted->published_at);

        $rejected = $this->candidateRun($term, 'rejected-candidate');
        $rejected = app(ReviewTimetableCandidate::class)->reject(
            $rejected,
            $registrar,
            'Candidate quality evidence requires a new generation request.',
        );

        $this->assertSame('Rejected', $rejected->candidate_state);
        $this->assertSame(ScheduleGenerationRun::StatusBlocked, $rejected->status);
        $this->assertNull($rejected->published_at);
    }

    public function test_coordinated_slice_three_fixture_materializes_the_actual_synthetic_workload(): void
    {
        $exitCode = Artisan::call('acceptance:seed-client-baseline');
        $output = Artisan::output();

        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        $this->assertStringContainsString('students=47', $output);
        $this->assertStringContainsString('scheduling_demands=54', $output);
        $this->assertSame(47, StudentProfile::query()->count());
        $this->assertSame(6, StudentProfile::query()
            ->pluck('student_number')
            ->map(fn (string $number): string => implode('-', array_slice(explode('-', $number), 0, 2)))
            ->unique()
            ->count());
        $this->assertSame(9, User::role(User::StaffRoleFaculty)->count());
        $this->assertSame(10, Room::query()->where('is_active', true)->count());
        $this->assertSame(54, SchedulingDemand::query()->count());
    }

    public function test_late_faculty_availability_correction_is_attributable_and_stales_the_candidate(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);
        $run = ScheduleGenerationRun::factory()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'candidate_state' => 'UnderReview',
        ]);

        $otherFaculty = User::factory()->create(['status' => User::StatusActive]);
        $otherFaculty->assignRole(User::StaffRoleFaculty);

        try {
            app(RecordFacultyAvailabilityDeclaration::class)->execute(
                $term,
                $faculty,
                $otherFaculty,
                'Available',
                [],
            );
            $this->fail('A different Faculty user impersonated another Faculty availability declaration.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        try {
            app(RecordFacultyAvailabilityDeclaration::class)->execute(
                $term,
                $faculty,
                $this->registrar(),
                'Available',
                [],
            );
            $this->fail('Registrar availability edit without correction_reason was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('correction_reason', $exception->errors());
        }

        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            $term,
            $faculty,
            $faculty,
            'Available',
            [
                ['day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '11:00'],
                ['day_of_week' => 1, 'starts_at' => '08:00', 'ends_at' => '09:00'],
                ['day_of_week' => 1, 'starts_at' => '08:00', 'ends_at' => '09:00'],
            ],
        );

        $this->assertEquals([
            ['day_of_week' => 1, 'starts_at' => '08:00:00', 'ends_at' => '09:00:00'],
            ['day_of_week' => 2, 'starts_at' => '10:00:00', 'ends_at' => '11:00:00'],
        ], FacultyAvailabilityDeclaration::query()
            ->where('term_id', $term->id)
            ->where('faculty_user_id', $faculty->id)
            ->latest('version')
            ->firstOrFail()
            ->hard_unavailability);

        try {
            app(RecordFacultyAvailabilityDeclaration::class)->execute(
                $term,
                $faculty,
                $faculty,
                'Available',
                [],
            );
            $this->fail('A later Faculty declaration was accepted without an attributable reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('correction_reason', $exception->errors());
        }

        $corrected = app(RecordFacultyAvailabilityDeclaration::class)->execute(
            $term,
            $faculty,
            $faculty,
            'Available',
            [],
            'Faculty confirmed the earlier conflict was removed.',
        );

        $this->assertSame(2, $corrected->version);
        $this->assertSame('Faculty confirmed the earlier conflict was removed.', $corrected->correction_reason);
        $this->assertSame('Stale', $run->fresh()->candidate_state);
    }

    public function test_faculty_owns_the_native_exact_term_availability_journey(): void
    {
        Mail::fake();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->create([
            'term_id' => $term->id,
            'state' => TermCalendarPackage::StateActive,
        ]);
        TermTeachingGridRow::factory()->for($package, 'package')->create([
            'day_of_week' => 3,
            'starts_at' => '07:00:00',
            'ends_at' => '19:00:00',
            'breaks' => [],
        ]);
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);
        $registrar = $this->registrar();
        app(RecordFacultyAvailabilityDeadline::class)->execute($term, $registrar, now()->addWeeks(2)->format('Y-m-d 09:00:00'), 'Approved availability deadline', null, 0);

        $requests = app(FacultyAvailabilityRequestService::class)->request($package, [$faculty->id], $registrar);
        app(FacultyAvailabilityRequestService::class)->request($package, [$faculty->id], $registrar);

        $this->assertCount(1, $requests);
        $this->assertSame(1, OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeFacultyAvailabilityRequestedEmail)
            ->where('related_record_type', TermCalendarPackage::class)
            ->where('related_record_id', $package->id)
            ->where('user_id', $faculty->id)
            ->count());
        Mail::assertNothingQueued();
        $this->assertGreaterThanOrEqual(1, $faculty->notifications()->count());

        Livewire::actingAs($faculty)
            ->test(MyAvailability::class, ['termId' => $term->id])
            ->assertSet('termId', $term->id)
            ->set('availabilityMode', FacultyAvailabilityDeclaration::ModeWindows)
            ->call('toggleDay', 3)
            ->set('dayWindows.3.0.start_time', '13:00')
            ->set('dayWindows.3.0.end_time', '15:00')
            ->call('saveAvailability')
            ->assertHasNoErrors()
            ->assertNotified('Availability response saved')
            ->assertSee('Wednesday')
            ->assertSee('2 hours/week across 1 day')
            ->assertSee('Save changes')
            ->assertSee('What changed?');

        $this->assertDatabaseHas('faculty_availability_declarations', [
            'term_id' => $term->id,
            'faculty_user_id' => $faculty->id,
            'version' => 1,
        ]);

        $request = $requests->sole();
        $request->forceFill(['status' => OperationalEvent::StatusFailed])->save();
        app(FacultyAvailabilityRequestService::class)->resend($request, $registrar);
        Mail::assertNothingQueued();
        $this->assertSame(OperationalEvent::StatusProcessed, $request->fresh()->status);

        $this->actingAs($registrar);
        $this->assertFalse(MyAvailability::canAccess());
    }

    public function test_successful_faculty_availability_request_records_transport_evidence(): void
    {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->create([
            'term_id' => $term->id,
            'state' => TermCalendarPackage::StateActive,
        ]);
        $faculty = User::factory()->create(['status' => User::StatusActive]);
        $faculty->assignRole(User::StaffRoleFaculty);
        $registrar = $this->registrar();
        app(RecordFacultyAvailabilityDeadline::class)->execute($term, $registrar, now()->addWeeks(2)->format('Y-m-d 09:00:00'), 'Approved availability deadline', null, 0);

        $event = app(FacultyAvailabilityRequestService::class)
            ->request($package, [$faculty->id], $registrar)
            ->sole()
            ->fresh();

        $this->assertSame(OperationalEvent::ChannelInApp, $event->channel);
        $this->assertSame(OperationalEvent::StatusProcessed, $event->status);
        $this->assertNotNull($event->sent_at);
        $this->assertSame(1, $faculty->notifications()->count());
    }

    private function registrar(): User
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $registrar->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $registrar->saveAppAuthenticationRecoveryCodes(['timetable-registrar-code']);

        return $registrar;
    }

    private function completeCalendar(TermCalendarPackage $package): void
    {
        $ayStart = now()->startOfMonth()->subMonth()->toDateString();
        $ayEnd = now()->startOfMonth()->addMonths(10)->toDateString();
        $termStart = now()->startOfMonth()->toDateString();
        $termEnd = now()->startOfMonth()->addMonths(4)->toDateString();

        $package->loadMissing('term.academicYear');
        if ($package->term?->academicYear !== null) {
            $package->term->academicYear->forceFill([
                'starts_on' => $ayStart,
                'ends_on' => $ayEnd,
            ])->save();
        }
        if ($package->term !== null) {
            $package->term->forceFill([
                'starts_on' => $termStart,
                'ends_on' => $termEnd,
            ])->save();
        }
        $package->forceFill([
            'administrative_starts_on' => $termStart,
            'administrative_ends_on' => $termEnd,
            'classes_start_on' => now()->startOfMonth()->addDays(5)->toDateString(),
            'classes_end_on' => now()->startOfMonth()->addMonths(3)->toDateString(),
        ])->save();

        foreach (['Enrollment', 'ExaminationPeriod', 'GradeEntry'] as $index => $windowType) {
            TermCalendarWindow::factory()->for($package, 'package')->create([
                'window_type' => $windowType,
                'opens_on' => now()->addDays($index)->toDateString(),
                'closes_on' => now()->addDays($index + 10)->toDateString(),
            ]);
        }

        TermTeachingGridRow::factory()->for($package, 'package')->create();
    }

    private function candidateRun(Term $term, string $key): ScheduleGenerationRun
    {
        $demand = SchedulingDemand::factory()->create();
        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusUnderReview,
            'input_snapshot' => ['contract_version' => ScheduleGenerationRun::ContractVersion],
            'input_hash' => hash('sha256', $key),
            'contract_version' => ScheduleGenerationRun::ContractVersion,
            'solver_version' => ScheduleGenerationRun::SolverVersion,
            'quality_policy' => ScheduleGenerationRun::QualityPolicyLexicographic,
            'candidate_key' => $key,
            'candidate_version' => 1,
            'candidate_state' => 'UnderReview',
        ]);
        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $run->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => User::factory()->create()->id,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '09:00:00',
            'status' => CandidateScheduleRow::StatusOk,
        ]);

        return $run;
    }
}
