<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\RecordAcademicDecision;
use App\Actions\Academics\RecordExternalCompetencyResult;
use App\Actions\Completion\IssueTranscript;
use App\Actions\Completion\RecordDegreeConferral;
use App\Actions\Completion\RecordTranscriptRequest;
use App\Actions\Completion\ReplaceTranscript;
use App\Actions\Completion\TranscriptLifecycleProjection;
use App\Actions\Completion\VoidTranscript;
use App\Actions\Cor\BuildCorOutput;
use App\Actions\Enrollment\ApplyRegistrationAdjustment;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordCourseDrop;
use App\Actions\Enrollment\RegistrationNotificationLedger;
use App\Actions\Enrollment\ReleaseExpiredEnrollmentReservations;
use App\Actions\Enrollment\ReopenRegistrationCase;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Grades\AmendIncDeadline;
use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\RecordApprovedGradeCorrection;
use App\Actions\Grades\ReleaseIncCompletion;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\ReturnIncCompletion;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SubmitIncCompletion;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Actions\StudentLifecycle\StudentLifecycleService;
use App\Filament\Student\Pages\CorView;
use App\Mail\RegistrationJourneyMail;
use App\Models\AcademicDecision;
use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\CorVersion;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseRequirement;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentSeatReservation;
use App\Models\ExternalCompetencyRequirement;
use App\Models\ExternalCompetencyResult;
use App\Models\FeePlan;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\Hold;
use App\Models\OperationalEvent;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationAdjustmentFinanceConfirmation;
use App\Models\RegistrationProposalConfirmation;
use App\Models\RegistrationProposalItem;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\TranscriptIssuanceEvent;
use App\Models\TranscriptRequest;
use App\Models\TranscriptSnapshot;
use App\Models\User;
use App\Policies\StudentLifecycleChangePolicy;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

final class WaveB3RegistrationGradesTorFixesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        foreach ([
            'student',
            'applicant',
            User::StaffRoleRegistrar,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
            User::StaffRoleAcademicHead,
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        config([
            'institution.address' => 'Synthetic Servitech Campus, Philippines',
            'institution.public.support_phone' => '0947 737 9208',
        ]);
        Mail::fake();
    }

    #[Test]
    public function cor_version_query_cannot_bypass_student_hold_or_inactive_lifecycle_while_registrar_keeps_access(): void
    {
        ['student' => $student, 'profile' => $profile, 'term' => $term, 'enrollment' => $enrollment, 'v1' => $v1] = $this->createCorWithSupersededVersion();
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);

        $hold = Hold::query()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'hold_type' => Hold::TypeCorDownload,
            'blocking_level' => Hold::BlockingCorPrint,
            'status' => Hold::StatusActive,
            'reason' => 'Registrar COR hold',
            'student_message' => 'COR print blocked on all versions.',
            'staff_only_reason' => 'Internal note',
            'source_type' => Enrollment::class,
            'source_id' => $enrollment->id,
            'effective_at' => now(),
        ]);

        Livewire::actingAs($student)
            ->withQueryParams(['version' => $v1->id])
            ->test(CorView::class)
            ->assertSet('cor.available', false)
            ->assertSee('COR print blocked on all versions.');

        $this->actingAs($student)
            ->get(route('cor.print', ['enrollment' => $enrollment->id, 'version' => $v1->version]))
            ->assertForbidden();

        // Remove hold, switch student lifecycle to Leave of Absence (enrollment still official for test isolation).
        $hold->update(['status' => Hold::StatusResolved, 'resolved_at' => now()]);
        $profile->update(['lifecycle_status' => StudentProfile::LifecycleLeaveOfAbsence]);
        $enrollment->refresh();

        Livewire::actingAs($student)
            ->withQueryParams(['version' => $v1->id])
            ->test(CorView::class)
            ->assertSet('cor.available', false);

        $this->actingAs($student)
            ->get(route('cor.print', ['enrollment' => $enrollment->id, 'version' => $v1->version]))
            ->assertForbidden();

        // Registrar can still view and print current and superseded CORs for non-active students.
        $registrarCurrent = app(BuildCorOutput::class)->forEnrollment($enrollment, $registrar, BuildCorOutput::CopyRegistrar);
        $this->assertTrue($registrarCurrent['available']);

        $this->actingAs($registrar)
            ->get(route('cor.print', ['enrollment' => $enrollment->id]))
            ->assertOk();

        // Accounting remains forbidden per OUT-003.
        $this->actingAs($accounting)
            ->get(route('cor.print', ['enrollment' => $enrollment->id]))
            ->assertForbidden();
    }

    #[Test]
    public function lifecycle_release_clears_is_current_sets_not_enrolled_blocks_reopen_supersedes_tor_and_clears_cache(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $fixture = $this->officialEnrollmentWithTwoCourses($registrar, $faculty);
        $student = $fixture['profile'];
        $enrollment = $fixture['enrollment'];
        $course1 = $fixture['courses'][0];
        $course2 = $fixture['courses'][1];

        $this->openLifecycleWindows($fixture['term']);
        app(SynchronizeOfficialGradeRoster::class)->execute($course1->section, $registrar);
        app(SynchronizeOfficialGradeRoster::class)->execute($course2->section, $registrar);

        PriorAcademicCredit::query()->create([
            'student_profile_id' => $student->id,
            'term_id' => $fixture['term']->id,
            'course_specification_id' => CourseSpecification::factory()->create()->id,
            'source_institution' => 'Prior School',
            'source_course_code' => 'HIST-101',
            'source_course_title' => 'Prior History Credit',
            'source_units' => '3.00',
            'source_grade' => '1.50',
            'status' => 'active',
            'recorded_by' => $registrar->id,
        ]);

        $snapshot1 = $this->issueOfficialTor($student, $registrar, 'EXT-B3-TOR-1');
        Cache::put(IrregularStudentReasons::ReviewCountCacheKey, 42, 300);

        app(StudentLifecycleService::class)->record([
            'student_profile_id' => $student->id,
            'term_id' => $fixture['term']->id,
            'enrollment_id' => $enrollment->id,
            'type' => StudentLifecycleChange::TypeSubjectDrop,
            'course_enrollment_id' => $course1->id,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar Director',
            'reason' => 'Approved subject drop for lifecycle regression test.',
        ], $registrar);

        $this->assertFalse($course1->fresh()->is_current);
        $this->assertSame(CourseEnrollment::StatusDropped, $course1->fresh()->status);
        $this->assertFalse(Cache::has(IrregularStudentReasons::ReviewCountCacheKey));
        $this->assertSame(
            TranscriptSnapshot::StatusSuperseded,
            app(TranscriptLifecycleProjection::class)->statusForSnapshot($snapshot1->fresh()),
        );

        // Issue replacement/new request and verify Withdrawal clears is_current, sets OutcomeNotEnrolled, blocks ReopenRegistrationCase, and supersedes TOR.
        $snapshot2 = $this->issueOfficialTor($student, $registrar, 'EXT-B3-TOR-2');
        Cache::put(IrregularStudentReasons::ReviewCountCacheKey, 15, 300);

        app(StudentLifecycleService::class)->record([
            'student_profile_id' => $student->id,
            'term_id' => $fixture['term']->id,
            'enrollment_id' => $enrollment->id,
            'type' => StudentLifecycleChange::TypeWithdrawal,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar Director',
            'reason' => 'Approved full withdrawal for regression test.',
        ], $registrar);

        $enrollment->refresh();
        $this->assertSame(Enrollment::OutcomeNotEnrolled, $enrollment->canonical_outcome);
        $this->assertSame('withdrawn', $enrollment->status);
        $this->assertNotNull($enrollment->withdrawn_at);
        $this->assertFalse($course2->fresh()->is_current);
        $this->assertFalse(Cache::has(IrregularStudentReasons::ReviewCountCacheKey));
        $this->assertSame(
            TranscriptSnapshot::StatusSuperseded,
            app(TranscriptLifecycleProjection::class)->statusForSnapshot($snapshot2->fresh()),
        );

        try {
            app(ReopenRegistrationCase::class)->execute($enrollment, $registrar, 'Must not reopen withdrawn enrollment.');
            $this->fail('ReopenRegistrationCase must block lifecycle-withdrawn enrollments.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('case', $exception->errors());
        }
    }

    #[Test]
    public function inc_completion_release_and_grade_correction_supersede_tor_and_clear_review_cache(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $fixture = $this->officialEnrollmentWithTwoCourses($registrar, $faculty);
        $student = $fixture['profile'];
        $course1 = $fixture['courses'][0];

        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($course1->section, $registrar);
        $row = $roster->rows()->sole();
        $this->saveGradeRosterDraft($roster, $faculty, [
            $row->id => ['final_result' => 'INC', 'inc_completion_note' => 'Pending project submission.'],
        ]);
        $submitted = app(SubmitGradeRoster::class)->execute($roster->fresh(), $faculty);
        app(PostAndReleaseGradeRoster::class)->execute($submitted, $registrar, 'AUTH-INC-REL');

        $snapshot1 = $this->issueOfficialTor($student, $registrar, 'EXT-B3-INC-1');
        $incompleteEvent = $row->fresh()->outcomeEvents()->latest('id')->firstOrFail();
        $submission = app(SubmitIncCompletion::class)->execute($incompleteEvent, '2.00', 'Completed project requirements.', $faculty);

        Cache::put(IrregularStudentReasons::ReviewCountCacheKey, 31, 300);
        app(ReleaseIncCompletion::class)->execute($submission, $registrar);

        $this->assertFalse(Cache::has(IrregularStudentReasons::ReviewCountCacheKey));
        $this->assertSame(
            TranscriptSnapshot::StatusSuperseded,
            app(TranscriptLifecycleProjection::class)->statusForSnapshot($snapshot1->fresh()),
        );

        // Issue a new TOR, then apply a posted grade correction and confirm supersession + cache invalidation.
        $snapshot2 = $this->issueOfficialTor($student, $registrar, 'EXT-B3-INC-2');
        Cache::put(IrregularStudentReasons::ReviewCountCacheKey, 29, 300);

        app(RecordApprovedGradeCorrection::class)->execute(
            $row->fresh(),
            '1.50',
            'Dean approved grade correction.',
            $registrar,
            'corr-wave-b3',
        );

        $this->assertFalse(Cache::has(IrregularStudentReasons::ReviewCountCacheKey));
        $this->assertSame(
            TranscriptSnapshot::StatusSuperseded,
            app(TranscriptLifecycleProjection::class)->statusForSnapshot($snapshot2->fresh()),
        );
    }

    #[Test]
    public function already_passed_tala_course_and_equivalent_are_blocked_in_proposal_and_adjustment(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        // Term 1 passed course A; equivalent course A2 in same curriculum.
        $term1 = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()->subMonths(6), 'ends_on' => now()->subMonths(2)]);
        $this->openRegistrationWindows($term1);
        $this->openGradeEntryWindow($term1);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $studentUser = $this->studentUser();
        $profile = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $courseA = Course::factory()->create(['code' => 'CS101-'.uniqid()]);
        $specA = CourseSpecification::factory()->create([
            'course_id' => $courseA->id,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $entryA = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $specA->id, 'year_level' => '1']);

        $courseA2 = Course::factory()->create(['code' => 'CS101E-'.uniqid()]);
        $specA2 = CourseSpecification::factory()->create([
            'course_id' => $courseA2->id,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $entryA2 = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $specA2->id, 'year_level' => '1']);

        $courseB = Course::factory()->create(['code' => 'CS102-'.uniqid()]);
        $specB = CourseSpecification::factory()->create([
            'course_id' => $courseB->id,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
        ]);
        $entryB = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $specB->id, 'year_level' => '1']);

        CourseRequirement::query()->create([
            'course_specification_id' => $specA->id,
            'rule_type' => CourseRequirement::TypeEquivalency,
            'group_key' => 'eq-1',
            'related_course_id' => $courseA2->id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);

        // Release passing result 1.75 in Term 1 for course A.
        $offeringT1 = TermOffering::factory()->create(['term_id' => $term1->id, 'curriculum_entry_id' => $entryA->id, 'state' => TermOffering::StateScheduled]);
        $sectionT1 = Section::factory()->create(['term_offering_id' => $offeringT1->id, 'state' => Section::StateOpen, 'capacity' => 5]);
        $enrollmentT1 = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term1->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now()->subMonths(5),
        ]);
        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollmentT1->id,
            'term_offering_id' => $offeringT1->id,
            'section_id' => $sectionT1->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now()->subMonths(5),
        ]);
        app(ManageTeachingAssignment::class)->designate($sectionT1, $faculty, $registrar, 'AUTH-T1');
        $rosterT1 = app(SynchronizeOfficialGradeRoster::class)->execute($sectionT1, $registrar);
        $this->saveGradeRosterDraft($rosterT1, $faculty, [
            $rosterT1->rows->sole()->id => ['final_result' => '1.75', 'inc_completion_note' => null],
        ]);
        $submittedT1 = app(SubmitGradeRoster::class)->execute($rosterT1->fresh(), $faculty);
        app(PostAndReleaseGradeRoster::class)->execute($submittedT1, $registrar, 'AUTH-REL-T1');
        OfficialCourseResultProjection::clearCache($profile->id);

        // Term 2 offerings for A, A2, and B.
        $term2 = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()->subWeek(), 'ends_on' => now()->addMonths(4)]);
        $this->openRegistrationWindows($term2);
        $timetable2 = PublishedTimetableVersion::factory()->for($term2)->create();

        $offeringT2A = TermOffering::factory()->create(['term_id' => $term2->id, 'curriculum_entry_id' => $entryA->id, 'state' => TermOffering::StateScheduled]);
        $sectionT2A = Section::factory()->create(['term_offering_id' => $offeringT2A->id, 'state' => Section::StateOpen, 'capacity' => 5]);

        $offeringT2A2 = TermOffering::factory()->create(['term_id' => $term2->id, 'curriculum_entry_id' => $entryA2->id, 'state' => TermOffering::StateScheduled]);
        $sectionT2A2 = Section::factory()->create(['term_offering_id' => $offeringT2A2->id, 'state' => Section::StateOpen, 'capacity' => 5]);

        $offeringT2B = TermOffering::factory()->create(['term_id' => $term2->id, 'curriculum_entry_id' => $entryB->id, 'state' => TermOffering::StateScheduled]);
        $sectionT2B = Section::factory()->create(['term_offering_id' => $offeringT2B->id, 'state' => Section::StateOpen, 'capacity' => 5]);

        $case2 = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term2->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
        ]);

        // Direct passed TALA course A must be rejected in PrepareRegistrationProposal / eligibility query.
        foreach ([[$sectionT2A], [$sectionT2A2]] as $sections) {
            try {
                app(PrepareRegistrationProposal::class)->execute(
                    $case2->fresh(),
                    $registrar,
                    collect($sections)->pluck('id')->all(),
                    $case2->fresh()->lock_version,
                );
                $this->fail('Expected already-passed TALA course (or equivalent) to be blocked in registration proposal.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('sections', $exception->errors());
            }
        }

        // Enrollment in unpassed course B succeeds, while ApplyRegistrationAdjustment adding passed course A is blocked.
        $case2->update([
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
        ]);
        $officialCase2 = $case2->fresh();
        TermAccount::factory()->create(['enrollment_id' => $officialCase2->id, 'credential_user_id' => $studentUser->id, 'term_id' => $term2->id]);
        $corV1 = $this->createCorVersion($officialCase2, $timetable2, ['1'], $registrar);
        $officialCase2->update(['current_cor_version_id' => $corV1->id]);
        $courseEnrollmentB = CourseEnrollment::query()->create([
            'enrollment_id' => $officialCase2->id,
            'term_offering_id' => $offeringT2B->id,
            'section_id' => $sectionT2B->id,
            'published_timetable_version_id' => $timetable2->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);

        $badProposal = RegistrationProposalVersion::query()->create([
            'enrollment_id' => $officialCase2->id,
            'version' => 2,
            'purpose' => RegistrationProposalVersion::PurposeAdjustment,
            'state' => RegistrationProposalVersion::StateConfirmed,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'published_timetable_version_id' => $timetable2->id,
            'curriculum_version_id' => $curriculum->id,
            'source_snapshot' => ['unit_load' => ['max_units' => '24', 'year_level' => '1']],
            'content_hash' => hash('sha256', uniqid('adj-bad', true)),
            'prepared_by' => $registrar->id,
            'prepared_at' => now(),
        ]);
        RegistrationProposalItem::factory()->create([
            'registration_proposal_version_id' => $badProposal->id,
            'sequence' => 1,
            'term_offering_id' => $offeringT2A->id,
            'section_id' => $sectionT2A->id,
            'units_snapshot' => '3.00',
        ]);
        RegistrationProposalItem::factory()->create([
            'registration_proposal_version_id' => $badProposal->id,
            'sequence' => 2,
            'term_offering_id' => $offeringT2B->id,
            'section_id' => $sectionT2B->id,
            'units_snapshot' => '3.00',
        ]);
        RegistrationProposalConfirmation::query()->create([
            'registration_proposal_version_id' => $badProposal->id,
            'method' => RegistrationProposalConfirmation::MethodSelfService,
            'learner_user_id' => $studentUser->id,
            'confirmed_at' => now(),
        ]);
        $officialCase2->update(['current_proposal_version_id' => $badProposal->id]);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $confirmation = RegistrationAdjustmentFinanceConfirmation::query()->create([
            'enrollment_id' => $officialCase2->id,
            'current_course_enrollment_id' => $courseEnrollmentB->id,
            'replacement_section_id' => $sectionT2A->id,
            'financial_effect' => RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
            'authority_reference' => 'accounting-no-cost:'.$officialCase2->id.':proposal:'.$badProposal->id.':'.$courseEnrollmentB->id.':'.$sectionT2A->id,
            'confirmed_by' => $accounting->id,
            'confirmed_at' => now(),
        ]);

        try {
            app(ApplyRegistrationAdjustment::class)->execute(
                $officialCase2->fresh(),
                $badProposal->fresh(),
                $registrar,
                RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
                $confirmation->authority_reference,
                financialConfirmation: $confirmation,
            );
            $this->fail('Expected ApplyRegistrationAdjustment to reject re-enrolling an already-passed TALA course.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sections', $exception->errors());
        }
    }

    #[Test]
    public function record_course_drop_enforces_corequisite_rules_on_remaining_active_courses(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $fixture = $this->officialEnrollmentWithThreeCourses($registrar, $faculty);
        $this->openRegistrationWindows($fixture['term']);

        [$coreqCourse, $dependentCourse, $unrelatedCourse] = $fixture['courses'];
        $coreqSpec = $coreqCourse->termOffering->curriculumEntry->courseSpecification;
        $dependentSpec = $dependentCourse->termOffering->curriculumEntry->courseSpecification;

        CourseRequirement::query()->create([
            'course_specification_id' => $dependentSpec->id,
            'rule_type' => CourseRequirement::TypeCorequisite,
            'group_key' => 'coreq-grp-1',
            'related_course_id' => $coreqSpec->course_id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);

        // Dropping coreq course while dependent course stays active is blocked.
        try {
            app(RecordCourseDrop::class)->execute($fixture['enrollment'], $coreqCourse, $registrar, 'Drop attempt 1');
            $this->fail('Dropping a corequisite needed by a remaining active course must be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('drop', $exception->errors());
            $this->assertTrue($coreqCourse->fresh()->is_current);
        }

        // Dropping dependent course first succeeds, and then dropping coreq course succeeds while unrelated course stays.
        app(RecordCourseDrop::class)->execute($fixture['enrollment']->fresh(), $dependentCourse->fresh(), $registrar, 'Drop dependent first');
        $this->assertFalse($dependentCourse->fresh()->is_current);

        app(RecordCourseDrop::class)->execute($fixture['enrollment']->fresh(), $coreqCourse->fresh(), $registrar, 'Now drop corequisite cleanly');
        $this->assertFalse($coreqCourse->fresh()->is_current);
        $this->assertTrue($unrelatedCourse->fresh()->is_current);

        // Also test satisfied exception via PriorAcademicCredit on a fresh enrollment.
        $fixture2 = $this->officialEnrollmentWithTwoCourses($registrar, $faculty);
        $this->openRegistrationWindows($fixture2['term']);
        [$coreqCourse2, $dependentCourse2] = $fixture2['courses'];
        $coreqSpec2 = $coreqCourse2->termOffering->curriculumEntry->courseSpecification;
        $dependentSpec2 = $dependentCourse2->termOffering->curriculumEntry->courseSpecification;

        CourseRequirement::query()->create([
            'course_specification_id' => $dependentSpec2->id,
            'rule_type' => CourseRequirement::TypeCorequisite,
            'group_key' => 'coreq-grp-2',
            'related_course_id' => $coreqSpec2->course_id,
            'state' => CourseRequirement::StateActive,
            'sequence' => 1,
        ]);
        PriorAcademicCredit::query()->create([
            'student_profile_id' => $fixture2['profile']->id,
            'course_specification_id' => $coreqSpec2->id,
            'source_institution' => 'Prior School',
            'source_course_code' => 'OLD-COREQ',
            'source_course_title' => 'Prior Corequisite',
            'source_units' => '3.00',
            'source_grade' => '1.75',
            'status' => 'active',
            'recorded_by' => $registrar->id,
        ]);

        app(RecordCourseDrop::class)->execute($fixture2['enrollment'], $coreqCourse2, $registrar, 'Allowed because corequisite already satisfied');
        $this->assertFalse($coreqCourse2->fresh()->is_current);
    }

    #[Test]
    public function expired_seat_reservations_dispatch_one_consolidated_notification_post_commit_and_idempotently(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $studentUser = $this->studentUser();
        $profile = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $program->id, 'curriculum_version_id' => $curriculum->id]);

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $proposal = RegistrationProposalVersion::query()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 1,
            'state' => RegistrationProposalVersion::StateConfirmed,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'published_timetable_version_id' => $timetable->id,
            'curriculum_version_id' => $curriculum->id,
            'source_snapshot' => ['source' => 'wave-b3'],
            'content_hash' => hash('sha256', uniqid('exp-prop', true)),
            'prepared_by' => $registrar->id,
            'prepared_at' => now(),
        ]);

        $reservations = collect();
        for ($i = 0; $i < 3; $i++) {
            $spec = CourseSpecification::factory()->create(['scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged]);
            $entry = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $spec->id]);
            $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id, 'state' => TermOffering::StateScheduled]);
            $section = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen, 'capacity' => 5]);
            $item = RegistrationProposalItem::factory()->create([
                'registration_proposal_version_id' => $proposal->id,
                'sequence' => $i + 1,
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'units_snapshot' => '3.00',
            ]);
            $reservations->push(EnrollmentSeatReservation::query()->create([
                'enrollment_id' => $enrollment->id,
                'registration_proposal_item_id' => $item->id,
                'section_id' => $section->id,
                'published_timetable_version_id' => $timetable->id,
                'status' => EnrollmentSeatReservation::StatusActive,
                'reserved_at' => now()->subHours(3),
                'deadline' => now()->subMinute(),
                'lock_version' => 1,
            ]));
        }

        $firstCount = app(ReleaseExpiredEnrollmentReservations::class)->execute();
        $secondCount = app(ReleaseExpiredEnrollmentReservations::class)->execute();

        $this->assertSame(3, $firstCount);
        $this->assertSame(0, $secondCount);
        $events = OperationalEvent::query()
            ->where('event_type', OperationalEvent::TypeRegistrationCaseExpiryEmail)
            ->get();
        $this->assertCount(1, $events);
        $this->assertSame(3, (int) data_get($events->first()->payload, 'reservation_count'));
        Mail::assertQueued(RegistrationJourneyMail::class, 1);

        // Calling ledger directly with the exact same group remains idempotent.
        app(RegistrationNotificationLedger::class)
            ->recordConsolidatedReservationRelease($enrollment, $proposal->id, $reservations->map->fresh());
        $this->assertSame(1, OperationalEvent::query()->where('event_type', OperationalEvent::TypeRegistrationCaseExpiryEmail)->count());
        Mail::assertQueued(RegistrationJourneyMail::class, 1);
    }

    #[Test]
    public function apply_registration_adjustment_recalculates_represented_curriculum_levels_on_cor_snapshot(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = Term::factory()->create(['state' => Term::StateActive, 'type' => Term::TypeFirstSemester, 'label' => 'First Semester']);
        $this->openRegistrationWindows($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $studentUser = $this->studentUser();
        $profile = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
        ]);

        $specY1 = CourseSpecification::factory()->create(['scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged, 'credit_units' => '3.00']);
        $entryY1 = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $specY1->id,
            'year_level' => '1',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offY1 = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entryY1->id, 'state' => TermOffering::StateScheduled]);
        $secY1 = Section::factory()->create(['term_offering_id' => $offY1->id, 'state' => Section::StateOpen, 'capacity' => 5]);
        app(ManageTeachingAssignment::class)->designate($secY1, $faculty, $registrar, 'AUTH-Y1');

        $specY2 = CourseSpecification::factory()->create(['scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged, 'credit_units' => '3.00']);
        $entryY2 = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $specY2->id,
            'year_level' => '2',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
        ]);
        $offY2 = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entryY2->id, 'state' => TermOffering::StateScheduled]);
        $secY2 = Section::factory()->create(['term_offering_id' => $offY2->id, 'state' => Section::StateOpen, 'capacity' => 5]);
        app(ManageTeachingAssignment::class)->designate($secY2, $faculty, $registrar, 'AUTH-Y2');

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
        ]);
        TermAccount::factory()->create(['enrollment_id' => $enrollment->id, 'credential_user_id' => $studentUser->id, 'term_id' => $term->id]);
        $courseY1 = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offY1->id,
            'section_id' => $secY1->id,
            'published_timetable_version_id' => $timetable->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);
        $corV1 = $this->createCorVersion($enrollment, $timetable, ['1'], $registrar, $courseY1);
        $enrollment->update(['current_cor_version_id' => $corV1->id]);

        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $enrollment->fresh(),
            $registrar,
            [$secY2->id],
            $enrollment->fresh()->lock_version,
            RegistrationProposalVersion::PurposeAdjustment,
        );
        app(IssueRegistrationProposal::class)->execute($proposal, $registrar);
        app(ConfirmRegistrationProposal::class)->execute($proposal->fresh(), $studentUser);

        $confirmation = RegistrationAdjustmentFinanceConfirmation::query()->create([
            'enrollment_id' => $enrollment->id,
            'current_course_enrollment_id' => $courseY1->id,
            'replacement_section_id' => $secY2->id,
            'financial_effect' => RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
            'authority_reference' => 'accounting-no-cost:'.$enrollment->id.':proposal:'.$proposal->id.':'.$courseY1->id.':'.$secY2->id,
            'confirmed_by' => $accounting->id,
            'confirmed_at' => now(),
        ]);

        app(ApplyRegistrationAdjustment::class)->execute(
            $enrollment->fresh(),
            $proposal->fresh(),
            $registrar,
            RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
            $confirmation->authority_reference,
            financialConfirmation: $confirmation,
        );

        $successorCor = $enrollment->fresh()->currentCorVersion;
        $this->assertSame(['2'], $successorCor->snapshot['represented_curriculum_levels']);
    }

    #[Test]
    public function separation_of_duties_blocks_self_action_across_clinic_4_and_5_actions_while_preserving_self_service_start(): void
    {
        $dual = User::factory()->create(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $dual->assignRole(['student', User::StaffRoleRegistrar, User::StaffRoleFaculty]);

        $otherRegistrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()->subWeek(), 'ends_on' => now()->addMonths(4)]);
        $futureTerm = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()->addMonth(), 'ends_on' => now()->addMonths(5)]);
        $this->openRegistrationWindows($term);
        $this->openGradeEntryWindow($term);
        $this->openLifecycleWindows($term);
        $this->openLifecycleWindows($futureTerm);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $targetProgram = Program::factory()->create();
        $targetCurriculum = CurriculumVersion::factory()->create(['program_id' => $targetProgram->id, 'state' => CurriculumVersion::StateActive]);

        $profile = StudentProfile::factory()->create([
            'user_id' => $dual->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);

        $spec = CourseSpecification::factory()->create(['scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged]);
        $entry = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $spec->id, 'year_level' => '1']);
        $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id, 'state' => TermOffering::StateScheduled]);
        $section = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen, 'capacity' => 5]);

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $dual->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
        ]);
        $cor = $this->createCorVersion($enrollment, $timetable, ['1'], $otherRegistrar);
        $enrollment->update(['current_cor_version_id' => $cor->id]);
        $course = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'published_timetable_version_id' => $timetable->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);

        $otherFaculty = $this->staff(User::StaffRoleFaculty);
        app(ManageTeachingAssignment::class)->designate($section, $otherFaculty, $otherRegistrar, 'AUTH-TEACH-OTHER');
        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $otherRegistrar);
        $row = $roster->rows()->sole();
        $this->saveGradeRosterDraft($roster, $otherFaculty, [
            $row->id => ['final_result' => 'INC', 'inc_completion_note' => 'Project pending'],
        ]);
        $submittedRoster = app(SubmitGradeRoster::class)->execute($roster->fresh(), $otherFaculty);

        // ReturnGradeRoster self-block
        $this->assertThrowsSelfAction(fn () => app(ReturnGradeRoster::class)->execute($submittedRoster->fresh(), $dual, 'Attempting self roster return check.'));

        // Release INC cleanly via another Registrar, designate $dual as faculty, then test INC completion SoD guards.
        app(PostAndReleaseGradeRoster::class)->execute($submittedRoster->fresh(), $otherRegistrar, 'AUTH-REL-OTHER');
        $incompleteEvent = $row->fresh()->outcomeEvents()->latest('id')->firstOrFail();

        app(ManageTeachingAssignment::class)->designate($section, $dual, $otherRegistrar, 'AUTH-TEACH-SELF');
        $this->assertThrowsSelfAction(fn () => app(SubmitIncCompletion::class)->execute($incompleteEvent, '2.00', 'Self completion attempt.', $dual));
        $this->assertThrowsSelfAction(fn () => app(AmendIncDeadline::class)->execute($incompleteEvent, today()->addYear(), 'Self deadline amendment attempt.', $dual));

        // Create submission cleanly as $otherFaculty so ReturnIncCompletion & ReleaseIncCompletion SoD can run.
        app(ManageTeachingAssignment::class)->designate($section, $otherFaculty, $otherRegistrar, 'AUTH-TEACH-OTHER-2');
        $submission = app(SubmitIncCompletion::class)->execute($incompleteEvent, '2.00', 'Submitted by other faculty.', $otherFaculty);

        $this->assertThrowsSelfAction(fn () => app(ReleaseIncCompletion::class)->execute($submission, $dual));
        $this->assertThrowsSelfAction(fn () => app(ReturnIncCompletion::class)->execute($submission, $dual, 'Self return INC completion check.'));

        // AuthorizeLateGradeEncoding self-block on returned roster
        $section2 = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen, 'capacity' => 5]);
        $course2 = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section2->id,
            'published_timetable_version_id' => $timetable->id,
            'is_current' => false,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => '3.00',
            'added_at' => now(),
        ]);
        $returnedRoster = GradeRoster::factory()->create([
            'term_offering_id' => $offering->id,
            'section_id' => $section2->id,
            'faculty_user_id' => $otherFaculty->id,
            'state' => GradeRoster::StateReturned,
        ]);
        GradeRosterRow::factory()->create([
            'grade_roster_id' => $returnedRoster->id,
            'course_enrollment_id' => $course2->id,
            'is_current_membership' => true,
        ]);
        $this->assertThrowsSelfAction(fn () => app(AuthorizeLateGradeEncoding::class)->execute(
            $returnedRoster,
            'final',
            now()->subMinute(),
            now()->addHour(),
            'Self late grade authority attempt.',
            $dual,
        ));

        // StudentLifecycleService + StudentLifecycleChangePolicy self-blocks
        $lifecycleService = app(StudentLifecycleService::class);
        $this->assertThrowsSelfAction(fn () => $lifecycleService->record([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'type' => StudentLifecycleChange::TypeWithdrawal,
            'requested_on' => today()->toDateString(),
            'effective_on' => today()->toDateString(),
            'decided_on' => today()->toDateString(),
            'authority' => 'Registrar Director',
            'reason' => 'Self withdrawal attempt.',
        ], $dual));

        $pendingChange = StudentLifecycleChange::factory()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'type' => StudentLifecycleChange::TypeWithdrawal,
            'state' => StudentLifecycleChange::StateRecordedApproved,
            'effective_on' => today()->toDateString(),
            'recorded_by' => $otherRegistrar->id,
        ]);
        $policy = new StudentLifecycleChangePolicy;
        $this->assertFalse($policy->update($dual, $pendingChange));
        $this->assertFalse($policy->apply($dual, $pendingChange));
        $this->assertFalse($policy->cancel($dual, $pendingChange));
        $this->assertTrue($policy->update($otherRegistrar, $pendingChange));
        $this->assertThrowsSelfAction(fn () => $lifecycleService->apply($pendingChange, $dual));
        $this->assertThrowsSelfAction(fn () => $lifecycleService->cancel($pendingChange, $dual));

        $pendingShift = StudentLifecycleChange::factory()->create([
            'student_profile_id' => $profile->id,
            'term_id' => $futureTerm->id,
            'type' => StudentLifecycleChange::TypeProgramShift,
            'target_program_id' => $targetProgram->id,
            'target_curriculum_version_id' => $targetCurriculum->id,
            'state' => StudentLifecycleChange::StateRecordedApproved,
            'effective_on' => $futureTerm->starts_on->toDateString(),
            'recorded_by' => $otherRegistrar->id,
        ]);
        $this->assertThrowsSelfAction(fn () => $lifecycleService->applyProgramShift($pendingShift, $dual));
        $this->assertThrowsSelfAction(fn () => $lifecycleService->cancelProgramShift($pendingShift, $dual));

        // AcademicDecision & ExternalCompetency & Conferral & Transcript actions
        $this->assertThrowsSelfAction(fn () => app(RecordAcademicDecision::class)->execute(
            $profile,
            $term,
            AcademicDecision::EffectAdvisingRequired,
            'AUTH-DEC',
            today(),
            'Self decision attempt.',
            today(),
            null,
            $dual,
            StudentProfile::StandingIrregular,
        ));

        $req = ExternalCompetencyRequirement::factory()->create(['curriculum_version_id' => $curriculum->id, 'state' => 'ACTIVE']);
        $this->assertThrowsSelfAction(fn () => app(RecordExternalCompetencyResult::class)->execute(
            $req,
            $profile,
            ExternalCompetencyResult::OutcomeCompetent,
            'EVIDENCE-SELF',
            'AUTH-SELF',
            today(),
            $dual,
        ));

        $this->assertThrowsSelfAction(fn () => app(RecordDegreeConferral::class)->execute(
            $profile,
            $dual,
            'BS Information Technology',
            today()->toDateString(),
            'AUTH-CONFER-SELF',
        ));

        $torRequest = app(RecordTranscriptRequest::class)->execute(
            $profile,
            $otherRegistrar,
            'EXT-SOD-TOR-1',
            today()->toDateString(),
            'Registrar',
            'College Registrar',
            TranscriptRequest::SealPlacementInstruction,
            sealPlacementInstruction: 'Seal area',
        );
        $this->assertThrowsSelfAction(fn () => app(IssueTranscript::class)->execute($torRequest, $dual, 'AUTH-TOR-ISSUE'));

        $issuedSnapshot = TranscriptSnapshot::query()->create([
            'transcript_request_id' => $torRequest->id,
            'version' => 1,
            'reference' => 'TOR-REF-SOD-1',
            'template_version' => TranscriptRequest::TemplateServitechV1,
            'source_fingerprint' => hash('sha256', 'tor-sod-1'),
            'content' => ['document' => ['reference' => 'TOR-REF-SOD-1']],
            'status' => TranscriptSnapshot::StatusIssued,
            'issued_by' => $otherRegistrar->id,
            'issued_at' => now(),
        ]);
        TranscriptIssuanceEvent::query()->create([
            'transcript_request_id' => $torRequest->id,
            'transcript_snapshot_id' => $issuedSnapshot->id,
            'type' => TranscriptIssuanceEvent::TypeIssued,
            'reference' => 'TOR-REF-SOD-1',
            'recorded_by' => $otherRegistrar->id,
            'recorded_at' => now(),
        ]);
        $this->assertThrowsSelfAction(fn () => app(ReplaceTranscript::class)->execute($issuedSnapshot, $dual, 'AUTH-TOR-REPL', 'Self replace check'));
        $this->assertThrowsSelfAction(fn () => app(VoidTranscript::class)->execute($issuedSnapshot, $dual, 'AUTH-TOR-VOID', 'Self void check'));

        // Clinic 4: ApplyRegistrationAdjustment self-block + StartRegistrationCase assisted/late self-block vs SelfService intact
        $dummyProposal = RegistrationProposalVersion::query()->create([
            'enrollment_id' => $enrollment->id,
            'version' => 2,
            'purpose' => RegistrationProposalVersion::PurposeAdjustment,
            'state' => RegistrationProposalVersion::StateConfirmed,
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'published_timetable_version_id' => $timetable->id,
            'curriculum_version_id' => $curriculum->id,
            'source_snapshot' => [],
            'content_hash' => hash('sha256', uniqid('adj-sod', true)),
            'prepared_by' => $otherRegistrar->id,
            'prepared_at' => now(),
        ]);
        $this->assertThrowsSelfAction(fn () => app(ApplyRegistrationAdjustment::class)->execute(
            $enrollment,
            $dummyProposal,
            $dual,
            RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
        ));

        $newTerm = Term::factory()->create(['state' => Term::StateActive]);
        $this->openRegistrationWindows($newTerm);
        PublishedTimetableVersion::factory()->for($newTerm)->create([
            'published_by' => $otherRegistrar->id,
        ]);
        FeePlan::factory()->create([
            'program_id' => $profile->program_id,
            'term_id' => $newTerm->id,
            'version' => 1,
            'state' => FeePlan::StatePublished,
            'authority_reference' => 'SYN-WAVEB3-SOD-PLAN-'.$newTerm->id,
            'published_by' => $otherRegistrar->id,
            'published_at' => now(),
            'created_by' => $otherRegistrar->id,
        ]);
        $this->assertThrowsSelfAction(fn () => app(StartRegistrationCase::class)->forContinuingStudent(
            $profile,
            $newTerm,
            $dual,
            'RegistrarAssisted',
        ));
        $this->assertThrowsSelfAction(fn () => app(StartRegistrationCase::class)->forContinuingStudent(
            $profile,
            $newTerm,
            $dual,
            'LateAuthority',
            'LATE-AUTH-SELF',
        ));

        // Self-service continuing student registration still works normally for $dual.
        $selfCase = app(StartRegistrationCase::class)->forContinuingStudent($profile, $newTerm, $dual, 'SelfService');
        $this->assertSame((int) $dual->id, (int) $selfCase->credential_user_id);
    }

    private function assertThrowsSelfAction(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected SeparationOfDuties self-action AuthorizationException.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(SeparationOfDuties::SelfActionMessage, $exception->getMessage());
        }
    }

    /** @return array{student: User, profile: StudentProfile, term: Term, enrollment: Enrollment, v1: CorVersion} */
    private function createCorWithSupersededVersion(): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $student = $this->studentUser();
        $profile = StudentProfile::factory()->create([
            'user_id' => $student->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $student->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);

        $v1 = $this->createCorVersion($enrollment, $timetable, ['1'], $registrar, version: 1);
        $v2 = $this->createCorVersion($enrollment, $timetable, ['1'], $registrar, version: 2, supersedesVersionId: $v1->id);
        $enrollment->update(['current_cor_version_id' => $v2->id]);

        return ['student' => $student, 'profile' => $profile, 'term' => $term, 'enrollment' => $enrollment, 'v1' => $v1];
    }

    private function createCorVersion(
        Enrollment $enrollment,
        PublishedTimetableVersion $timetable,
        array $levels,
        User $issuer,
        ?CourseEnrollment $course = null,
        int $version = 1,
        ?int $supersedesVersionId = null,
    ): CorVersion {
        $enrollment->loadMissing(['studentProfile.program', 'term']);
        $termAccount = TermAccount::query()->where('enrollment_id', $enrollment->id)->first()
            ?? TermAccount::factory()->create([
                'enrollment_id' => $enrollment->id,
                'credential_user_id' => $enrollment->credential_user_id,
                'term_id' => $enrollment->term_id,
            ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $termAccount->id,
            'version' => $version,
            'activated_by' => $issuer->id,
        ]);
        $proposal = RegistrationProposalVersion::query()->create([
            'enrollment_id' => $enrollment->id,
            'version' => $version,
            'state' => RegistrationProposalVersion::StateConfirmed,
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'published_timetable_version_id' => $timetable->id,
            'curriculum_version_id' => $enrollment->studentProfile->curriculum_version_id,
            'source_snapshot' => ['unit_load' => ['year_level' => $levels[0] ?? '1']],
            'content_hash' => hash('sha256', uniqid('cor-prop', true)),
            'prepared_by' => $issuer->id,
            'prepared_at' => now(),
        ]);
        $coursesPayload = $course instanceof CourseEnrollment
            ? [[
                'course_enrollment_id' => $course->id,
                'section_id' => $course->section_id,
                'section_code' => $course->section->code,
                'course_code' => $course->termOffering->curriculumEntry->courseSpecification->course->code,
                'course_title' => $course->termOffering->curriculumEntry->courseSpecification->title,
                'units' => '3.00',
                'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
                'contact_hours' => ['lecture' => '3.00', 'laboratory' => '0.00'],
                'meetings' => [],
            ]]
            : [];
        $snapshot = [
            'case_reference' => $enrollment->case_reference,
            'student_number' => $enrollment->studentProfile->student_number,
            'student_name' => 'Test Student',
            'program_id' => $enrollment->studentProfile->program_id,
            'program_code' => $enrollment->studentProfile->program->code,
            'program_name' => $enrollment->studentProfile->program->name,
            'curriculum_version_id' => $enrollment->studentProfile->curriculum_version_id,
            'represented_curriculum_levels' => $levels,
            'term_id' => $enrollment->term_id,
            'term_label' => $enrollment->term->label,
            'proposal_version_id' => $proposal->id,
            'assessment_id' => $assessment->id,
            'published_timetable_version_id' => $timetable->id,
            'courses' => $coursesPayload,
            'issued_by_user_id' => $issuer->id,
            'issued_by_name' => $issuer->getFilamentName(),
            'issued_at' => now()->toIso8601String(),
        ];

        return CorVersion::query()->create([
            'enrollment_id' => $enrollment->id,
            'supersedes_version_id' => $supersedesVersionId,
            'version' => $version,
            'registration_proposal_version_id' => $proposal->id,
            'assessment_id' => $assessment->id,
            'published_timetable_version_id' => $timetable->id,
            'snapshot' => $snapshot,
            'content_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'issued_by' => $issuer->id,
            'issued_at' => now(),
        ]);
    }

    /** @return array{profile: StudentProfile, term: Term, enrollment: Enrollment, courses: list<CourseEnrollment>} */
    private function officialEnrollmentWithTwoCourses(User $registrar, User $faculty): array
    {
        return $this->officialEnrollmentWithCourses($registrar, $faculty, 2);
    }

    /** @return array{profile: StudentProfile, term: Term, enrollment: Enrollment, courses: list<CourseEnrollment>} */
    private function officialEnrollmentWithThreeCourses(User $registrar, User $faculty): array
    {
        return $this->officialEnrollmentWithCourses($registrar, $faculty, 3);
    }

    /** @return array{profile: StudentProfile, term: Term, enrollment: Enrollment, courses: list<CourseEnrollment>} */
    private function officialEnrollmentWithCourses(User $registrar, User $faculty, int $count): array
    {
        $term = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()->subMonth(), 'ends_on' => now()->addMonths(4)]);
        $this->openGradeEntryWindow($term);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create(['program_id' => $program->id, 'state' => CurriculumVersion::StateActive]);
        $studentUser = $this->studentUser();
        $profile = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);
        TermAccount::factory()->create(['enrollment_id' => $enrollment->id, 'credential_user_id' => $studentUser->id, 'term_id' => $term->id]);
        $cor = $this->createCorVersion($enrollment, $timetable, ['1'], $registrar);
        $enrollment->update(['current_cor_version_id' => $cor->id]);

        $courses = [];
        for ($i = 0; $i < $count; $i++) {
            $spec = CourseSpecification::factory()->create(['scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged]);
            $entry = CurriculumEntry::factory()->create(['curriculum_version_id' => $curriculum->id, 'course_specification_id' => $spec->id, 'year_level' => '1']);
            $offering = TermOffering::factory()->create(['term_id' => $term->id, 'curriculum_entry_id' => $entry->id, 'state' => TermOffering::StateScheduled]);
            $section = Section::factory()->create(['term_offering_id' => $offering->id, 'state' => Section::StateOpen, 'capacity' => 5]);
            app(ManageTeachingAssignment::class)->designate($section, $faculty, $registrar, 'AUTH-'.$section->id);
            PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
                'section_id' => $section->id,
                'faculty_user_id' => $faculty->id,
                'day_of_week' => ($i % 5) + 1,
            ]);
            $ce = CourseEnrollment::query()->create([
                'enrollment_id' => $enrollment->id,
                'term_offering_id' => $offering->id,
                'section_id' => $section->id,
                'published_timetable_version_id' => $timetable->id,
                'is_current' => true,
                'status' => CourseEnrollment::StatusActive,
                'units_snapshot' => '3.00',
                'added_at' => now(),
            ]);
            EnrollmentSeatReservation::query()->create([
                'enrollment_id' => $enrollment->id,
                'course_enrollment_id' => $ce->id,
                'section_id' => $section->id,
                'published_timetable_version_id' => $timetable->id,
                'status' => EnrollmentSeatReservation::StatusActive,
                'reserved_at' => now(),
                'deadline' => now()->addDays(3),
                'lock_version' => 1,
            ]);
            $courses[] = $ce->load('section', 'termOffering.curriculumEntry.courseSpecification.course');
        }

        return ['profile' => $profile, 'term' => $term, 'enrollment' => $enrollment, 'courses' => $courses];
    }

    private function issueOfficialTor(StudentProfile $student, User $registrar, string $ref): TranscriptSnapshot
    {
        $request = app(RecordTranscriptRequest::class)->execute(
            $student,
            $registrar,
            $ref,
            today()->toDateString(),
            'Synthetic Registrar',
            'College Registrar',
            TranscriptRequest::SealPlacementInstruction,
            sealPlacementInstruction: 'Seal placement instructions.',
        );
        $this->actingAs($registrar)->get(route('transcripts.preview', $request))->assertOk();

        return app(IssueTranscript::class)->execute($request, $registrar, 'AUTH-'.$ref);
    }

    private function openRegistrationWindows(Term $term): void
    {
        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        foreach ([TermCalendarWindow::TypeEnrollment, TermCalendarWindow::TypeEnrollmentAdjustment, TermCalendarWindow::TypeCourseDrop] as $type) {
            TermCalendarWindow::query()->firstOrCreate([
                'term_calendar_package_id' => $package->id,
                'window_type' => $type,
            ], [
                'opens_on' => now()->subDay()->toDateString(),
                'closes_on' => now()->addMonth()->toDateString(),
                'cutoff_at' => '23:59:59',
            ]);
        }
    }

    private function openGradeEntryWindow(Term $term): void
    {
        $package = TermCalendarPackage::query()->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive)->first()
            ?? TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive, 'activated_at' => now()]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addMonth()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
    }

    private function openLifecycleWindows(Term $term): void
    {
        foreach (['subject_drop', 'withdrawal', 'leave_of_absence', 'transfer_out', 'program_shift'] as $key) {
            CalendarEvent::factory()->create([
                'term_id' => $term->id,
                'process_key' => $key,
                'start_at' => now()->subDay(),
                'end_at' => now()->addDay(),
            ]);
        }
    }

    private function studentUser(): User
    {
        $user = User::factory()->create(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $user->assignRole('student');

        return $user;
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive, 'email_verified_at' => now()]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['wave-b3-code']);

        return $user;
    }
}
