<?php

namespace Tests\Feature\Academics;

use App\Actions\Academics\CumulativeGwaProjection;
use App\Actions\Academics\RecordExternalCompetencyResult;
use App\Actions\Completion\CompletionReadinessProjection;
use App\Actions\Completion\CorrectDegreeConferral;
use App\Actions\Completion\IssueTranscript;
use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Completion\RecordDegreeConferral;
use App\Actions\Completion\RecordTranscriptRequest;
use App\Actions\Completion\ReplaceTranscript;
use App\Actions\Completion\TranscriptPreview;
use App\Actions\Completion\VoidTranscript;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\DegreeConferral;
use App\Models\Enrollment;
use App\Models\ExternalCompetencyRequirement;
use App\Models\ExternalCompetencyResult;
use App\Models\GraduationApplication;
use App\Models\OperationalEvent;
use App\Models\ProgramShiftCreditEntry;
use App\Models\RegistrationCreditEvaluation;
use App\Models\RegistrationCreditLine;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\TranscriptIssuanceEvent;
use App\Models\TranscriptRequest;
use App\Models\TranscriptSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

class CompletionToStandardTorJourneyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2028-07-15 10:00:00', 'Asia/Manila'));

        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());
        foreach (['student', User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleAcademicHead] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        config([
            'institution.address' => 'Synthetic Servitech Campus, Philippines',
            'institution.public.support_phone' => '0947 737 9208',
        ]);
        Mail::fake();
    }

    #[Test]
    public function readiness_and_conferral_use_current_attributable_sources_without_application(): void
    {
        $fixture = $this->fixture();
        $studentUser = $fixture['student']->user;
        $studentUser->assignRole('student');
        $projection = app(CompletionReadinessProjection::class)->forStudent($fixture['student']);

        $this->assertSame(CompletionReadinessProjection::AwaitingResultsOrClearance, $projection['state']);
        $this->assertSame('Registrar and Faculty', $projection['blockers'][0]['owner']);

        ExternalCompetencyRequirement::factory()->create([
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'treatment' => ExternalCompetencyRequirement::TreatmentTrackedOnly,
            'state' => 'ACTIVE',
        ]);
        $this->releaseResult($fixture, '2.00');
        $this->assertSame(CompletionReadinessProjection::ReadyForConferral, app(CompletionReadinessProjection::class)->forStudent($fixture['student'])['state']);

        $required = ExternalCompetencyRequirement::factory()->create([
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'qualification_label' => 'Synthetic graduation requirement',
            'treatment' => ExternalCompetencyRequirement::TreatmentCompletionRequired,
            'state' => 'ACTIVE',
        ]);
        $blocked = app(CompletionReadinessProjection::class)->forStudent($fixture['student']);
        $this->assertSame(CompletionReadinessProjection::NotEligible, $blocked['state']);
        $this->assertSame(["external-competency:{$required->id}:not-competent"], array_column($blocked['blockers'], 'code'));
        app(RecordExternalCompetencyResult::class)->execute(
            $required,
            $fixture['student'],
            ExternalCompetencyResult::OutcomeCompetent,
            'SYNTH-COMPETENCY-EVIDENCE',
            'SYNTH-COMPETENCY-AUTHORITY',
            today(),
            $fixture['registrar'],
        );

        $this->assertNull(app(CompletionReadinessProjection::class)->forStudent($fixture['student'])['application']);

        $this->assertSame(CompletionReadinessProjection::ReadyForConferral, app(CompletionReadinessProjection::class)->forStudent($fixture['student'])['state']);
        $this->assertDatabaseCount('degree_conferrals', 0);
        $this->assertDatabaseMissing('student_lifecycle_changes', ['student_profile_id' => $fixture['student']->id, 'type' => 'COMPLETION']);

        $conferral = app(RecordDegreeConferral::class)->execute(
            $fixture['student'],
            $fixture['registrar'],
            'Bachelor of Science in Information Technology',
            '2028-06-30',
            'SYNTH-CONFERRAL-AUTHORITY',
        );
        $this->assertSame($conferral->id, app(RecordDegreeConferral::class)->execute(
            $fixture['student'],
            $fixture['registrar'],
            'Bachelor of Science in Information Technology',
            '2028-06-30',
            'SYNTH-CONFERRAL-AUTHORITY',
        )->id);
        $this->assertSame(StudentProfile::LifecycleCompleted, $fixture['student']->fresh()->lifecycle_status);
        $this->assertSame(CompletionReadinessProjection::Conferred, app(CompletionReadinessProjection::class)->forStudent($fixture['student'])['state']);
        $this->assertDatabaseCount('degree_conferrals', 1);
        $this->assertDatabaseHas('student_lifecycle_changes', [
            'student_profile_id' => $fixture['student']->id,
            'type' => 'COMPLETION',
        ]);
        $this->assertSame(0, OperationalEvent::query()
            ->where('related_record_type', GraduationApplication::class)
            ->count());
        $conferralEvent = OperationalEvent::query()
            ->where('related_record_type', DegreeConferral::class)
            ->sole();
        $this->assertSame(OperationalEvent::TypeConferralRecordedEmail, $conferralEvent->event_type);
        $this->assertSame(OperationalEvent::ChannelInApp, $conferralEvent->channel);
        $this->assertSame(OperationalEvent::StatusProcessed, $conferralEvent->status);
        $this->assertFalse(str_contains((string) data_get($conferralEvent->payload, 'change_label'), 'Bachelor'));
        $this->assertFalse(str_contains((string) data_get($conferralEvent->payload, 'change_label'), '2.00'));
        Mail::assertNothingQueued();
    }

    #[Test]
    public function tor_request_restriction_preview_issuance_void_and_replacement_are_request_bound(): void
    {
        $fixture = $this->fixture();
        $fixture['student']->user->assignRole('student');
        $tracked = ExternalCompetencyRequirement::factory()->create([
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'qualification_label' => 'Synthetic TOR exclusion qualification',
            'state' => 'ACTIVE',
        ]);
        app(RecordExternalCompetencyResult::class)->execute(
            $tracked, $fixture['student'], ExternalCompetencyResult::OutcomeCompetent,
            'SYNTHETIC PRIVATE TOR EXCLUSION EVIDENCE', 'SYNTHETIC APPROVAL', today(), $fixture['registrar'],
        );
        $creditedSpecification = CourseSpecification::factory()->create([
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $creditedEntry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'course_specification_id' => $creditedSpecification->id,
        ]);
        $creditAuthority = StudentLifecycleChange::factory()->create([
            'student_profile_id' => $fixture['student']->id,
            'term_id' => $fixture['term']->id,
            'type' => StudentLifecycleChange::TypeProgramShift,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        ProgramShiftCreditEntry::factory()->create([
            'student_lifecycle_change_id' => $creditAuthority->id,
            'curriculum_entry_id' => $creditedEntry->id,
            'treatment' => ProgramShiftCreditEntry::TreatmentAccepted,
            'state' => ProgramShiftCreditEntry::StateRecorded,
            'numeric_grade' => '2.25',
        ]);
        $this->releaseResult($fixture, '1.75');
        $conferral = app(RecordDegreeConferral::class)->execute(
            $fixture['student'], $fixture['registrar'], 'Bachelor of Science in Information Technology',
            '2028-06-30', 'SYNTH-CONFERRAL-AUTHORITY',
        );
        $request = app(RecordTranscriptRequest::class)->execute(
            $conferral,
            $fixture['registrar'],
            'EXT-TOR-0001',
            '2028-07-01',
            'Synthetic Registrar',
            'College Registrar',
            TranscriptRequest::SealPlacementInstruction,
            sealPlacementInstruction: 'Apply the controlled seal in the marked certification area.',
        );

        $this->assertSame('2028-07-31', $request->due_on->toDateString());
        $restriction = app(OfficialOutputRestrictionService::class)->record($fixture['student'], $fixture['accounting'], 'Recorded TOR output restriction');
        try {
            app(IssueTranscript::class)->execute($request, $fixture['registrar'], 'SYNTH-ISSUANCE-AUTHORITY');
            $this->fail('Issuance must fail before the exact preview is reviewed.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('transcript_snapshots', 0);
            $this->assertDatabaseCount('transcript_issuance_events', 0);
        }

        app(OfficialOutputRestrictionService::class)->resolve($restriction, $fixture['accounting'], 'Actual restriction resolved.');
        $this->assertCount(0, app(OfficialOutputRestrictionService::class)->activeFor($fixture['student']));

        config(['institution.address' => null]);
        try {
            app(IssueTranscript::class)->execute($request, $fixture['registrar'], 'SYNTH-ISSUANCE-AUTHORITY');
            $this->fail('Rendering failure must not create an official transcript artifact.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('transcript_snapshots', 0);
            $this->assertDatabaseCount('transcript_issuance_events', 0);
        }
        config(['institution.address' => 'Synthetic Servitech Campus, Philippines']);

        $preview = $this->actingAs($fixture['registrar'])->get(route('transcripts.preview', $request));
        $preview->assertOk()
            ->assertSee('PREVIEW')
            ->assertSee('EXT-TOR-0001')
            ->assertSee('1.75')
            ->assertSee('Attempt 1')
            ->assertSee('Approved credit/equivalency')
            ->assertSee('term units')
            ->assertSee('cumulative earned units')
            ->assertSee('TALA-GEN-')
            ->assertSee('size: A4 portrait', escape: false)
            ->assertDontSee('Cumulative GWA')
            ->assertDontSee('LRN')
            ->assertDontSee('Raw score')
            ->assertDontSee('Faculty')
            ->assertDontSee('Schedule')
            ->assertDontSee('Financial');
        $this->assertDatabaseCount('transcript_issuance_events', 0);

        try {
            app(IssueTranscript::class)->execute(
                $request,
                $fixture['registrar'],
                'SYNTH-ISSUANCE-AUTHORITY',
                'STALE-PREVIEW-CONFIRMATION',
            );
            $this->fail('A stale preview confirmation must create no official transcript artifact.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('transcript_snapshots', 0);
            $this->assertDatabaseCount('transcript_issuance_events', 0);
        }

        $snapshot = app(IssueTranscript::class)->execute($request, $fixture['registrar'], 'SYNTH-ISSUANCE-AUTHORITY');
        $this->assertSame($snapshot->id, app(IssueTranscript::class)->execute($request, $fixture['registrar'], 'SYNTH-ISSUANCE-AUTHORITY')->id);
        $this->assertDatabaseCount('transcript_snapshots', 1);
        $this->assertDatabaseCount('transcript_issuance_events', 1);
        $this->assertSame($snapshot->reference, data_get($snapshot->content, 'document.reference'));
        $this->assertStringNotContainsString($tracked->qualification_label, json_encode($snapshot->content, JSON_THROW_ON_ERROR));
        $this->assertSame(
            'TALA-GEN-'.strtoupper(substr($snapshot->source_fingerprint, 0, 16)),
            data_get($snapshot->content, 'document.generation_reference'),
        );
        $this->assertDatabaseHas('output_access_logs', [
            'source_record_type' => TranscriptSnapshot::class,
            'source_record_id' => $snapshot->id,
            'action' => 'issued',
        ]);

        $this->actingAs($fixture['student']->user)->get(route('transcript-snapshots.show', $snapshot))->assertForbidden();
        $this->actingAs($fixture['registrar'])->get(route('transcript-snapshots.show', $snapshot))
            ->assertOk()->assertSee($snapshot->reference)->assertSee('ISSUED');

        try {
            app(ReplaceTranscript::class)->execute($snapshot, $fixture['registrar'], 'SYNTH-REPLACEMENT-AUTHORITY', 'Replacement before void is forbidden.');
            $this->fail('Replacement must require a recorded void predecessor.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('transcript_snapshots', 1);
        }

        $void = app(VoidTranscript::class)->execute($snapshot, $fixture['registrar'], 'SYNTH-VOID-AUTHORITY', 'Incorrect signatory placement.');
        $this->actingAs($fixture['registrar'])->get(route('transcripts.preview', [
            'transcriptRequest' => $request,
            'operation' => 'replacement',
            'predecessor' => $snapshot->id,
        ]))->assertOk();
        $replacement = app(ReplaceTranscript::class)->execute($snapshot, $fixture['registrar'], 'SYNTH-REPLACEMENT-AUTHORITY', 'Issue the corrected successor.');
        $this->assertSame($snapshot->id, $replacement->supersedes_snapshot_id);
        $this->assertSame($void->id, TranscriptIssuanceEvent::query()->where('transcript_snapshot_id', $replacement->id)->sole()->predecessor_event_id);
        $this->assertSame(2, TranscriptSnapshot::query()->count());

        $corrected = app(CorrectDegreeConferral::class)->execute(
            $conferral,
            $fixture['registrar'],
            'Bachelor of Science in Information Systems',
            '2028-07-02',
            'SYNTH-CONFERRAL-CORRECTION-AUTHORITY',
            'Correct the externally authorized degree title and date.',
        );
        $this->assertSame($conferral->id, $corrected->supersedes_conferral_id);
        $this->assertSame(2, TranscriptIssuanceEvent::query()->where('type', TranscriptIssuanceEvent::TypeSuperseded)->count());
        try {
            app(RecordTranscriptRequest::class)->execute(
                $conferral,
                $fixture['registrar'],
                'EXT-TOR-STALE',
                '2028-07-03',
                'Synthetic Registrar',
                'College Registrar',
                TranscriptRequest::SealPlacementInstruction,
                sealPlacementInstruction: 'Apply the controlled seal in the marked certification area.',
            );
            $this->fail('A superseded conferral must not accept a new TOR request.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('transcript_requests', ['external_request_reference' => 'EXT-TOR-STALE']);
        }
    }

    #[Test]
    public function tor_lists_transfer_credits_with_the_recorded_tor_grade_while_the_gwa_ignores_them(): void
    {
        $fixture = $this->fixture();
        $creditedEntry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'course_specification_id' => CourseSpecification::factory()->create([
                'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
                'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            ])->id,
        ]);
        $evaluation = RegistrationCreditEvaluation::factory()->create([
            'enrollment_id' => Enrollment::query()->where('student_profile_id', $fixture['student']->id)->sole()->id,
            'curriculum_version_id' => $fixture['student']->curriculum_version_id,
            'credited_curriculum_entry_ids' => [$creditedEntry->id],
        ]);
        RegistrationCreditLine::factory()->create([
            'registration_credit_evaluation_id' => $evaluation->id, 'curriculum_entry_id' => $creditedEntry->id,
            'source_course_code' => 'MATH 1', 'tor_grade' => '1.25',
        ]);
        $this->releaseResult($fixture, '2.00');
        $conferral = app(RecordDegreeConferral::class)->execute(
            $fixture['student'], $fixture['registrar'], 'Bachelor of Science in Information Technology',
            '2028-06-30', 'SYNTH-CONFERRAL-AUTHORITY',
        );
        $request = app(RecordTranscriptRequest::class)->execute(
            $conferral, $fixture['registrar'], 'EXT-TOR-TRANSFER', '2028-07-01', 'Synthetic Registrar', 'College Registrar',
            TranscriptRequest::SealPlacementInstruction, sealPlacementInstruction: 'Apply the controlled seal in the marked certification area.',
        );

        $transferRow = collect(app(TranscriptPreview::class)->forRequest($request)['academic_years'])->flatten(1)
            ->firstWhere('attempt_or_credit', 'Transfer credit');
        $this->assertSame(
            [$creditedEntry->courseSpecification->course->code, '1.25', 'Transfer credit from MATH 1', $fixture['term']->label],
            [$transferRow['course_code'], $transferRow['result'], $transferRow['remarks'], $transferRow['term']],
        );
        $this->assertSame('2.00', app(CumulativeGwaProjection::class)->forStudent($fixture['student'])['value']);
    }

    /** @return array{registrar: User, accounting: User, faculty: User, student: StudentProfile, term: Term, section: Section} */
    private function fixture(): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);
        Role::query()->firstOrCreate(['name' => User::StaffRoleFaculty, 'guard_name' => 'web']);
        $faculty->assignRole(User::StaffRoleFaculty);
        $term = Term::factory()->create([
            'starts_on' => '2028-01-08',
            'ends_on' => '2028-05-31',
            'state' => Term::StateActive,
        ]);
        $student = StudentProfile::factory()->create();
        $specification = CourseSpecification::factory()->create([
            'academic_classification' => CourseSpecification::AcademicClassificationOrdinary,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $entry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $student->curriculum_version_id,
            'course_specification_id' => $specification->id,
        ]);
        $offering = TermOffering::factory()->create([
            'term_id' => $term->id,
            'curriculum_entry_id' => $entry->id,
            'state' => TermOffering::StateScheduled,
        ]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'officially_enrolled',
            'officially_enrolled_at' => now(),
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => $specification->credit_units,
            'added_at' => now(),
        ]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addDay()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        return compact('registrar', 'accounting', 'faculty', 'student', 'term', 'section');
    }

    /** @param array{registrar: User, accounting: User, faculty: User, student: StudentProfile, term: Term, section: Section} $fixture */
    private function releaseResult(array $fixture, string $result): void
    {
        app(ManageTeachingAssignment::class)->designate($fixture['section'], $fixture['faculty'], $fixture['registrar'], 'SYNTH-COMPLETION-ASSIGNMENT');
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($fixture['section'], $fixture['registrar']);
        $this->saveGradeRosterDraft($roster, $fixture['faculty'], [
            $roster->rows->sole()->id => ['final_result' => $result, 'inc_completion_note' => null],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($roster, $fixture['faculty']);
        app(PostAndReleaseGradeRoster::class)->execute($submitted, $fixture['registrar'], 'SYNTH-COMPLETION-RELEASE');
    }

    private function staff(string $role): User
    {
        Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['standard-tor-code']);

        return $user;
    }
}
