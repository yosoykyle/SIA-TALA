<?php

namespace Tests\Feature\Auth;

use App\Actions\Applicants\DispatchApplicantEmailVerification;
use App\Filament\Applicant\Pages\Auth\ApplicantEmailVerification;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Pages\Auth\EmailVerificationPrompt;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthVerificationAndErrorPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('applicant', 'web');
    }

    public function test_unauthenticated_applicant_clicking_valid_signed_verification_link_verifies_and_redirects_to_login_with_status(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($applicant));
        $verificationUrl = Notification::sent($applicant, VerifyEmail::class)->sole()->url;

        $this->assertGuest();

        $response = $this->get($verificationUrl);

        $response->assertRedirect(route('filament.applicant.auth.login'))
            ->assertSessionHas('status', 'Your email address has been verified. Sign in to continue your application.')
            ->assertSessionHas('status_variant', 'success')
            ->assertSessionHas('tala.verified_email', $applicant->email);

        $applicant->refresh();

        $this->assertTrue($applicant->hasVerifiedEmail());
        $this->assertNull($applicant->email_verification_nonce);
        $this->assertTrue(
            Activity::query()
                ->where('event', 'email_verified')
                ->where('subject_id', $applicant->id)
                ->exists(),
        );

        $this->get(route('filament.applicant.auth.login'))
            ->assertOk()
            ->assertSee('tala-auth-status-banner--success', false)
            ->assertSee('Dismiss notice')
            ->assertSee('Your email address has been verified. Sign in to continue your application.');

        Livewire::withQueryParams([])
            ->test(ContextualLogin::class);

        $this->withSession(['tala.verified_email' => strtoupper($applicant->email)]);
        Livewire::test(ContextualLogin::class)
            ->assertSet('data.email', strtolower($applicant->email));

        $this->actingAs($applicant)
            ->get('/applicant')
            ->assertOk();
    }

    public function test_signed_in_different_user_cannot_verify_another_applicants_link(): void
    {
        $targetApplicant = $this->createUnverifiedApplicant();
        $otherApplicant = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($targetApplicant));
        $verificationUrl = Notification::sent($targetApplicant, VerifyEmail::class)->sole()->url;

        $this->actingAs($otherApplicant)
            ->get($verificationUrl)
            ->assertForbidden();

        $this->assertFalse($targetApplicant->fresh()->hasVerifiedEmail());
        $this->assertNotNull($targetApplicant->fresh()->email_verification_nonce);
    }

    public function test_expired_superseded_and_reused_verification_links_fail_cleanly_for_guests(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $dispatch = app(DispatchApplicantEmailVerification::class);

        $this->assertTrue($dispatch->execute($applicant));
        $firstUrl = Notification::sent($applicant, VerifyEmail::class)->sole()->url;

        $this->assertTrue($dispatch->execute($applicant->fresh()));
        $secondUrl = Notification::sent($applicant, VerifyEmail::class)->last()->url;

        $this->get($firstUrl)
            ->assertForbidden()
            ->assertSee('Sign in to request a new link')
            ->assertSee('Contact support')
            ->assertDontSee('HTTP 403');

        $this->travel(61)->minutes();
        $this->get($secondUrl)
            ->assertForbidden()
            ->assertSee('Sign in to request a new link')
            ->assertDontSee('HTTP 403');
        $this->travelBack();

        $this->get($secondUrl)
            ->assertRedirect(route('filament.applicant.auth.login'));

        $this->get($secondUrl)
            ->assertForbidden()
            ->assertDontSee('HTTP 403');
    }

    public function test_verification_prompt_passes_server_remaining_seconds_and_monotonic_countdown_immune_to_clock_skew(): void
    {
        $this->travelTo(now()->startOfMinute());

        $applicant = $this->createUnverifiedApplicant();

        $this->actingAs($applicant)
            ->withSession([DispatchApplicantEmailVerification::SentAtSessionKey => now()->getTimestamp()])
            ->get('/applicant/email-verification/prompt')
            ->assertOk()
            ->assertSee('Link expires in 60:00')
            ->assertSee('initialSeconds: 3600', false)
            ->assertSee('startedAt: performance.now()', false)
            ->assertSee('tala-auth-countdown-progress', false)
            ->assertDontSee('expiresAt:', false);

        $this->actingAs($applicant)
            ->withSession([DispatchApplicantEmailVerification::SentAtSessionKey => now()->subSeconds(90)->getTimestamp()])
            ->get('/applicant/email-verification/prompt')
            ->assertOk()
            ->assertSee('Link expires in 58:30')
            ->assertSee('initialSeconds: 3510', false);

        // Fresh login session without session key still renders the live stylized countdown dial via cache/nonce.
        $this->travelBack();
        $applicantWithNonce = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));
        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($applicantWithNonce));
        session()->forget(DispatchApplicantEmailVerification::SentAtSessionKey);

        $this->actingAs($applicantWithNonce->fresh())
            ->get('/applicant/email-verification/prompt')
            ->assertOk()
            ->assertSee('tala-idle-dial', false)
            ->assertSee('initialSeconds:', false)
            ->assertDontSee('Link expires 60 minutes after it was sent.');
    }

    public function test_verification_prompt_uses_consistent_recovery_links_and_back_to_sign_in_logs_out_cleanly(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->actingAs($applicant)
            ->withSession([DispatchApplicantEmailVerification::SentAtSessionKey => now()->getTimestamp()])
            ->get('/applicant/email-verification/prompt')
            ->assertOk()
            ->assertSee('Back to sign in')
            ->assertSee('Contact support')
            ->assertSee('data-tala-open-auth-modal="support"', false)
            ->assertSee('class="tala-auth-recovery"', false)
            ->assertDontSee('Need help?')
            ->assertDontSee('tala-verification-support', false);

        Livewire::actingAs($applicant)
            ->test(ApplicantEmailVerification::class)
            ->callAction('backToSignIn')
            ->assertRedirect(route('filament.applicant.auth.login'));

        $this->assertGuest();
    }

    public function test_head_prefetch_request_does_not_consume_verification_link_before_human_get(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($applicant));
        $verificationUrl = Notification::sent($applicant, VerifyEmail::class)->sole()->url;
        $initialNonce = $applicant->fresh()->email_verification_nonce;

        $this->head($verificationUrl)->assertOk();

        $applicant->refresh();
        $this->assertFalse($applicant->hasVerifiedEmail());
        $this->assertSame($initialNonce, $applicant->email_verification_nonce);

        $this->get($verificationUrl)
            ->assertRedirect(route('filament.applicant.auth.login'))
            ->assertSessionHas('status_variant', 'success');

        $this->assertTrue($applicant->fresh()->hasVerifiedEmail());
    }

    public function test_already_verified_signed_in_owner_reclicking_link_redirects_to_workspace_instead_of_403(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $this->assertTrue(app(DispatchApplicantEmailVerification::class)->execute($applicant));
        $verificationUrl = Notification::sent($applicant, VerifyEmail::class)->sole()->url;

        $this->actingAs($applicant)
            ->get($verificationUrl)
            ->assertRedirect((string) Filament::getPanel('applicant')->getUrl());

        $this->assertTrue($applicant->fresh()->hasVerifiedEmail());

        $this->actingAs($applicant->fresh())
            ->get($verificationUrl)
            ->assertRedirect((string) Filament::getPanel('applicant')->getUrl());
    }

    public function test_applicant_verification_prompt_auto_advances_via_polling_only_once_verified(): void
    {
        $applicant = $this->createUnverifiedApplicant();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        $component = Livewire::actingAs($applicant)
            ->test(ApplicantEmailVerification::class)
            ->assertSee('wire:poll.4s.visible="checkVerificationStatus"', false)
            ->assertSee('This page will continue automatically once you verify.')
            ->call('checkVerificationStatus')
            ->assertNoRedirect();

        $applicant->markEmailAsVerified();

        $component->call('checkVerificationStatus')
            ->assertRedirect((string) Filament::getPanel('applicant')->getUrl());
    }

    public function test_unauthenticated_student_and_staff_can_verify_signed_links_and_prompt_hides_nonce_and_auto_advances(): void
    {
        Role::findOrCreate('student', 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');

        $student = User::factory()->unverified()->create([
            'status' => User::StatusActive,
            'email_verification_nonce' => 'nonce-student-123',
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->create(['user_id' => $student->id]);

        Filament::setCurrentPanel(Filament::getPanel('student'));
        $studentPrompt = Livewire::actingAs($student)
            ->test(EmailVerificationPrompt::class)
            ->assertSee($student->email)
            ->assertDontSee('nonce-student-123')
            ->assertSee('wire:poll.4s.visible="checkVerificationStatus"', false)
            ->assertSee('This page will continue automatically once you verify.')
            ->call('checkVerificationStatus')
            ->assertNoRedirect();

        $studentVerifyUrl = URL::temporarySignedRoute(
            'filament.student.auth.email-verification.verify',
            now()->addMinutes(60),
            ['id' => $student->id, 'hash' => sha1($student->getEmailForVerification())],
        );

        $this->post('/sign-in/sign-out');
        $this->assertGuest();

        $this->get($studentVerifyUrl)
            ->assertRedirect(route('filament.student.auth.login'))
            ->assertSessionHas('status', 'Your email address has been verified. Sign in to continue.')
            ->assertSessionHas('status_variant', 'success')
            ->assertSessionHas('tala.verified_email', $student->email);

        $this->assertTrue($student->fresh()->hasVerifiedEmail());

        $otherUser = $this->createUnverifiedApplicant();
        $staff = User::factory()->unverified()->create([
            'status' => User::StatusActive,
            'email_verification_nonce' => 'nonce-staff-456',
        ]);
        $staff->assignRole(User::StaffRoleRegistrar);

        $staffVerifyUrl = URL::temporarySignedRoute(
            'filament.admin.auth.email-verification.verify',
            now()->addMinutes(60),
            ['id' => $staff->id, 'hash' => sha1($staff->getEmailForVerification())],
        );

        $this->actingAs($otherUser)
            ->get($staffVerifyUrl)
            ->assertForbidden();
        $this->assertFalse($staff->fresh()->hasVerifiedEmail());

        $this->post('/sign-in/sign-out');
        $this->assertGuest();

        $this->get($staffVerifyUrl)
            ->assertRedirect(route('filament.admin.auth.login'))
            ->assertSessionHas('status', 'Your email address has been verified. Sign in to continue.')
            ->assertSessionHas('status_variant', 'success')
            ->assertSessionHas('tala.verified_email', $staff->email);

        $this->assertTrue($staff->fresh()->hasVerifiedEmail());

        $studentPrompt->actingAs($student->fresh());
    }

    private function createUnverifiedApplicant(): User
    {
        $applicant = User::factory()->unverified()->create([
            'name' => null,
            'first_name' => null,
            'last_name' => null,
            'status' => User::StatusActive,
        ]);
        $applicant->assignRole('applicant');

        return $applicant;
    }
}
