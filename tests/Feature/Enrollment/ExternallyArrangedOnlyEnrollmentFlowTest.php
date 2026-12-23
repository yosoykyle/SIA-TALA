<?php

namespace Tests\Feature\Enrollment;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Cor\BuildCorOutput;
use App\Actions\Enrollment\ApplyRegistrationAdjustment;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Actions\Enrollment\FinalizeOfficialEnrollment;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordCourseDrop;
use App\Actions\Enrollment\RecordRegistrationAdjustmentFinanceConfirmation;
use App\Actions\Enrollment\RegistrationClassChoices;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\CreateAssessmentFromPublishedFeePlan;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Scheduling\ConfirmClassOffering;
use App\Actions\Scheduling\OpenExternallyArrangedClasses;
use App\Filament\Pages\TermTimetable;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationAdjustmentFinanceConfirmation;
use App\Models\RegistrationProposalVersion;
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
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class ExternallyArrangedOnlyEnrollmentFlowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());

        foreach ([User::StaffRoleRegistrar, User::StaffRoleAccounting, User::StaffRoleFaculty, 'student'] as $roleName) {
            $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            if ($roleName === User::StaffRoleRegistrar) {
                $role->syncPermissions([
                    Permission::findOrCreate('manage-schedules', 'web'),
                    Permission::findOrCreate('approve-documents', 'web'),
                ]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Mail::fake();
    }

    #[Test]
    public function special_term_externally_arranged_only_unblocks_standard_advised_cor_adjustment_drop_and_renders_timetable(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $adviser = $this->staff(User::StaffRoleFaculty);

        $setup = $this->createExternallyArrangedTermSetup(
            termType: Term::TypeSpecialTerm,
            termLabel: 'Special Term 2026',
            termEntryLabel: 'Special Term',
            yearLevel: '4',
            registrar: $registrar,
            adviser: $adviser,
        );

        /** @var Term $term */
        $term = $setup['term'];
        /** @var Program $program */
        $program = $setup['program'];
        /** @var CurriculumVersion $curriculum */
        $curriculum = $setup['curriculum'];
        /** @var Section $primarySection */
        $primarySection = $setup['primary_section'];
        /** @var Section $secondarySectionA */
        $secondarySectionA = $setup['secondary_section_a'];
        /** @var Section $secondarySectionB */
        $secondarySectionB = $setup['secondary_section_b'];

        $this->publishFeePlan($program, $term, $accounting);

        // Waiting Standard Curriculum case started BEFORE Step 4 opens classes (Special Term exempts start gate).
        $waitingProfile = $this->createStudentProfile($program, $curriculum, $term);
        $waitingCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $waitingProfile,
            $term,
            $registrar,
            'RegistrarAssisted',
        );
        $this->assertNull($waitingCase->fresh()->current_proposal_version_id);

        // REAL Step 4: OpenExternallyArrangedClasses (NO factory-seeding PublishedTimetableVersion).
        $result = app(OpenExternallyArrangedClasses::class)->execute($term, $registrar);

        $this->assertSame(3, $result['opened_count']);
        $version = $result['version'];
        $this->assertInstanceOf(PublishedTimetableVersion::class, $version);
        $this->assertSame(PublishedTimetableVersion::StatePublished, $version->state);
        $this->assertNull($version->schedule_run_id);
        $this->assertSame(
            OpenExternallyArrangedClasses::SourceModeExternallyArrangedOnly,
            $version->source_versions['mode'] ?? null,
        );
        $this->assertSame(
            0,
            PublishedTimetableMeeting::query()->where('published_timetable_version_id', $version->id)->count(),
        );
        $this->assertSame(0, SchedulingDemand::query()->whereHas('termOffering', fn ($q) => $q->where('term_id', $term->id))->count());
        $this->assertSame(Section::StateOpen, $primarySection->fresh()->state);
        $this->assertSame(TermOffering::StateScheduled, $primarySection->termOffering->fresh()->state);

        // Practicum adviser received the in-app open notification.
        $this->assertTrue(
            $adviser->notifications()->get()->contains(
                fn ($notification): bool => data_get($notification->data, 'title') === 'Externally arranged classes open',
            ),
        );

        // Waiting Standard Curriculum case was automatically prepared via RetryStandardRegistrationPreparation::afterCommit.
        $waitingRefreshed = $waitingCase->fresh('currentProposalVersion');
        $this->assertInstanceOf(RegistrationProposalVersion::class, $waitingRefreshed->currentProposalVersion);
        $this->assertContains($waitingRefreshed->currentProposalVersion->state, [
            RegistrationProposalVersion::StateIssued,
            RegistrationProposalVersion::StateConfirmed,
        ]);

        // TermTimetable renders cleanly with schedule_run_id = null (REG-T04 / REG-T06) without TypeError.
        $this->actingAs($registrar)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        $timetablePage = Livewire::withQueryParams(['termId' => $term->id, 'timetableState' => 'official'])
            ->test(TermTimetable::class)
            ->assertOk()
            ->assertSee('Classes are open for enrollment')
            ->assertSee('Open enrollments')
            ->assertDontSee('Open solver report')
            ->assertDontSee('Start a new whole-term draft');
        $this->assertNull($timetablePage->instance()->timetableReviewUrl(null));

        // 1) Standard Curriculum end-to-end: Start -> PrepareStandardRegistration -> Payment -> Finalize -> COR.
        $standardProfile = $this->createStudentProfile($program, $curriculum, $term);
        $standardCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $standardProfile,
            $term,
            $registrar,
            'RegistrarAssisted',
        );
        $standardCase = $standardCase->fresh(['currentProposalVersion.items', 'termAccount.assessments.obligations']);
        $this->assertInstanceOf(RegistrationProposalVersion::class, $standardCase->currentProposalVersion);
        $this->assertSame($version->id, (int) $standardCase->currentProposalVersion->published_timetable_version_id);
        $this->assertCount(2, $standardCase->currentProposalVersion->items);

        $this->verifyFullEnrollmentPayment($standardCase, $standardProfile->user, $accounting, 'PAY-ST-STD-001');
        $standardOfficial = app(FinalizeOfficialEnrollment::class)->execute($standardCase->fresh(), $registrar);
        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $standardOfficial->canonical_outcome);

        $standardCor = app(BuildCorOutput::class)->forEnrollment($standardOfficial, $registrar, BuildCorOutput::CopyRegistrar);
        $this->assertTrue($standardCor['available']);
        $this->assertCount(2, $standardCor['subjects']);
        $this->assertSame('No recurring meeting', $standardCor['subjects'][0]['day']);
        $this->assertSame('Not applicable', $standardCor['subjects'][0]['time']);
        $this->assertSame('Externally arranged', $standardCor['subjects'][0]['room']);
        $this->assertSame('Externally arranged', $standardCor['subjects'][0]['instructor']);
        $this->assertStringContainsString('(Externally arranged)', (string) $standardCor['summary']['course_delivery_mix']);

        // 2) Individually Advised end-to-end: Start -> RegistrationClassChoices -> Proposal -> Place -> Assess -> Issue -> Confirm -> Finalize -> COR -> Adjustment -> Drop.
        $advisedProfile = $this->createStudentProfile($program, $curriculum, $term, requireAdvising: true, registrar: $registrar);
        $advisedCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $advisedProfile,
            $term,
            $registrar,
            'RegistrarAssisted',
        );
        $this->assertSame(Enrollment::SelectionIndividuallyAdvised, $advisedCase->selection_basis);

        $choices = app(RegistrationClassChoices::class)->forCase($advisedCase);
        $offeredSectionIds = $choices['sections']->pluck('id')->all();
        $this->assertContains($primarySection->id, $offeredSectionIds);
        $this->assertContains($secondarySectionA->id, $offeredSectionIds);
        $this->assertContains($secondarySectionB->id, $offeredSectionIds);
        $descriptions = app(RegistrationClassChoices::class)->sectionDescriptions($advisedCase, $choices);
        $this->assertStringContainsString('Externally arranged · no recurring meeting', $descriptions[$primarySection->id]);

        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $advisedCase,
            $registrar,
            [$primarySection->id, $secondarySectionA->id],
            (int) $advisedCase->lock_version,
        );
        app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);
        $assessment = app(RecordAuthorizedIndividualAssessment::class)->execute(
            $advisedCase->fresh(),
            $accounting,
            Assessment::CategorySpecialTerm,
            'ACT-ST-EXT-001',
            CarbonImmutable::now('Asia/Manila'),
            [['code' => 'OJT-FEE', 'label' => 'Externally arranged practicum fee', 'amount' => '4500.00']],
            [[
                'code' => 'ENROLLMENT',
                'label' => 'Enrollment payment',
                'purpose' => 'Enrollment',
                'amount' => '4500.00',
                'due_at' => now()->addWeek()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
        );
        $issued = app(IssueRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        app(ConfirmRegistrationProposal::class)->execute($issued, $advisedProfile->user);

        $this->verifyFullEnrollmentPayment($advisedCase->fresh(), $advisedProfile->user, $accounting, 'PAY-ST-ADV-001', $assessment);
        $advisedOfficial = app(FinalizeOfficialEnrollment::class)->execute($advisedCase->fresh(), $registrar);
        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $advisedOfficial->canonical_outcome);
        $this->assertCount(2, $advisedOfficial->courseEnrollments()->where('is_current', true)->get());

        $advisedCor = app(BuildCorOutput::class)->forEnrollment($advisedOfficial, $advisedProfile->user, BuildCorOutput::CopyStudent, true);
        $this->assertTrue($advisedCor['available']);
        $this->assertCount(2, $advisedCor['subjects']);

        // Adjustment: ClassChange secondarySectionA -> secondarySectionB.
        $currentSecondaryCourse = $advisedOfficial->courseEnrollments()
            ->where('section_id', $secondarySectionA->id)
            ->where('is_current', true)
            ->sole();
        $adjustmentProposal = app(PrepareRegistrationProposal::class)->execute(
            $advisedOfficial->fresh(),
            $registrar,
            [$primarySection->id, $secondarySectionB->id],
            (int) $advisedOfficial->fresh()->lock_version,
            purpose: RegistrationProposalVersion::PurposeAdjustment,
        );
        $issuedAdjustment = app(IssueRegistrationProposal::class)->execute($adjustmentProposal, $registrar);
        app(ConfirmRegistrationProposal::class)->execute($issuedAdjustment, $advisedProfile->user);
        $financeConfirmation = app(RecordRegistrationAdjustmentFinanceConfirmation::class)->execute(
            $advisedOfficial->fresh(),
            $currentSecondaryCourse,
            $secondarySectionB,
            $accounting,
        );
        app(ApplyRegistrationAdjustment::class)->execute(
            $advisedOfficial->fresh(),
            $issuedAdjustment->fresh(),
            $registrar,
            RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
            'ADJ-ST-EXT-001',
            financialConfirmation: $financeConfirmation,
        );

        $afterAdjustment = $advisedOfficial->fresh(['currentCorVersion', 'courseEnrollments']);
        $this->assertSame(2, (int) $afterAdjustment->currentCorVersion->version);
        $adjustedCor = app(BuildCorOutput::class)->forEnrollment($afterAdjustment, $registrar, BuildCorOutput::CopyRegistrar);
        $this->assertTrue($adjustedCor['available']);
        $this->assertContains($secondarySectionB->code, collect($adjustedCor['subjects'])->pluck('section')->all());

        // Course Drop: drop secondarySectionB while keeping primarySection active.
        $courseToDrop = $afterAdjustment->courseEnrollments()
            ->where('section_id', $secondarySectionB->id)
            ->where('is_current', true)
            ->sole();
        app(RecordCourseDrop::class)->execute(
            $afterAdjustment,
            $courseToDrop,
            $registrar,
            'Student dropped optional practicum seminar during drop window.',
            'DROP-ST-EXT-001',
        );

        $this->assertSame(CourseEnrollment::StatusDropped, $courseToDrop->fresh()->status);
        $this->assertFalse($courseToDrop->fresh()->is_current);
        $afterDrop = $afterAdjustment->fresh('currentCorVersion');
        $this->assertSame(3, (int) $afterDrop->currentCorVersion->version);
        $droppedCor = app(BuildCorOutput::class)->forEnrollment($afterDrop, $registrar, BuildCorOutput::CopyRegistrar);
        $this->assertTrue($droppedCor['available']);
        $this->assertCount(1, $droppedCor['subjects']);
        $this->assertSame($primarySection->code, $droppedCor['subjects'][0]['section']);
    }

    #[Test]
    public function regular_semester_externally_arranged_only_unblocks_readiness_and_completes_full_enrollment_cor_adjustment_and_drop(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $adviser = $this->staff(User::StaffRoleFaculty);

        $setup = $this->createExternallyArrangedTermSetup(
            termType: Term::TypeSecondSemester,
            termLabel: 'Second Semester 2026',
            termEntryLabel: 'Second Semester',
            yearLevel: '4',
            registrar: $registrar,
            adviser: $adviser,
        );

        /** @var Term $term */
        $term = $setup['term'];
        /** @var Program $program */
        $program = $setup['program'];
        /** @var CurriculumVersion $curriculum */
        $curriculum = $setup['curriculum'];
        /** @var Section $primarySection */
        $primarySection = $setup['primary_section'];
        /** @var Section $secondarySectionA */
        $secondarySectionA = $setup['secondary_section_a'];
        /** @var Section $secondarySectionB */
        $secondarySectionB = $setup['secondary_section_b'];

        $this->publishFeePlan($program, $term, $accounting);

        // Before opening externally arranged classes, Regular Semester readiness reports missing_timetable.
        $readinessBefore = app(EnrollmentStartReadinessQuery::class)->evaluate($term, $program);
        $this->assertFalse($readinessBefore['ready']);
        $this->assertSame('missing_timetable', $readinessBefore['blocked_code']);
        $this->assertTrue($readinessBefore['missing_timetable']);
        $this->assertFalse($readinessBefore['missing_fee_plan']);

        $standardProfile = $this->createStudentProfile($program, $curriculum, $term);
        try {
            app(StartRegistrationCase::class)->forContinuingStudent(
                $standardProfile,
                $term,
                $registrar,
                'RegistrarAssisted',
            );
            $this->fail('Expected ValidationException before externally arranged classes are opened in a Regular Semester.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('enrollments', [
                'student_profile_id' => $standardProfile->id,
                'term_id' => $term->id,
            ]);
        }

        // REAL Step 4: OpenExternallyArrangedClasses unblocks Regular Semester without a solver run.
        $opened = app(OpenExternallyArrangedClasses::class)->execute($term, $registrar);
        $version = $opened['version'];
        $this->assertInstanceOf(PublishedTimetableVersion::class, $version);
        $this->assertNull($version->schedule_run_id);
        $this->assertSame(PublishedTimetableVersion::StatePublished, $version->state);
        $this->assertSame(
            0,
            PublishedTimetableMeeting::query()->where('published_timetable_version_id', $version->id)->count(),
        );

        // Calling OpenExternallyArrangedClasses again with unchanged sections is idempotent.
        $reopened = app(OpenExternallyArrangedClasses::class)->execute($term, $registrar);
        $this->assertSame($version->id, $reopened['version']?->id);

        // Readiness is now ready for Regular Semester pure externally-arranged term.
        $readinessAfter = app(EnrollmentStartReadinessQuery::class)->evaluate($term, $program);
        $this->assertTrue($readinessAfter['ready']);
        $this->assertTrue($readinessAfter['has_published_timetable']);
        $this->assertFalse($readinessAfter['missing_timetable']);
        $this->assertNull($readinessAfter['blocked_code']);

        // TermTimetable renders cleanly for Regular Semester with null schedule_run_id.
        $this->actingAs($registrar)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar]);
        Livewire::withQueryParams(['termId' => $term->id])
            ->test(TermTimetable::class)
            ->assertOk()
            ->assertSee('Classes are open for enrollment')
            ->assertDontSee('Open solver report');

        // 1) Standard Curriculum flow.
        $standardCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $standardProfile,
            $term,
            $registrar,
            'RegistrarAssisted',
        );
        $standardCase = $standardCase->fresh(['currentProposalVersion.items', 'termAccount.assessments.obligations']);
        $this->assertInstanceOf(RegistrationProposalVersion::class, $standardCase->currentProposalVersion);
        $this->assertSame($version->id, (int) $standardCase->currentProposalVersion->published_timetable_version_id);
        $this->assertCount(2, $standardCase->currentProposalVersion->items);

        $this->verifyFullEnrollmentPayment($standardCase, $standardProfile->user, $accounting, 'PAY-REG-STD-001');
        $standardOfficial = app(FinalizeOfficialEnrollment::class)->execute($standardCase->fresh(), $registrar);
        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $standardOfficial->canonical_outcome);

        $standardCor = app(BuildCorOutput::class)->forEnrollment($standardOfficial, $standardProfile->user, BuildCorOutput::CopyStudent, true);
        $this->assertTrue($standardCor['available']);
        $this->assertCount(2, $standardCor['subjects']);
        $this->assertSame('Externally arranged', $standardCor['subjects'][0]['modality']);

        // 2) Individually Advised flow + Adjustment + Course Drop.
        $advisedProfile = $this->createStudentProfile($program, $curriculum, $term, requireAdvising: true, registrar: $registrar);
        $advisedCase = app(StartRegistrationCase::class)->forContinuingStudent(
            $advisedProfile,
            $term,
            $registrar,
            'RegistrarAssisted',
        );
        $choices = app(RegistrationClassChoices::class)->forCase($advisedCase);
        $this->assertCount(3, $choices['sections']);

        $proposal = app(PrepareRegistrationProposal::class)->execute(
            $advisedCase,
            $registrar,
            [$primarySection->id, $secondarySectionA->id],
            (int) $advisedCase->lock_version,
        );
        app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);
        $assessment = app(CreateAssessmentFromPublishedFeePlan::class)->execute($advisedCase->fresh(), $accounting);
        $issued = app(IssueRegistrationProposal::class)->execute($proposal->fresh(), $registrar);
        app(ConfirmRegistrationProposal::class)->execute($issued, $advisedProfile->user);

        $this->verifyFullEnrollmentPayment($advisedCase->fresh(), $advisedProfile->user, $accounting, 'PAY-REG-ADV-001', $assessment);
        $advisedOfficial = app(FinalizeOfficialEnrollment::class)->execute($advisedCase->fresh(), $registrar);
        $this->assertSame(Enrollment::OutcomeOfficiallyEnrolled, $advisedOfficial->canonical_outcome);

        $currentSecondaryCourse = $advisedOfficial->courseEnrollments()
            ->where('section_id', $secondarySectionA->id)
            ->where('is_current', true)
            ->sole();
        $adjustmentProposal = app(PrepareRegistrationProposal::class)->execute(
            $advisedOfficial->fresh(),
            $registrar,
            [$primarySection->id, $secondarySectionB->id],
            (int) $advisedOfficial->fresh()->lock_version,
            purpose: RegistrationProposalVersion::PurposeAdjustment,
        );
        $issuedAdjustment = app(IssueRegistrationProposal::class)->execute($adjustmentProposal, $registrar);
        app(ConfirmRegistrationProposal::class)->execute($issuedAdjustment, $advisedProfile->user);
        $financeConfirmation = app(RecordRegistrationAdjustmentFinanceConfirmation::class)->execute(
            $advisedOfficial->fresh(),
            $currentSecondaryCourse,
            $secondarySectionB,
            $accounting,
        );
        app(ApplyRegistrationAdjustment::class)->execute(
            $advisedOfficial->fresh(),
            $issuedAdjustment->fresh(),
            $registrar,
            RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost,
            'ADJ-REG-EXT-001',
            financialConfirmation: $financeConfirmation,
        );

        $afterAdjustment = $advisedOfficial->fresh(['currentCorVersion', 'courseEnrollments']);
        $courseToDrop = $afterAdjustment->courseEnrollments()
            ->where('section_id', $secondarySectionB->id)
            ->where('is_current', true)
            ->sole();
        app(RecordCourseDrop::class)->execute(
            $afterAdjustment,
            $courseToDrop,
            $registrar,
            'Approved practicum seminar drop.',
            'DROP-REG-EXT-001',
        );

        $finalCor = app(BuildCorOutput::class)->forEnrollment($afterAdjustment->fresh(), $registrar, BuildCorOutput::CopyRegistrar);
        $this->assertTrue($finalCor['available']);
        $this->assertCount(1, $finalCor['subjects']);
        $this->assertSame($primarySection->code, $finalCor['subjects'][0]['section']);

        // Closed term guard on OpenExternallyArrangedClasses.
        $term->update(['state' => Term::StateClosed]);
        $this->expectException(ValidationException::class);
        app(OpenExternallyArrangedClasses::class)->execute($term->fresh(), $registrar);
    }

    /**
     * @return array{
     *     term: Term,
     *     program: Program,
     *     curriculum: CurriculumVersion,
     *     primary_section: Section,
     *     secondary_section_a: Section,
     *     secondary_section_b: Section,
     * }
     */
    private function createExternallyArrangedTermSetup(
        string $termType,
        string $termLabel,
        string $termEntryLabel,
        string $yearLevel,
        User $registrar,
        User $adviser,
    ): array {
        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(10)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);

        $term = Term::factory()->for($academicYear)->create([
            'label' => $termLabel,
            'type' => $termType,
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'registration_applicability' => 'AllEligible',
            'default_max_units' => 24,
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'administrative_starts_on' => now()->subMonth()->toDateString(),
            'administrative_ends_on' => now()->addMonths(4)->toDateString(),
            'classes_start_on' => now()->toDateString(),
            'classes_end_on' => now()->addMonths(3)->toDateString(),
            'activated_at' => now(),
        ]);

        TermTeachingGridRow::factory()->for($package, 'package')->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        foreach ([
            TermCalendarWindow::TypeEnrollment,
            TermCalendarWindow::TypeEnrollmentAdjustment,
            TermCalendarWindow::TypeCourseDrop,
            TermCalendarWindow::TypeGradeEntry,
        ] as $windowType) {
            TermCalendarWindow::factory()->for($package, 'package')->create([
                'window_type' => $windowType,
                'opens_on' => now()->subDay()->toDateString(),
                'closes_on' => now()->addMonth()->toDateString(),
                'cutoff_at' => '23:59:59',
            ]);
        }

        $program = Program::factory()->create([
            'is_active' => true,
        ]);
        $curriculum = CurriculumVersion::factory()->for($program)->create([
            'state' => CurriculumVersion::StateActive,
        ]);
        $cohort = TermCohort::factory()->for($term)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'year_level' => (int) $yearLevel,
            'reference' => $program->code.'-'.$yearLevel.'A',
            'state' => 'Confirmed',
            'confirmed_count' => 25,
            'confirmed_at' => now(),
        ]);
        $alternateCohort = TermCohort::factory()->for($term)->for($program)->create([
            'curriculum_version_id' => $curriculum->id,
            'year_level' => (int) $yearLevel,
            'reference' => $program->code.'-'.$yearLevel.'B',
            'state' => 'Confirmed',
            'confirmed_count' => 25,
            'confirmed_at' => now(),
        ]);

        $primaryCourse = Course::factory()->create(['state' => Course::StateActive]);
        $primarySpec = CourseSpecification::factory()->for($primaryCourse)->create([
            'title' => 'Practicum Immersion (300 Hours)',
            'credit_units' => 6,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $primaryEntry = CurriculumEntry::factory()->for($curriculum)->for($primarySpec, 'courseSpecification')->create([
            'year_level' => $yearLevel,
            'term_label' => $termEntryLabel,
            'term_type' => $termType,
            'sequence' => 1,
        ]);
        $primaryOffering = TermOffering::factory()->for($term)->for($primaryEntry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'expected_count' => 25,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $primarySection = $this->createAndConfirmExternalSection($primaryOffering, $package, $primarySpec, 'OJT1-A', $cohort, $registrar);
        app(ManageTeachingAssignment::class)->designate($primarySection, $adviser, $registrar, 'ADV-'.$primarySection->id);

        $secondaryCourse = Course::factory()->create(['state' => Course::StateActive]);
        $secondarySpec = CourseSpecification::factory()->for($secondaryCourse)->create([
            'title' => 'Practicum Synthesis Portfolio',
            'credit_units' => 3,
            'scheduling_treatment' => CourseSpecification::SchedulingExternallyArranged,
            'allowed_modalities' => [CourseSpecification::ModalityFaceToFace],
            'state' => CourseSpecification::StateActive,
        ]);
        $secondaryEntry = CurriculumEntry::factory()->for($curriculum)->for($secondarySpec, 'courseSpecification')->create([
            'year_level' => $yearLevel,
            'term_label' => $termEntryLabel,
            'term_type' => $termType,
            'sequence' => 2,
        ]);
        $secondaryOffering = TermOffering::factory()->for($term)->for($secondaryEntry, 'curriculumEntry')->create([
            'modality' => TermOffering::ModalityFaceToFace,
            'expected_count' => 25,
            'state' => TermOffering::StatePendingScheduling,
        ]);
        $secondarySectionA = $this->createAndConfirmExternalSection($secondaryOffering, $package, $secondarySpec, 'OJT2-A', $cohort, $registrar);
        $secondarySectionB = $this->createAndConfirmExternalSection($secondaryOffering, $package, $secondarySpec, 'OJT2-B', $alternateCohort, $registrar);

        return [
            'term' => $term,
            'program' => $program,
            'curriculum' => $curriculum,
            'primary_section' => $primarySection->fresh(),
            'secondary_section_a' => $secondarySectionA->fresh(),
            'secondary_section_b' => $secondarySectionB->fresh(),
        ];
    }

    private function createAndConfirmExternalSection(
        TermOffering $offering,
        TermCalendarPackage $package,
        CourseSpecification $spec,
        string $code,
        TermCohort $cohort,
        User $registrar,
    ): Section {
        $section = Section::factory()->for($offering, 'termOffering')->create([
            'term_calendar_package_id' => $package->id,
            'course_specification_id' => $spec->id,
            'code' => $code,
            'class_reference' => $code,
            'source' => Section::SourceRegular,
            'delivery_mode' => TermOffering::ModalityFaceToFace,
            'capacity' => 25,
            'state' => Section::StatePlanned,
            'confirmed_at' => null,
        ]);

        SectionDeliveryGroup::factory()->for($section)->create([
            'name' => $code,
            'expected_count' => 25,
            'modality' => TermOffering::ModalityFaceToFace,
            'state' => SectionDeliveryGroup::StateReady,
        ]);

        app(ConfirmClassOffering::class)->execute(
            $section,
            $registrar,
            [$cohort->id => 25],
        );

        return $section->fresh();
    }

    private function publishFeePlan(Program $program, Term $term, User $accounting): FeePlan
    {
        $plan = app(CreateFeePlanDraft::class)->execute(
            $program,
            $term,
            [['code' => 'TUITION', 'label' => 'Practicum Fee', 'category' => 'Tuition', 'amount' => '4500.00']],
            $accounting,
            [[
                'code' => 'ENROLLMENT',
                'label' => 'Enrollment payment',
                'purpose' => 'Enrollment',
                'amount' => '4500.00',
                'due_at' => now()->addWeek()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]],
        );

        return app(PublishFeePlan::class)->execute($plan, $accounting, 'AUTH-EXT-'.$term->id);
    }

    private function createStudentProfile(
        Program $program,
        CurriculumVersion $curriculum,
        Term $term,
        bool $requireAdvising = false,
        ?User $registrar = null,
    ): StudentProfile {
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');

        $profile = StudentProfile::factory()->for($program)->for($curriculum, 'curriculumVersion')->create([
            'user_id' => $studentUser->id,
            'entry_term_id' => $term->id,
            'entry_academic_year_id' => $term->academic_year_id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
            'academic_standing' => StudentProfile::StandingRegular,
        ]);

        if ($requireAdvising && $registrar instanceof User) {
            AcademicDecision::query()->create([
                'student_profile_id' => $profile->id,
                'term_id' => $term->id,
                'decision_type' => 'AdvisingRequired',
                'effect' => AcademicDecision::EffectAdvisingRequired,
                'state' => AcademicDecision::StateActive,
                'reason' => 'Registrar individual advising required for practicum load.',
                'authority_reference' => 'ADV-DEC-'.$profile->id,
                'effective_from' => today('Asia/Manila')->subDay()->toDateString(),
                'effective_until' => today('Asia/Manila')->addMonth()->toDateString(),
                'recorded_by' => $registrar->id,
                'recorded_at' => now(),
            ]);
        }

        return $profile->fresh('user');
    }

    private function verifyFullEnrollmentPayment(
        Enrollment $enrollment,
        User $student,
        User $accounting,
        string $reference,
        ?Assessment $assessment = null,
    ): void {
        $assessment ??= Assessment::query()
            ->with('obligations')
            ->where('enrollment_id', $enrollment->id)
            ->where('state', Assessment::StateActive)
            ->latest('version')
            ->firstOrFail();

        $obligation = $assessment->obligations()->where('required_for_enrollment', true)->firstOrFail();

        $evidence = PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $assessment->term_account_id,
            'assessment_id' => $assessment->id,
            'obligation_snapshot' => [['id' => $obligation->id]],
            'claimed_amount' => $obligation->amount,
            'channel' => 'gcash_manual',
            'paid_at' => now(),
            'payment_reference' => $reference,
            'checksum' => hash('sha256', $reference.'-'.uniqid('', true)),
            'submitted_by' => $student->id,
            'submitted_at' => now(),
        ]);

        app(ReviewPaymentEvidence::class)->verify(
            $evidence,
            $accounting,
            (string) $obligation->amount,
            $reference,
        );
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);

        return $user;
    }
}
