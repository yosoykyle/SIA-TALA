<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Authentication\TalaAppAuthentication;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Resources\FeePlans\Pages\ListFeePlans;
use App\Models\Program;
use App\Models\Term;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Pages\BasePage;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ValidationReadabilityAndSummaryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Role::query()->where('name', User::StaffRoleAccounting)->where('guard_name', 'web')->exists()) {
            Role::findOrCreate(User::StaffRoleAccounting, 'web');
        }
    }

    public function test_panels_register_wcag_compliant_danger_palette_and_validation_hooks(): void
    {
        $this->assertNotNull(BasePage::$reportValidationErrorUsing);

        foreach (['applicant', 'student', 'admin'] as $panelId) {
            $panel = Filament::getPanel($panelId);
            Filament::setCurrentPanel($panel);
            Filament::bootCurrentPanel();

            $colors = FilamentColor::getColors();
            $this->assertArrayHasKey('danger', $colors);
            $this->assertSame(Color::convertToOklch('#7f1d1d'), $colors['danger'][700]);
            $this->assertSame(Color::convertToOklch('#fca5a5'), $colors['danger'][300]);

            $bodyEnd = (string) FilamentView::renderHook(PanelsRenderHook::BODY_END);
            $this->assertStringContainsString('data-tala-validation-summary-host', $bodyEnd);
            $this->assertStringContainsString('tala-validation-errors', $bodyEnd);

            $contentStart = (string) FilamentView::renderHook(PanelsRenderHook::CONTENT_START);
            $this->assertStringContainsString('form-validation-error', $contentStart);
            $this->assertStringContainsString("block: 'center'", $contentStart);

            $simplePageEnd = (string) FilamentView::renderHook(PanelsRenderHook::SIMPLE_PAGE_END);
            $this->assertStringContainsString('form-validation-error', $simplePageEnd);
            $this->assertStringContainsString("block: 'center'", $simplePageEnd);
        }
    }

    public function test_applicant_registration_password_checklist_uses_readable_typography_floor(): void
    {
        $html = view('filament.applicant.components.password-requirements', [
            'password' => '',
            'passwordConfirmation' => '',
            'check' => [
                'met' => false,
                'too_long' => false,
                'length' => 0,
                'label' => '0 of 15–64 characters entered',
            ],
        ])->render();

        $this->assertStringContainsString('text-[0.8125rem]', $html);
        $this->assertStringContainsString('text-danger-700 dark:text-danger-300', $html);
        $this->assertStringNotContainsString('text-[11px]', $html);
    }

    public function test_base_page_validation_error_hook_dispatches_summary_event_and_does_not_spam_toast_for_bound_fields(): void
    {
        $this->get('/admin/login')->assertOk();

        Livewire::test(ContextualLogin::class)
            ->set('data.email', '')
            ->set('data.password', '')
            ->call('authenticate')
            ->assertHasFormErrors(['email', 'password'])
            ->assertDispatched('tala-validation-errors')
            ->assertNotNotified();
    }

    public function test_orphan_validation_exception_keys_in_action_modal_surface_summary_and_persistent_notification(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);

        $program = Program::factory()->create();
        $term = Term::factory()->create(['state' => Term::StateActive]);

        $component = Livewire::actingAs($accounting)
            ->test(ListFeePlans::class)
            ->callAction('createDraft', data: [
                'program_id' => $program->id,
                'term_id' => $term->id,
                'charges' => [
                    [
                        'code' => 'TUITION',
                        'label' => 'Tuition Fee',
                        'category' => 'tuition',
                        'calculation_type' => 'fixed',
                        'amount' => '1500.00',
                    ],
                ],
                'obligations' => [
                    [
                        'code' => 'INST-2',
                        'label' => 'Second Installment',
                        'purpose' => 'tuition',
                        'allocation_mode' => 'fixed',
                        'amount' => '1000.00',
                        'due_at' => now()->addDays(20)->format('Y-m-d H:i:s'),
                        'required_for_enrollment' => false,
                    ],
                    [
                        'code' => 'INST-1',
                        'label' => 'Enrollment Installment',
                        'purpose' => 'enrollment',
                        'allocation_mode' => 'fixed',
                        'amount' => '500.00',
                        'due_at' => now()->addDays(5)->format('Y-m-d H:i:s'),
                        'required_for_enrollment' => true,
                    ],
                ],
            ])
            ->assertDispatched('tala-validation-errors')
            ->assertNotified(
                Notification::make()
                    ->title('Draft was not saved')
                    ->body('Keep payment due dates in chronological order, starting with the enrollment payment.')
                    ->danger()
                    ->persistent(),
            );
    }

    public function test_base_page_report_validation_error_using_handles_orphan_validation_exception_directly(): void
    {
        $exception = ValidationException::withMessages([
            'draft' => ['Publish window cannot start before term opening.'],
            'readiness' => ['Resolve incomplete scheduling blocks first.'],
        ]);

        (BasePage::$reportValidationErrorUsing)($exception);

        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $notifications = $mailbox->pull();
        $this->assertCount(1, $notifications);
        $this->assertSame('Please fix 2 issues before continuing', $notifications[0]['title']);
        $this->assertSame('persistent', $notifications[0]['duration']);
        $this->assertStringContainsString('Publish window cannot start before term opening.', $notifications[0]['body']);
        $this->assertStringContainsString('Resolve incomplete scheduling blocks first.', $notifications[0]['body']);
    }

    public function test_validation_summary_script_suppresses_banner_for_compact_auth_forms_when_all_errors_are_visible_fields(): void
    {
        $html = view('filament.components.validation-summary')->render();

        $this->assertStringContainsString('isCompactAuthForm', $html);
        $this->assertStringContainsString('.tala-auth-main', $html);
        $this->assertStringContainsString('allErrorsMapToVisibleFields', $html);
        $this->assertStringContainsString('expandAndFocusWrapper(linkedItems[0].wrapper)', $html);
    }

    public function test_mfa_challenge_code_input_uses_plain_language_validation_message(): void
    {
        Role::findOrCreate(User::StaffRoleAccounting, 'web');

        $user = User::factory()->create([
            'status' => User::StatusActive,
            'password' => 'a secure password 2026',
        ]);
        $user->assignRole(User::StaffRoleAccounting);

        $provider = app(TalaAppAuthentication::class)->recoverable();
        $provider->saveSecret($user, $provider->generateSecret());

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $login = Livewire::test(ContextualLogin::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'a secure password 2026')
            ->call('authenticate')
            ->assertHasNoErrors();

        $login->set('data.multiFactor.app.code', '')
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code'])
            ->assertSee('Enter the 6-digit code from your authenticator app.')
            ->assertDontSee('Enter 6 digits for code.');
    }
}
