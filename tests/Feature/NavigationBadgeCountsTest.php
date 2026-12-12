<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\StudentLifecycle\LifecycleFinanceAction;
use App\Actions\SystemAdministration\SystemHealthPresenter;
use App\Filament\Applicant\Pages\Dashboard as ApplicantDashboard;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Pages\SystemHealth;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Student\Pages\Dashboard as StudentDashboard;
use App\Filament\Student\Pages\Enrollment as StudentEnrollmentPage;
use App\Filament\Student\Pages\Finance as StudentFinancePage;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\CourseEnrollment;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\IncCompletionSubmission;
use App\Models\PaymentEvidenceVersion;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalConfirmation;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\TranscriptRequest;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Queries\Admissions\AdmissionQueueCounts;
use App\Support\NavigationBadgeCounts;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NavigationBadgeCountsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', ...User::staffRoleNames()] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Role::findByName(User::StaffRoleRegistrar, 'web')->givePermissionTo([
            Permission::findOrCreate('approve-documents', 'web'),
            Permission::findOrCreate('manage-admission-setup', 'web'),
        ]);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);

        parent::tearDown();
    }

    public function test_accounting_sidebar_shows_rollup_and_action_queue_badges_only_when_positive(): void
    {
        $accounting = $this->staff(User::StaffRoleAccounting);
        $this->actingAs($accounting);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName());
        $baseline = $this->flattenNavigationItems($this->staffNavigation());
        $baselineUnique = (int) ($baseline['Student accounts']->getBadge() ?? 0);

        $this->assertNull($baseline['Overview']->getBadge());
        $this->assertNull($baseline['Fee plans']->getBadge());
        $this->assertNull($baseline['Payment channels']->getBadge());
        if ($baselineUnique === 0) {
            $this->assertNull($baseline['Student accounts']->getBadge());
        }

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName(), ['tab' => 'accounts']);
        $baselineChildren = $this->flattenNavigationItems($this->staffNavigation());
        $baselineAssessment = (int) ($baselineChildren['Assessment reviews']->getBadge() ?? 0);
        $baselineProof = (int) ($baselineChildren['Review receipts']->getBadge() ?? 0);
        $baselinePayment = (int) ($baselineChildren['Waiting for payment']->getBadge() ?? 0);
        $baselineChanges = (int) ($baselineChildren['Student status changes']->getBadge() ?? 0);
        $this->assertNull($baselineChildren['All student accounts']->getBadge());

        // Case 1: unassessed in-progress enrollment with ready proposal + submitted receipt (same enrollment -> deduplicated in rollup)
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Role::findOrCreate('student', 'web');
        $registrarActor = User::factory()->create(['status' => User::StatusActive]);
        $registrarActor->assignRole(User::StaffRoleRegistrar);
        $overlapTerm = Term::factory()->create(['state' => Term::StateActive]);
        $overlapPackage = TermCalendarPackage::factory()->for($overlapTerm)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($overlapPackage, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeek()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
        $overlapProfile = StudentProfile::factory()->create();
        $overlapProfile->user->update(['status' => User::StatusActive]);
        $overlapProfile->user->assignRole('student');
        $overlapEntry = CurriculumEntry::factory()->for($overlapProfile->curriculumVersion)->create();
        $overlapOffering = TermOffering::factory()->for($overlapTerm)->for($overlapEntry)->create(['state' => TermOffering::StateScheduled]);
        $overlapSection = Section::factory()->for($overlapOffering, 'termOffering')->create(['state' => Section::StateOpen]);
        $overlapTimetable = PublishedTimetableVersion::factory()->for($overlapTerm)->create();
        PublishedTimetableMeeting::factory()->for($overlapTimetable, 'timetableVersion')->create(['section_id' => $overlapSection->id]);
        $overlapCase = Enrollment::query()->create([
            'credential_user_id' => $overlapProfile->user_id,
            'admission_application_id' => null,
            'student_profile_id' => $overlapProfile->id,
            'term_id' => $overlapTerm->id,
            'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_review',
            'student_type' => null,
            'started_by' => $overlapProfile->user_id,
            'start_method' => Enrollment::StartSelfService,
            'started_at' => now(),
            'status_reason' => 'Registration Case started from authoritative source facts.',
        ]);
        RegistrationCaseEvent::query()->create([
            'enrollment_id' => $overlapCase->id,
            'sequence' => 1,
            'event_type' => 'Started',
            'from_outcome' => null,
            'to_outcome' => Enrollment::OutcomeInProgress,
            'reason' => Enrollment::StartSelfService,
            'actor_id' => $overlapProfile->user_id,
            'recorded_at' => now(),
        ]);
        $overlapCase->refresh();
        $overlapProposal = app(PrepareRegistrationProposal::class)->execute($overlapCase->fresh(), $registrarActor, [$overlapSection->id], $overlapCase->fresh()->lock_version);
        app(PlaceRegistrationProposal::class)->execute($overlapProposal, $registrarActor);
        $overlapCase = $overlapCase->fresh();
        $overlapAccount = TermAccount::factory()->create(['enrollment_id' => $overlapCase->id]);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $overlapAccount->id,
            'state' => PaymentEvidenceVersion::StateSubmitted,
            'checksum' => hash('sha256', 'nav-badge-overlap-proof'),
        ]);

        // Case 2: assessed official enrollment with pending student status change
        $changeCase = Enrollment::factory()->create([
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);
        $changeAccount = TermAccount::factory()->create(['enrollment_id' => $changeCase->id]);
        Assessment::factory()->create([
            'enrollment_id' => $changeCase->id,
            'term_account_id' => $changeAccount->id,
            'state' => Assessment::StateActive,
            'version' => 1,
            'source_proposal_version_id' => $changeCase->current_proposal_version_id,
        ]);
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $changeCase->id,
            'student_profile_id' => $changeCase->student_profile_id,
            'term_id' => $changeCase->term_id,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        app(LifecycleFinanceAction::class)->execute($change, $accounting);

        // Case 3: assessed in-progress enrollment waiting for enrollment payment (no submitted receipt)
        $paymentCase = Enrollment::factory()->create([
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $paymentProposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $paymentCase->id,
            'state' => RegistrationProposalVersion::StateConfirmed,
        ]);
        $paymentCase->update(['current_proposal_version_id' => $paymentProposal->id]);
        $paymentAccount = TermAccount::factory()->create(['enrollment_id' => $paymentCase->id]);
        $paymentAssessment = Assessment::factory()->create([
            'enrollment_id' => $paymentCase->id,
            'term_account_id' => $paymentAccount->id,
            'state' => Assessment::StateActive,
            'version' => 1,
            'source_proposal_version_id' => $paymentProposal->id,
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $paymentAssessment->id,
            'amount' => '5000.00',
            'due_at' => now()->addWeek(),
            'required_for_enrollment' => true,
        ]);

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName());
        $overviewItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertSame((string) ($baselineUnique + 3), $overviewItems['Student accounts']->getBadge());
        $this->assertSame('warning', $overviewItems['Student accounts']->getBadgeColor());
        $this->assertStringContainsString('waiting for payment', (string) $overviewItems['Student accounts']->getBadgeTooltip());
        $this->assertNull($overviewItems['Overview']->getBadge());
        $this->assertNull($overviewItems['Fee plans']->getBadge());
        $this->assertNull($overviewItems['Payment channels']->getBadge());

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName(), ['tab' => 'awaiting_payment']);
        $expandedItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertTrue($expandedItems['Student accounts']->isActive());
        $this->assertTrue($expandedItems['Waiting for payment']->isActive());
        $this->assertFalse($expandedItems['Overview']->isActive());
        $this->assertFalse($expandedItems['All student accounts']->isActive());
        $this->assertFalse($expandedItems['Assessment reviews']->isActive());
        $this->assertFalse($expandedItems['Review receipts']->isActive());
        $this->assertFalse($expandedItems['Student status changes']->isActive());
        $this->assertNull($expandedItems['All student accounts']->getBadge());
        $this->assertSame((string) ($baselineAssessment + 1), $expandedItems['Assessment reviews']->getBadge());
        $this->assertSame('warning', $expandedItems['Assessment reviews']->getBadgeColor());
        $this->assertSame((string) ($baselineProof + 1), $expandedItems['Review receipts']->getBadge());
        $this->assertSame('warning', $expandedItems['Review receipts']->getBadgeColor());
        $this->assertSame((string) ($baselinePayment + 1), $expandedItems['Waiting for payment']->getBadge());
        $this->assertSame('warning', $expandedItems['Waiting for payment']->getBadgeColor());
        $this->assertSame((string) ($baselineChanges + 1), $expandedItems['Student status changes']->getBadge());
        $this->assertSame('warning', $expandedItems['Student status changes']->getBadgeColor());
    }

    public function test_registrar_sidebar_updates_admissions_enrollment_and_grades_badges(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $this->actingAs($registrar);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->resolveCurrentAdminPage(ListAdmissionApplications::getRouteName(), ['tab' => AdmissionQueueCounts::NeedsReview]);
        $baselineAdmissions = $this->flattenNavigationItems($this->staffNavigation());
        $baselineNeedsReview = (int) ($baselineAdmissions['Needs review']->getBadge() ?? 0);
        $baselineEnrollments = (int) ($baselineAdmissions['Enrollment']->getBadge() ?? 0);
        $baselineGrades = (int) ($baselineAdmissions['Grades & Records']->getBadge() ?? 0);

        AdmissionApplication::factory()->submitted()->create();
        AdmissionApplication::factory()->create([
            'application_state' => AdmissionApplication::StateWithdrawn,
        ]);

        // Actionable in-progress enrollment (prepare subjects) vs non-actionable official enrollment
        Enrollment::factory()->create(['canonical_outcome' => Enrollment::OutcomeInProgress]);
        $officialEnrollment = Enrollment::factory()->create(['canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled]);

        // Submitted roster + submitted INC completion + open TOR request
        $roster = GradeRoster::factory()->create(['state' => GradeRoster::StateSubmitted]);
        $courseEnrollment = CourseEnrollment::factory()->create([
            'enrollment_id' => $officialEnrollment->id,
            'term_offering_id' => $roster->term_offering_id,
            'section_id' => $roster->section_id,
        ]);
        $row = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
            'current_outcome_code' => 'INC',
            'released_at' => now(),
        ]);
        $outcomeEvent = GradeOutcomeEvent::factory()->create([
            'grade_roster_row_id' => $row->id,
            'result_code' => 'INC',
            'released_at' => now(),
        ]);
        IncCompletionSubmission::query()->create([
            'grade_outcome_event_id' => $outcomeEvent->id,
            'proposed_result' => '2.00',
            'completion_note' => 'Completed requirement.',
            'state' => IncCompletionSubmission::StateSubmitted,
            'controlling_result_event_id' => $outcomeEvent->id,
            'submitted_by' => $registrar->id,
            'submitted_at' => now(),
        ]);
        TranscriptRequest::factory()->create(['state' => TranscriptRequest::StateOpen]);

        $this->resolveCurrentAdminPage(ListAdmissionApplications::getRouteName(), ['tab' => AdmissionQueueCounts::NeedsReview]);
        $admissionsItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertSame((string) ($baselineNeedsReview + 1), $admissionsItems['Needs review']->getBadge());
        $this->assertArrayNotHasKey('Closed applications', $admissionsItems);
        $this->assertArrayNotHasKey('Expired applications', $admissionsItems);
        $this->assertSame((string) ($baselineEnrollments + 1), $admissionsItems['Enrollment']->getBadge());
        $this->assertSame('warning', $admissionsItems['Enrollment']->getBadgeColor());
        $this->assertSame((string) ($baselineGrades + 3), $admissionsItems['Grades & Records']->getBadge());
        $this->assertSame('warning', $admissionsItems['Grades & Records']->getBadgeColor());

        $this->resolveCurrentAdminPage(GradesAndCompletion::getRouteName(), ['viewTab' => 'grade-review']);
        $gradesItems = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertNotNull($gradesItems['Class grades']->getBadge());
        $this->assertNotNull($gradesItems['INC & Corrections']->getBadge());
        $this->assertNotNull($gradesItems['Completion & TOR']->getBadge());
        $this->assertNull($gradesItems['Student records']->getBadge());
        $this->assertNull($gradesItems['Lifecycle']->getBadge());
        $this->assertNull($gradesItems['Term Planning']->getBadge());
    }

    public function test_faculty_sidebar_badges_only_actionable_grade_rosters(): void
    {
        $faculty = $this->staff(User::StaffRoleFaculty);
        $registrar = $this->staff(User::StaffRoleRegistrar);

        $returnedRoster = GradeRoster::factory()->create([
            'faculty_user_id' => $faculty->id,
            'state' => GradeRoster::StateReturned,
        ]);
        $releasedRoster = GradeRoster::factory()->create([
            'faculty_user_id' => $faculty->id,
            'state' => GradeRoster::StateReleased,
        ]);

        foreach ([$returnedRoster, $releasedRoster] as $roster) {
            ClassOfferingTeachingAssignment::query()->create([
                'term_offering_id' => $roster->term_offering_id,
                'section_id' => $roster->section_id,
                'faculty_user_id' => $faculty->id,
                'role' => ClassOfferingTeachingAssignment::RoleDesignated,
                'state' => ClassOfferingTeachingAssignment::StateActive,
                'assigned_by' => $registrar->id,
                'authority_reference' => 'NAV-BADGE-FACULTY-TEST',
                'effective_at' => now(),
            ]);
        }

        $this->actingAs($faculty);
        session()->put(WorkspaceContextResolver::SessionKey, User::StaffRoleFaculty);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->resolveCurrentAdminPage(GradesAndCompletion::getRouteName());

        $items = $this->flattenNavigationItems($this->staffNavigation());
        $this->assertSame('1', $items['Class list & grades']->getBadge());
        $this->assertSame('warning', $items['Class list & grades']->getBadgeColor());
        $this->assertNull($items['My schedule']->getBadge());
        $this->assertNull($items['My availability']->getBadge());
    }

    public function test_student_and_applicant_sidebars_badge_only_direct_learner_actions(): void
    {
        $student = User::factory()->create(['status' => User::StatusActive]);
        $student->assignRole('student');
        $profile = StudentProfile::factory()->create(['user_id' => $student->id]);
        $case = Enrollment::factory()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $proposal = RegistrationProposalVersion::factory()->create([
            'enrollment_id' => $case->id,
            'state' => RegistrationProposalVersion::StateIssued,
        ]);
        $case->update(['current_proposal_version_id' => $proposal->id]);

        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'credential_user_id' => $student->id,
            'term_id' => $case->term_id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
            'version' => 1,
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'amount' => '5000.00',
            'due_at' => now()->subDay(),
            'required_for_enrollment' => true,
        ]);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'state' => PaymentEvidenceVersion::StateRejected,
            'checksum' => hash('sha256', 'nav-badge-student-rejected'),
        ]);

        $this->actingAs($student);
        Filament::setCurrentPanel(Filament::getPanel('student'));
        $this->resolveCurrentPanelPage('student', StudentEnrollmentPage::getRouteName(Filament::getPanel('student')));

        $studentEnrollmentNav = $this->flattenNavigationItems($this->studentNavigation());
        $this->assertNull($studentEnrollmentNav['Overview']->getBadge());
        $this->assertNull($studentEnrollmentNav['Grades']->getBadge());
        $this->assertSame('1', $studentEnrollmentNav['Enrollment']->getBadge());
        $this->assertSame('warning', $studentEnrollmentNav['Enrollment']->getBadgeColor());
        $this->assertArrayNotHasKey('Current registration', $studentEnrollmentNav);
        $this->assertArrayNotHasKey('Certificate (COR)', $studentEnrollmentNav);
        $this->assertNull($studentEnrollmentNav['Class schedule']->getBadge());
        $this->assertSame('1', $studentEnrollmentNav['Fees and payments']->getBadge());
        $this->assertSame('warning', $studentEnrollmentNav['Fees and payments']->getBadgeColor());

        $this->resolveCurrentPanelPage('student', StudentFinancePage::getRouteName(Filament::getPanel('student')));
        $studentFinanceNav = $this->flattenNavigationItems($this->studentNavigation());
        $this->assertSame('1', $studentFinanceNav['Fees and payments']->getBadge());
        $this->assertArrayNotHasKey('This term', $studentFinanceNav);
        $this->assertArrayNotHasKey('Past statements', $studentFinanceNav);

        // Confirming the proposal clears the Enrollment badge once confirmed
        RegistrationProposalConfirmation::factory()->create([
            'registration_proposal_version_id' => $proposal->id,
            'learner_user_id' => $student->id,
        ]);
        $this->resolveCurrentPanelPage('student', StudentDashboard::getRouteName(Filament::getPanel('student')));
        $confirmedNav = $this->flattenNavigationItems($this->studentNavigation());
        $this->assertNull($confirmedNav['Enrollment']->getBadge());

        // Applicant panel: action_needed shows badge; submitted shows no badge
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $application = AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'application_state' => AdmissionApplication::StateActionNeeded,
        ]);

        $this->actingAs($applicant);
        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $this->resolveCurrentPanelPage('applicant', ApplicantDashboard::getRouteName(Filament::getPanel('applicant')));

        $applicantNav = $this->flattenNavigationItems($this->applicantNavigation());
        $this->assertNull($applicantNav['Application status']->getBadge());
        $this->assertSame('1', $applicantNav['My application']->getBadge());
        $this->assertSame('warning', $applicantNav['My application']->getBadgeColor());

        $application->update(['application_state' => AdmissionApplication::StateSubmitted]);
        $submittedApplicantNav = $this->flattenNavigationItems($this->applicantNavigation());
        $this->assertNull($submittedApplicantNav['My application']->getBadge());
    }

    public function test_navigation_badge_counts_is_scoped_per_request_and_caches_non_health_probes(): void
    {
        $first = app(NavigationBadgeCounts::class);
        $second = app(NavigationBadgeCounts::class);
        $this->assertSame($first, $second);

        $this->resolveCurrentAdminPage(ListEnrollments::getRouteName());
        $afterRebind = app(NavigationBadgeCounts::class);
        $this->assertNotSame($first, $afterRebind);

        $captureCalls = 0;
        $fakePresenter = new class($captureCalls) extends SystemHealthPresenter
        {
            public function __construct(private int &$calls) {}

            public function capture(): array
            {
                $this->calls++;

                return [
                    'cards' => [
                        ['key' => 'database', 'status' => self::NeedsAttention, 'is_external' => false],
                    ],
                ];
            }
        };
        $this->app->instance(SystemHealthPresenter::class, $fakePresenter);
        Cache::forget('tala.nav.system_admin_health');

        try {
            $this->resolveCurrentAdminPage(ListEnrollments::getRouteName());
            $this->assertSame(['attention' => 1], app(NavigationBadgeCounts::class)->systemAdminHealth());
            $this->assertSame(1, $captureCalls);

            // Second non-health request hits the short-TTL cache instead of running live probes again.
            $this->resolveCurrentAdminPage(ListAdmissionApplications::getRouteName());
            $this->assertSame(['attention' => 1], app(NavigationBadgeCounts::class)->systemAdminHealth());
            $this->assertSame(1, $captureCalls);

            // Opening the System Health page itself bypasses the short-TTL cache for a live probe.
            $this->resolveCurrentAdminPage(SystemHealth::getRouteName());
            $this->assertSame(['attention' => 1], app(NavigationBadgeCounts::class)->systemAdminHealth());
            $this->assertSame(2, $captureCalls);
        } finally {
            Cache::forget('tala.nav.system_admin_health');
        }
    }

    public function test_placement_validator_batches_queries_across_proposal_items_and_reuses_loaded_confirmation(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeek()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create([
            'state' => PublishedTimetableVersion::StatePublished,
        ]);

        $buildConfirmedProposal = function (int $itemCount) use ($registrar, $term, $timetable): array {
            $profile = StudentProfile::factory()->create();
            $profile->user->update(['status' => User::StatusActive]);
            $profile->user->assignRole('student');

            $sectionIds = [];
            for ($i = 0; $i < $itemCount; $i++) {
                $entry = CurriculumEntry::factory()->for($profile->curriculumVersion)->create();
                $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
                $section = Section::factory()->for($offering, 'termOffering')->create([
                    'state' => Section::StateOpen,
                    'capacity' => 30,
                ]);
                PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create([
                    'section_id' => $section->id,
                    'day_of_week' => $i + 1,
                    'starts_at' => '08:00:00',
                    'ends_at' => '09:00:00',
                    'meeting_sequence' => 1,
                ]);
                $sectionIds[] = $section->id;
            }

            $enrollment = Enrollment::query()->create([
                'credential_user_id' => $profile->user_id,
                'admission_application_id' => null,
                'student_profile_id' => $profile->id,
                'term_id' => $term->id,
                'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
                'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'status' => 'pending_review',
                'student_type' => null,
                'started_by' => $profile->user_id,
                'start_method' => Enrollment::StartSelfService,
                'started_at' => now(),
                'status_reason' => 'Query-batching regression fixture.',
            ]);
            RegistrationCaseEvent::query()->create([
                'enrollment_id' => $enrollment->id,
                'sequence' => 1,
                'event_type' => 'Started',
                'from_outcome' => null,
                'to_outcome' => Enrollment::OutcomeInProgress,
                'reason' => Enrollment::StartSelfService,
                'actor_id' => $profile->user_id,
                'recorded_at' => now(),
            ]);

            $proposal = app(PrepareRegistrationProposal::class)->execute($enrollment->fresh(), $registrar, $sectionIds, $enrollment->fresh()->lock_version);
            app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);
            $proposal->update(['state' => RegistrationProposalVersion::StateIssued]);
            $proposal->update(['state' => RegistrationProposalVersion::StateConfirmed]);
            RegistrationProposalConfirmation::factory()->create([
                'registration_proposal_version_id' => $proposal->id,
                'learner_user_id' => $profile->user_id,
            ]);

            $loadedEnrollment = Enrollment::query()
                ->with([
                    'term',
                    'credentialUser',
                    'studentProfile',
                    'currentProposalVersion.confirmation',
                    'currentProposalVersion.curriculumVersion.program',
                    'currentProposalVersion.items.reservation',
                    'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
                    'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
                ])
                ->findOrFail($enrollment->id);

            return [$loadedEnrollment, $loadedEnrollment->currentProposalVersion];
        };

        [$oneItemEnrollment, $oneItemProposal] = $buildConfirmedProposal(1);
        [$threeItemEnrollment, $threeItemProposal] = $buildConfirmedProposal(3);

        $validator = app(RegistrationPlacementValidator::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $validator->assertCurrent($oneItemEnrollment, $oneItemProposal, requireConfirmation: true);
        $oneItemQueries = DB::getQueryLog();
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $validator->assertCurrent($threeItemEnrollment, $threeItemProposal, requireConfirmation: true);
        $threeItemQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $countQueriesForTable = static function (array $queries, string $table): int {
            return count(array_filter(
                $queries,
                static fn (array $entry): bool => preg_match('/from [`"]?'.preg_quote($table, '/').'[`"]?\b/i', (string) ($entry['query'] ?? '')) === 1,
            ));
        };

        $countCapacityQueries = static function (array $queries): int {
            return count(array_filter(
                $queries,
                static fn (array $entry): bool => preg_match('/from [`"]?course_enrollments[`"]?\b/i', (string) ($entry['query'] ?? '')) === 1
                    && str_contains((string) ($entry['query'] ?? ''), 'section_id'),
            ));
        };

        $this->assertSame(1, $countQueriesForTable($threeItemQueries, 'sections'));
        $this->assertSame(2, $countQueriesForTable($threeItemQueries, 'enrollment_seat_reservations'));
        $this->assertSame(1, $countQueriesForTable($threeItemQueries, 'published_timetable_meetings'));
        $this->assertSame(1, $countCapacityQueries($oneItemQueries));
        $this->assertSame(1, $countCapacityQueries($threeItemQueries));
        $this->assertSame(0, $countQueriesForTable($threeItemQueries, 'registration_proposal_confirmations'));
    }

    /**
     * @param  array<NavigationGroup>  $groups
     * @return array<string, NavigationItem>
     */
    private function flattenNavigationItems(array $groups): array
    {
        $flat = [];
        $walk = function (iterable $items) use (&$flat, &$walk): void {
            foreach ($items as $item) {
                $flat[$item->getLabel()] = $item;
                $children = $item->getChildItems();
                if ($children !== [] && $children !== null) {
                    $walk($children);
                }
            }
        };

        foreach ($groups as $group) {
            $walk($group->getItems());
        }

        return $flat;
    }

    /**
     * @param  array<string, bool|int|string>  $query
     */
    private function resolveCurrentAdminPage(string $routeName, array $query = []): void
    {
        $this->resolveCurrentPanelPage('admin', $routeName, $query);
    }

    /**
     * @param  array<string, bool|int|string>  $query
     */
    private function resolveCurrentPanelPage(string $panelPath, string $routeName, array $query = []): void
    {
        $route = new Route(['GET'], '/'.$panelPath.'/test-page', fn (): null => null);
        $route->name($routeName);
        $request = Request::create('http://localhost/'.$panelPath.'/test-page', 'GET', $query);
        $route->bind($request);
        $request->setRouteResolver(fn (): Route => $route);
        $this->app->instance('originalRequest', $request);
    }

    /**
     * @return array<NavigationGroup>
     */
    private function staffNavigation(): array
    {
        $method = new \ReflectionMethod(AdminPanelProvider::class, 'staffNavigation');

        return $method->invoke(new AdminPanelProvider($this->app), new NavigationBuilder)->getNavigation();
    }

    /**
     * @return array<NavigationGroup>
     */
    private function studentNavigation(): array
    {
        $this->app->forgetInstance(NavigationManager::class);
        $this->app->forgetInstance(NavigationBadgeCounts::class);

        return Filament::getPanel('student')->getNavigation();
    }

    /**
     * @return array<NavigationGroup>
     */
    private function applicantNavigation(): array
    {
        $this->app->forgetInstance(NavigationManager::class);
        $this->app->forgetInstance(NavigationBadgeCounts::class);

        return Filament::getPanel('applicant')->getNavigation();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['stored-code']);

        return $user;
    }
}
