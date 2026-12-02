<?php

namespace Tests\Feature;

use App\Filament\Applicant\Pages\Application;
use App\Filament\Applicant\Pages\ApplicationHistory;
use App\Filament\Applicant\Pages\Dashboard;
use App\Filament\Applicant\Pages\Enrollment as ApplicantEnrollment;
use App\Filament\Applicant\Pages\SubmissionReceipt;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\Enrollment;
use App\Models\Program;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\Term;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReturningApplicantMultiCycleReapplicationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('applicant', 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Mail::fake();
    }

    public function test_closed_applicant_sees_same_account_guidance_when_no_new_cycle_is_open(): void
    {
        [$cycle1, $program] = $this->createPublishedCycle(
            label: 'SY 2026-2027 1st Semester',
            opensAt: now()->subMonths(2),
            closesAt: now()->subMonth(),
            periodEndsAt: now()->subDay(),
        );
        $applicant = $this->createApplicant();
        $application = $this->createSubmittedApplication($applicant, $cycle1, $program);

        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $home = Livewire::actingAs($applicant)->test(Dashboard::class)
            ->assertSee('Application closed')
            ->assertSee('Sign in with this account when the next admission period opens to start a new application.')
            ->assertDontSee('Create a new account')
            ->assertDontSee('Start new application');

        $this->assertSame(
            'Sign in with this account when the next admission period opens to start a new application.',
            $home->instance()->nextAction($application->fresh()),
        );
        $this->assertStringContainsString(
            'Sign in with this account when the next admission period opens to start a new application.',
            $home->instance()->statusExplanation($application->fresh()),
        );
    }

    #[DataProvider('terminalStatesProvider')]
    public function test_returning_applicant_with_terminal_application_can_start_new_cycle_application(string $terminalCase): void
    {
        [$cycle1, $program1, $applicant, $app1] = $this->createTerminalApplication($terminalCase);
        [$cycle2] = $this->createPublishedCycle(
            label: 'SY 2026-2027 2nd Semester',
            opensAt: now()->subDay(),
            closesAt: now()->addMonth(),
        );

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $expectedNewUrl = Application::getUrl(['new' => 1], panel: 'applicant');

        Livewire::actingAs($applicant)->test(Dashboard::class)
            ->assertSee('Start new application')
            ->assertSee($cycle2->label)
            ->assertSeeHtml('href="'.$expectedNewUrl.'"')
            ->assertDontSee('Create a new account');

        $this->actingAs($applicant);
        $this->assertSame($expectedNewUrl, Application::getNavigationUrl());

        Livewire::actingAs($applicant)->test(Application::class, ['startNewApplication' => true])
            ->assertOk()
            ->assertNoRedirect()
            ->assertDontSee('Applications are currently closed');

        $this->assertTrue($app1->is(Livewire::actingAs($applicant)->test(Dashboard::class)->instance()->currentApplication()));
    }

    public function test_returning_applicant_not_admitted_while_cycle_still_open_can_start_in_another_open_cycle(): void
    {
        [$cycle1, $program1] = $this->createPublishedCycle(
            label: 'Cycle 1 Still Open',
            opensAt: now()->subWeek(),
            closesAt: now()->addWeek(),
        );
        $applicant = $this->createApplicant();
        $this->createSubmittedApplication($applicant, $cycle1, $program1, AdmissionApplication::StateNotAdmitted);

        [$cycle2] = $this->createPublishedCycle(
            label: 'Cycle 2 Open',
            opensAt: now()->subDay(),
            closesAt: now()->addMonth(),
        );

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $expectedNewUrl = Application::getUrl(['new' => 1], panel: 'applicant');

        $this->actingAs($applicant);
        $this->assertSame($expectedNewUrl, Application::getNavigationUrl());

        Livewire::actingAs($applicant)->test(Application::class, ['startNewApplication' => true])
            ->assertOk()
            ->assertNoRedirect();

        $this->assertStringContainsString($cycle2->label, Livewire::actingAs($applicant)->test(Dashboard::class)->html());
    }

    public function test_dashboard_and_navigation_prefer_open_cycle_application_and_preserve_prior_history(): void
    {
        [$cycle1, $program1, $applicant, $app1] = $this->createTerminalApplication('NotAdmitted');
        [$cycle2, $program2] = $this->createPublishedCycle(
            label: 'SY 2026-2027 2nd Semester',
            opensAt: now()->subDay(),
            closesAt: now()->addMonth(),
        );

        $app2 = AdmissionApplication::factory()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle2->id,
            'term_id' => $cycle2->term_id,
            'program_id' => $program2->id,
            'application_state' => AdmissionApplication::StateDraft,
            'updated_at' => now()->subMinute(),
        ]);

        // Even if Cycle 1 has a newer updated_at, the currently open cycle wins by default.
        $app1->forceFill(['updated_at' => now()->addHour()])->saveQuietly();

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $this->actingAs($applicant);

        $dashboard = Livewire::actingAs($applicant)->test(Dashboard::class)
            ->assertSee('Finish your application')
            ->assertSee('Continue my application');

        $this->assertTrue($app2->is($dashboard->instance()->currentApplication()));
        $this->assertSame(
            Application::getUrl(['application' => $app2->id], panel: 'applicant'),
            Application::getNavigationUrl(),
        );

        // Explicit ?application=<cycle1Id> still inspects the prior Cycle 1 record read-only.
        $historicalDashboard = Livewire::actingAs($applicant)->test(Dashboard::class, ['sourceApplicationId' => $app1->id])
            ->assertSee('Application rejected');
        $this->assertTrue($app1->is($historicalDashboard->instance()->currentApplication()));

        $this->actingAs($applicant)
            ->get(SubmissionReceipt::getUrl(['application' => $app1->id, 'version' => $app1->current_submission_version_id], panel: 'applicant'))
            ->assertOk()
            ->assertSee($app1->application_reference);

        Livewire::actingAs($applicant)->test(ApplicationHistory::class)
            ->assertSee('All your applications')
            ->assertSee($app1->application_reference)
            ->assertSee($cycle1->label)
            ->assertSee($cycle2->label);
    }

    #[DataProvider('blockedEnrollmentStatesProvider')]
    public function test_terminal_or_unready_applicants_hitting_enrollment_redirect_to_dashboard(string $scenario): void
    {
        $applicant = $this->createApplicant();

        if ($scenario !== 'NoApplication') {
            [$cycle, $program] = $this->createPublishedCycle(
                label: 'SY 2026-2027 1st Semester',
                opensAt: now()->subMonths(2),
                closesAt: $scenario === 'Closed' ? now()->subMonth() : now()->addWeek(),
                periodEndsAt: $scenario === 'Closed' ? now()->subDay() : now()->addMonth(),
                requirementsDueAt: $scenario === 'ExpiredRequirements' ? now()->subHour() : now()->addWeek(),
            );

            $state = match ($scenario) {
                'NotAdmitted' => AdmissionApplication::StateNotAdmitted,
                'Withdrawn' => AdmissionApplication::StateWithdrawn,
                'ExpiredRequirements' => AdmissionApplication::StateAdmitted,
                default => AdmissionApplication::StateSubmitted,
            };

            $this->createSubmittedApplication($applicant, $cycle, $program, $state);
        }

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $dashboardUrl = Dashboard::getUrl(panel: 'applicant');

        $this->actingAs($applicant)
            ->get(ApplicantEnrollment::getUrl(panel: 'applicant'))
            ->assertRedirect($dashboardUrl);

        Livewire::actingAs($applicant)
            ->test(ApplicantEnrollment::class)
            ->assertRedirect($dashboardUrl)
            ->assertDontSee('The Registrar needs to finish checking your admission requirements before you can enroll');
    }

    public function test_admitted_awaiting_clearance_and_expired_payment_with_active_case_can_still_access_enrollment(): void
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        [$cycle1, $program1] = $this->createPublishedCycle(
            label: 'Cycle Awaiting Clearance',
            opensAt: now()->subWeek(),
            closesAt: now()->addWeek(),
            periodEndsAt: now()->addMonth(),
        );
        $awaitingApplicant = $this->createApplicant();
        $this->createSubmittedApplication($awaitingApplicant, $cycle1, $program1, AdmissionApplication::StateAdmitted);

        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->actingAs($awaitingApplicant)
            ->get(ApplicantEnrollment::getUrl(panel: 'applicant'))
            ->assertOk()
            ->assertSee('The Registrar needs to finish checking your admission requirements before you can enroll');

        [$cycle2, $program2] = $this->createPublishedCycle(
            label: 'Cycle Expired Payment With Case',
            opensAt: now()->subWeek(),
            closesAt: now()->addWeek(),
            periodEndsAt: now()->addMonth(),
            paymentDueAt: now()->subHour(),
        );
        $latePaymentApplicant = $this->createApplicant();
        $lateApp = $this->createSubmittedApplication($latePaymentApplicant, $cycle2, $program2, AdmissionApplication::StateAdmitted);
        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($lateApp)->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $registrar->id,
        ]);
        Enrollment::factory()->create([
            'student_profile_id' => null,
            'credential_user_id' => $latePaymentApplicant->id,
            'admission_application_id' => $lateApp->id,
            'term_id' => $cycle2->term_id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);

        $this->assertSame(
            AdmissionDeadlineStatus::KindPayment,
            app(AdmissionDeadlineStatus::class)->for($lateApp->fresh())['kind'],
        );

        $this->actingAs($latePaymentApplicant)
            ->get(ApplicantEnrollment::getUrl(panel: 'applicant'))
            ->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function terminalStatesProvider(): array
    {
        return [
            'closed' => ['Closed'],
            'not admitted' => ['NotAdmitted'],
            'withdrawn' => ['Withdrawn'],
            'expired requirements' => ['ExpiredRequirements'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function blockedEnrollmentStatesProvider(): array
    {
        return [
            'no application' => ['NoApplication'],
            'submitted' => ['Submitted'],
            'closed' => ['Closed'],
            'not admitted' => ['NotAdmitted'],
            'withdrawn' => ['Withdrawn'],
            'expired requirements' => ['ExpiredRequirements'],
        ];
    }

    private function createApplicant(): User
    {
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');

        return $applicant;
    }

    /**
     * @return array{0: AdmissionCycle, 1: Program}
     */
    private function createPublishedCycle(
        string $label,
        CarbonInterface $opensAt,
        CarbonInterface $closesAt,
        ?CarbonInterface $periodEndsAt = null,
        ?CarbonInterface $requirementsDueAt = null,
        ?CarbonInterface $paymentDueAt = null,
    ): array {
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'label' => $label,
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'correction_closes_at' => $closesAt,
            'period_ends_at' => $periodEndsAt,
            'requirements_due_at' => $requirementsDueAt,
            'payment_due_at' => $paymentDueAt,
        ]);
        $program = Program::factory()->create(['is_active' => true]);
        $cycle->programs()->attach($program->id, ['accepts_first_year' => true, 'accepts_transferee' => true]);

        return [$cycle, $program];
    }

    private function createSubmittedApplication(
        User $applicant,
        AdmissionCycle $cycle,
        Program $program,
        string $state = AdmissionApplication::StateSubmitted,
    ): AdmissionApplication {
        $set = AdmissionRequirementSet::factory()->create([
            'admission_cycle_id' => $cycle->id,
            'application_path' => AdmissionApplication::PathFirstYear,
        ]);
        AdmissionRequirement::factory()->create([
            'admission_requirement_set_id' => $set->id,
            'requires_preliminary_evidence' => false,
            'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
        ]);
        $set->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'published_at' => now()->subDays(2),
            'effective_at' => now()->subDays(2),
        ]);

        $application = AdmissionApplication::factory()->submitted()->create([
            'user_id' => $applicant->id,
            'admission_cycle_id' => $cycle->id,
            'term_id' => $cycle->term_id,
            'program_id' => $program->id,
            'application_path' => AdmissionApplication::PathFirstYear,
            'application_state' => $state,
        ]);
        $version = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_set_id' => $set->id,
            'submitted_by' => $applicant->id,
            'snapshot' => ['term_id' => $cycle->term_id, 'program_id' => $program->id],
        ]);
        $application->update(['current_submission_version_id' => $version->id]);

        if (in_array($state, [AdmissionApplication::StateAdmitted, AdmissionApplication::StateNotAdmitted], true)) {
            $registrar = User::factory()->create(['status' => User::StatusActive]);
            $registrar->assignRole(User::StaffRoleRegistrar);
            AdmissionDecision::factory()->create([
                'admission_application_id' => $application->id,
                'application_submission_version_id' => $version->id,
                'decision' => $state === AdmissionApplication::StateAdmitted
                    ? AdmissionDecision::DecisionAdmitted
                    : AdmissionDecision::DecisionNotAdmitted,
                'decided_by' => $registrar->id,
                'applicant_explanation' => $state === AdmissionApplication::StateNotAdmitted
                    ? 'Submitted records did not meet intake criteria.'
                    : 'Admitted to the program.',
            ]);
        }

        return $application->fresh();
    }

    /**
     * @return array{0: AdmissionCycle, 1: Program, 2: User, 3: AdmissionApplication}
     */
    private function createTerminalApplication(string $terminalCase): array
    {
        [$cycle, $program] = $this->createPublishedCycle(
            label: 'SY 2026-2027 1st Semester',
            opensAt: now()->subMonths(2),
            closesAt: now()->subMonth(),
            periodEndsAt: $terminalCase === 'Closed' ? now()->subDay() : now()->addMonth(),
            requirementsDueAt: $terminalCase === 'ExpiredRequirements' ? now()->subHour() : null,
        );
        $applicant = $this->createApplicant();
        $state = match ($terminalCase) {
            'NotAdmitted' => AdmissionApplication::StateNotAdmitted,
            'Withdrawn' => AdmissionApplication::StateWithdrawn,
            'ExpiredRequirements' => AdmissionApplication::StateAdmitted,
            default => AdmissionApplication::StateSubmitted,
        };
        $application = $this->createSubmittedApplication($applicant, $cycle, $program, $state);

        return [$cycle, $program, $applicant, $application];
    }
}
