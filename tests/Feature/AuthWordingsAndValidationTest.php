<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthWordingsAndValidationTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('preAuthTitleRoutes')]
    public function test_pre_auth_pages_render_neutral_titles_without_workspace_leaks(string $uri, string $expectedTitle): void
    {
        $response = $this->get($uri)->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $titleNode = $xpath->query('//title')->item(0);

        $this->assertNotNull($titleNode);
        $actualTitle = trim(preg_replace('/\s+/u', ' ', (string) $titleNode->textContent));

        $this->assertSame($expectedTitle, $actualTitle);
        $this->assertStringNotContainsString('Staff Workspace', $actualTitle);
        $this->assertStringNotContainsString('Student Hub', $actualTitle);
    }

    /** @return array<string, array{string, string}> */
    public static function preAuthTitleRoutes(): array
    {
        return [
            'universal sign-in' => ['/sign-in', 'Sign in - Servitech Institute Asia'],
            'admin login' => ['/admin/login', 'Sign in - Servitech Institute Asia'],
            'student login' => ['/student/login', 'Sign in - Servitech Institute Asia'],
            'applicant login' => ['/applicant/login', 'Sign in - Servitech Institute Asia'],
            'admin forgot password' => ['/admin/password-reset/request', 'Forgot password - Servitech Institute Asia'],
            'student forgot password' => ['/student/password-reset/request', 'Forgot password - Servitech Institute Asia'],
            'applicant forgot password' => ['/applicant/password-reset/request', 'Forgot password - Servitech Institute Asia'],
        ];
    }

    #[DataProvider('preAuthResetPanels')]
    public function test_pre_auth_password_reset_pages_render_neutral_titles_without_workspace_leaks(string $panelId): void
    {
        Role::findOrCreate('applicant', 'web');
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole('applicant');
        $panel = Filament::getPanel($panelId);
        $token = Password::broker($panel->getAuthPasswordBroker())->createToken($user);
        $resetUrl = $panel->getResetPasswordUrl($token, $user);

        $response = $this->get($resetUrl)->assertOk();
        $actualTitle = $this->extractTitle($response->getContent());

        $this->assertSame('Reset your password - Servitech Institute Asia', $actualTitle);
        $this->assertStringNotContainsString('Staff Workspace', $actualTitle);
        $this->assertStringNotContainsString('Student Hub', $actualTitle);
    }

    /** @return array<string, array{string}> */
    public static function preAuthResetPanels(): array
    {
        return [
            'admin' => ['admin'],
            'student' => ['student'],
            'applicant' => ['applicant'],
        ];
    }

    public function test_authenticated_workspaces_retain_workspace_brand_names_in_title(): void
    {
        Role::findOrCreate('student', 'web');
        $student = User::factory()->create(['status' => User::StatusActive]);
        $student->assignRole('student');
        StudentProfile::factory()->create(['user_id' => $student->id]);

        $studentResponse = $this->actingAs($student)->get('/student')->assertOk();
        $studentTitle = $this->extractTitle($studentResponse->getContent());
        $this->assertStringEndsWith('Servitech Institute Asia — Student Hub', $studentTitle);

        Role::findOrCreate(User::StaffRoleAccounting, 'web');
        $staff = User::factory()->create(['status' => User::StatusActive]);
        $staff->assignRole(User::StaffRoleAccounting);
        $staff->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $staff->saveAppAuthenticationRecoveryCodes(['recovery-code-1']);
        $staff->acknowledgeRecoveryCodeStorage();

        $staffResponse = $this->followingRedirects()
            ->actingAs($staff)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAccounting])
            ->get('/admin')
            ->assertOk();
        $staffTitle = $this->extractTitle($staffResponse->getContent());
        $this->assertStringEndsWith('Servitech Institute Asia — Staff Workspace', $staffTitle);
    }

    public function test_disabled_account_login_error_uses_consistent_contact_support_copy(): void
    {
        Role::findOrCreate('applicant', 'web');
        $user = User::factory()->create([
            'status' => User::StatusDisabled,
            'password' => Hash::make('valid synthetic passphrase'),
        ]);
        $user->assignRole('applicant');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ContextualLogin::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'valid synthetic passphrase')
            ->call('authenticate')
            ->assertHasErrors(['data.email'])
            ->assertSee('Access to this account is disabled. Contact support for help.')
            ->assertDontSee('official support');
    }

    public function test_password_reset_email_uses_servitech_branding_and_avoids_stock_laravel_boilerplate(): void
    {
        config(['institution.name' => 'Servitech Institute Asia Inc.']);

        $user = User::factory()->create(['email' => 'learner@example.test']);
        Filament::setCurrentPanel(Filament::getPanel('student'));

        $notification = app(ResetPasswordNotification::class, ['token' => 'synthetic-reset-token']);
        $mail = $notification->toMail($user);
        $rendered = (string) $mail->render();

        $this->assertSame('Servitech Institute Asia Inc. — Reset your password', $mail->subject);
        $this->assertSame('Reset your password', $mail->greeting);
        $this->assertSame('Reset password', $mail->actionText);
        $this->assertStringContainsString('/student/password-reset/reset', (string) $mail->actionUrl);
        $this->assertStringContainsString('expires in 60 minutes', $rendered);
        $this->assertStringContainsString('contact support', $rendered);
        $this->assertStringContainsString('Servitech Institute Asia Inc.', $rendered);
        $this->assertStringNotContainsString('Hello!', $rendered);
        $this->assertStringNotContainsString('Regards, Laravel', $rendered);
        $this->assertStringNotContainsString('via TALA', $rendered);
    }

    public function test_centralized_validation_messages_and_attributes_read_naturally(): void
    {
        $existing = User::factory()->create(['email' => 'taken@example.test']);

        $validator = Validator::make([
            'starts_on' => '2026-06-15',
            'ends_on' => '2026-06-01',
            'opens_on' => 'not-a-date',
            'closes_on' => '',
            'opens_at' => '2026-07-10 08:00:00',
            'closes_at' => '2026-07-01 08:00:00',
            'due_at' => '2026-08-10 08:00:00',
            'paid_at' => '2026-08-20 08:00:00',
            'confirmed_at' => '2026-08-01 08:00:00',
            'refunded_at' => '2026-07-01 08:00:00',
            'email' => $existing->email,
            'bad_email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
            'reason' => str_repeat('a', 300),
            'amount' => '100.123',
            'percentage' => '0',
            'discount' => '150',
            'status' => 'invented',
            'obligations' => [
                ['due_at' => ''],
            ],
            'bank_transfer' => [
                'accounts' => [
                    ['bank_name' => ''],
                ],
            ],
        ], [
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'opens_on' => ['required', 'date'],
            'closes_on' => ['required'],
            'opens_at' => ['required', 'date'],
            'closes_at' => ['required', 'date', 'after_or_equal:opens_at'],
            'due_at' => ['required', 'date'],
            'paid_at' => ['required', 'date', 'before:due_at'],
            'confirmed_at' => ['required', 'date'],
            'refunded_at' => ['required', 'date', 'after_or_equal:confirmed_at'],
            'email' => ['required', 'email', 'unique:users,email'],
            'bad_email' => ['email'],
            'password' => ['required', 'string', 'min:15', 'confirmed'],
            'reason' => ['max:255'],
            'amount' => ['decimal:0,2'],
            'percentage' => ['numeric', 'gt:0'],
            'discount' => ['numeric', 'lte:100'],
            'status' => ['in:active,inactive'],
            'obligations.*.due_at' => ['required', 'date'],
            'bank_transfer.accounts.*.bank_name' => ['required', 'string', 'max:120'],
        ]);

        $this->assertTrue($validator->fails());
        $messages = $validator->errors()->all();

        foreach ($messages as $message) {
            $this->assertStringNotContainsString('field is required', $message);
            $this->assertStringNotContainsString('field must', $message);
            $this->assertStringNotContainsString('starts_on', $message);
            $this->assertStringNotContainsString('ends_on', $message);
            $this->assertStringNotContainsString('obligations.0.due_at', $message);
            $this->assertStringNotContainsString('bank_transfer.accounts.0.bank_name', $message);
        }

        $this->assertSame('End date must be after start date.', $validator->errors()->first('ends_on'));
        $this->assertSame('Closing date is required.', $validator->errors()->first('closes_on'));
        $this->assertSame('Closing date and time must be on or after opening date and time.', $validator->errors()->first('closes_at'));
        $this->assertSame('Date and time paid must be before due date and time.', $validator->errors()->first('paid_at'));
        $this->assertSame('This email address is already in use.', $validator->errors()->first('email'));
        $this->assertSame('Enter a valid email address.', $validator->errors()->first('bad_email'));
        $this->assertSame('Enter at least 15 characters for password.', $validator->errors()->first('password'));
        $this->assertSame('Amount must have 0-2 decimal places.', $validator->errors()->first('amount'));
        $this->assertSame('Percentage must be greater than 0.', $validator->errors()->first('percentage'));
        $this->assertSame('Payment due date is required.', $validator->errors()->first('obligations.0.due_at'));
        $this->assertSame('Bank name is required.', $validator->errors()->first('bank_transfer.accounts.0.bank_name'));
    }

    private function extractTitle(string $html): string
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $titleNode = $xpath->query('//title')->item(0);

        $this->assertNotNull($titleNode);

        return trim(preg_replace('/\s+/u', ' ', (string) $titleNode->textContent));
    }
}
