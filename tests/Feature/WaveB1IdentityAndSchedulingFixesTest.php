<?php

namespace Tests\Feature;

use App\Actions\Applicants\DispatchApplicantEmailVerification;
use App\Actions\Authentication\StaffMfaService;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Actions\Scheduling\SchedulePublishService;
use App\Actions\SystemAdministration\StaffInvitationService;
use App\Filament\Resources\FacultyQualifications\Pages\EditFacultyQualification;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Models\AdmissionCycle;
use App\Models\CandidateScheduleRow;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WaveB1IdentityAndSchedulingFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([...User::staffRoleNames(), 'student', 'applicant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public function test_unverified_applicant_starts_verification_required_can_reach_prompt_and_transitions_to_active_on_verification(): void
    {
        Notification::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);

        $term = Term::query()->where('state', Term::StateActive)->first()
            ?? Term::factory()->create(['state' => Term::StateActive]);

        AdmissionCycle::factory()->for($term)->published()->create([
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDay(),
        ]);

        $applicant = app(CreateNewUser::class)->create([
            'email' => 'waveb1.applicant@example.test',
            'password' => 'Valid1!passphrase',
            'password_confirmation' => 'Valid1!passphrase',
            'privacy_acknowledged' => true,
        ]);

        $this->assertSame(User::StatusVerificationRequired, $applicant->status);
        $this->assertNull($applicant->email_verified_at);
        $this->assertTrue($applicant->canAuthenticate());

        $this->post('/login', [
            'email' => 'waveb1.applicant@example.test',
            'password' => 'Valid1!passphrase',
        ])->assertRedirect(route('filament.applicant.auth.email-verification.prompt'));

        $this->assertAuthenticatedAs($applicant);

        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($applicant));
        $verifyUrl = Notification::sent($applicant, VerifyEmail::class)->sole()->url;

        $this->actingAs($applicant->fresh())
            ->get($verifyUrl)
            ->assertRedirect('/applicant');

        $verifiedApplicant = $applicant->fresh();
        $this->assertNotNull($verifiedApplicant?->email_verified_at);
        $this->assertSame(User::StatusActive, $verifiedApplicant?->status);

        // Disabled accounts remain disabled even if markEmailAsVerified() is called.
        $disabledUser = User::factory()->unverified()->create([
            'status' => User::StatusDisabled,
        ]);
        $this->assertTrue($disabledUser->markEmailAsVerified());
        $this->assertSame(User::StatusDisabled, $disabledUser->fresh()?->status);
    }

    public function test_activated_and_mfa_reset_faculty_stay_active_in_users_attention_and_clinic_3_projections(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'status' => User::StatusActive,
            'password' => Hash::make('administrator password'),
        ]);
        $admin->assignRole(User::StaffRoleSystemSuperAdmin);
        $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $admin->saveAppAuthenticationRecoveryCodes(['admin-code']);

        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        $invitation = app(StaffInvitationService::class)->invite($admin, [
            'email' => 'waveb1.faculty@example.test',
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'roles' => [User::StaffRoleFaculty],
        ]);

        $faculty = app(StaffInvitationService::class)->activate(
            $invitation->invitation,
            $invitation->plainTextToken,
            'faculty passphrase 2026',
            now(),
        );

        // Newly activated Faculty stays StatusActive (not StatusVerificationRequired) before MFA enrollment.
        $this->assertSame(User::StatusActive, $faculty->status);
        $this->assertNotNull($faculty->email_verified_at);
        $this->assertNull($faculty->two_factor_secret);

        // Staff MFA middleware still gates /admin to mandatory MFA setup.
        $this->actingAs($faculty)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty])
            ->get('/admin')
            ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));

        // Newly activated Faculty is included in Clinic 3 projections and Users & Access Needs attention.
        $projection = app(FacultyAvailabilityStatusProjection::class)->forTerm($term);
        $this->assertArrayHasKey($faculty->id, $projection['all_faculty_rows']);

        $infolistData = UserInfolist::profileData($faculty->fresh());
        $this->assertStringContainsString('authenticator MFA', $infolistData['next_action']);

        $unverifiedApplicant = User::factory()->unverified()->create([
            'status' => User::StatusVerificationRequired,
        ]);
        $unverifiedApplicant->assignRole('applicant');
        $this->assertStringContainsString(
            'verify their email address',
            UserInfolist::profileData($unverifiedApplicant)['next_action'],
        );

        $this->actingAs($admin)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $badgeAttentionCount = (new NavigationBadgeCounts)->systemAdminUsers()['attention'];
        $this->assertGreaterThanOrEqual(2, $badgeAttentionCount);

        Livewire::test(ListUsers::class, ['queue' => 'attention'])
            ->assertCanSeeTableRecords([$faculty, $unverifiedApplicant]);

        // After enrolling and then resetting MFA, Faculty STILL stays StatusActive and visible to Clinic 3.
        $faculty->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $faculty->saveAppAuthenticationRecoveryCodes(['faculty-code']);

        $resetFaculty = app(StaffMfaService::class)->reset(
            actor: $admin,
            target: $faculty,
            actorPassword: 'administrator password',
            reason: 'Verified lost authenticator during in-person recovery.',
        );

        $this->assertSame(User::StatusActive, $resetFaculty->status);
        $this->assertNull($resetFaculty->two_factor_secret);
        $this->assertNull($resetFaculty->two_factor_recovery_codes_acknowledged_at);

        $projectionAfterReset = app(FacultyAvailabilityStatusProjection::class)->forTerm($term);
        $this->assertArrayHasKey($resetFaculty->id, $projectionAfterReset['all_faculty_rows']);

        Livewire::test(ListUsers::class, ['queue' => 'attention'])
            ->assertCanSeeTableRecords([$resetFaculty]);
    }

    public function test_mark_active_candidates_stale_helper_and_call_sites_preserve_rejected_and_superseded_runs(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        $course = Course::factory()->create();
        $qualification = FacultyQualification::factory()
            ->for($faculty, 'faculty')
            ->for($course)
            ->for($registrar, 'recorder')
            ->create();

        $activeCandidate = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview, ['candidate_state' => 'Accepted']);
        $preservedCandidate = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview, ['candidate_state' => null]);
        $rejectedRun = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview, ['candidate_state' => 'Rejected']);
        $supersededRun = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview, ['candidate_state' => 'Superseded']);

        $updatedCount = ScheduleGenerationRun::markActiveCandidatesStaleForTerm((int) $term->id, $preservedCandidate->id);

        $this->assertSame(1, $updatedCount);
        $this->assertSame('Stale', $activeCandidate->fresh()?->candidate_state);
        $this->assertNull($preservedCandidate->fresh()?->candidate_state);
        $this->assertSame('Rejected', $rejectedRun->fresh()?->candidate_state);
        $this->assertSame('Superseded', $supersededRun->fresh()?->candidate_state);

        // Availability declaration mutation also preserves Rejected and Superseded runs while marking active candidate stale.
        app(RecordFacultyAvailabilityDeclaration::class)->execute(
            term: $term,
            faculty: $faculty,
            actor: $faculty,
            availabilityMode: FacultyAvailabilityDeclaration::ModeAnyApproved,
        );

        $this->assertSame('Stale', $preservedCandidate->fresh()?->candidate_state);
        $this->assertSame('Rejected', $rejectedRun->fresh()?->candidate_state);
        $this->assertSame('Superseded', $supersededRun->fresh()?->candidate_state);

        // Qualification edit mutation also uses the guarded helper.
        $freshReviewRun = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview, ['candidate_state' => null]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($registrar)
            ->test(EditFacultyQualification::class, ['record' => $qualification->id])
            ->fillForm(['notes' => 'Updated notes triggering demand refresh'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Stale', $freshReviewRun->fresh()?->candidate_state);
        $this->assertSame('Rejected', $rejectedRun->fresh()?->candidate_state);
        $this->assertSame('Superseded', $supersededRun->fresh()?->candidate_state);
    }

    public function test_zero_enrollment_full_replacement_marks_prior_published_section_meetings_superseded(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $package = TermCalendarPackage::factory()->for($term)->create(['state' => TermCalendarPackage::StateActive]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '07:00:00',
            'ends_at' => '21:00:00',
            'breaks' => [],
        ]);

        $offering = TermOffering::factory()->for($term)->create(['modality' => TermOffering::ModalityOnline]);
        $specification = CourseSpecification::factory()->create();
        $component = CourseComponent::factory()->for($specification)->create([
            'weekly_contact_hours' => 2.00,
            'meeting_pattern' => '1x120',
        ]);
        $section = Section::factory()->for($offering, 'termOffering')->create();
        $group = SectionDeliveryGroup::factory()->for($section)->create(['modality' => TermOffering::ModalityOnline]);
        FacultyQualification::factory()->for($faculty, 'faculty')->for($specification->course)->create();

        $demand = SchedulingDemand::factory()
            ->for($offering)
            ->for($component)
            ->for($group)
            ->create([
                'modality' => TermOffering::ModalityOnline,
                'meeting_count' => 1,
                'required_duration_minutes' => 120,
            ]);

        $priorRun = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview);
        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $priorRun->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => null,
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '10:00:00',
            'time_block_key' => 'D1-0800',
            'status' => CandidateScheduleRow::StatusOk,
            'scores' => [],
            'warnings' => [],
            'violations' => [],
        ]);

        $publishService = app(SchedulePublishService::class);
        $publishedPrior = $publishService->publish($priorRun, $registrar);
        $priorVersion = PublishedTimetableVersion::query()->where('schedule_run_id', $publishedPrior->id)->sole();
        $priorMeeting = SectionMeeting::query()->where('schedule_run_id', $publishedPrior->id)->sole();

        $newRun = $this->scheduleRun($term, ScheduleGenerationRun::StatusUnderReview);
        CandidateScheduleRow::query()->create([
            'schedule_run_id' => $newRun->id,
            'scheduling_demand_id' => $demand->id,
            'meeting_sequence' => 1,
            'faculty_user_id' => $faculty->id,
            'room_id' => null,
            'day_of_week' => 1,
            'starts_at' => '10:00:00',
            'ends_at' => '12:00:00',
            'time_block_key' => 'D1-1000',
            'status' => CandidateScheduleRow::StatusOk,
            'scores' => [],
            'warnings' => [],
            'violations' => [],
        ]);

        $published = $publishService->publish($newRun, $registrar);

        $this->assertSame(ScheduleGenerationRun::StatusSuperseded, $priorRun->fresh()?->status);
        $this->assertSame(PublishedTimetableVersion::StateSuperseded, $priorVersion->fresh()?->state);
        $this->assertSame(SectionMeeting::StateSuperseded, $priorMeeting->fresh()?->state);
        $this->assertSame(
            1,
            SectionMeeting::query()
                ->where('schedule_run_id', $published->id)
                ->where('state', SectionMeeting::StateActive)
                ->count(),
        );
        $this->assertSame(
            [$published->id],
            SectionMeeting::query()->activeOfficial()->pluck('schedule_run_id')->unique()->values()->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function scheduleRun(Term $term, string $status, array $overrides = []): ScheduleGenerationRun
    {
        return ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => $status,
            'requested_by' => null,
            'input_snapshot' => [],
            'input_hash' => hash('sha256', (string) Str::uuid()),
            'solver_version' => 'waveb1-test-solver',
            ...$overrides,
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['staff-code']);

        return $user;
    }
}
