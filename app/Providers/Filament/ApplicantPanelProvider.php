<?php

namespace App\Providers\Filament;

use App\Actions\Applicants\ApplicantEntryReadinessService;
use App\Actions\Authentication\TalaAppAuthentication;
use App\Filament\Applicant\Pages\Application;
use App\Filament\Applicant\Pages\ApplicationHistory;
use App\Filament\Applicant\Pages\Auth\ApplicantEmailVerification;
use App\Filament\Applicant\Pages\Auth\RegisterApplicant;
use App\Filament\Applicant\Pages\Dashboard;
use App\Filament\Applicant\Pages\Requirements;
use App\Filament\Components\LiveDatabaseNotifications;
use App\Filament\Pages\Auth\AccountSecurity;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Pages\Auth\RequestPasswordReset;
use App\Filament\Pages\Auth\RequiredMultiFactorSetup;
use App\Filament\Pages\Auth\ResetPassword;
use App\Http\Middleware\EnforceCanonicalSessionPolicy;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Http\Middleware\RedirectGraduatedApplicantToStudentHub;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use App\Support\TalaPanelTheme;
use Caresome\FilamentAuthDesigner\AuthDesignerPlugin;
use Caresome\FilamentAuthDesigner\Data\AuthPageConfig;
use Filament\Actions\Action;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use InvalidArgumentException;

class ApplicantPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            $institution = trim((string) config('institution.name', 'Servitech Institute Asia Inc.'));

            if ($institution === '') {
                $institution = 'Servitech Institute Asia Inc.';
            }

            $expiresMinutes = (int) config('auth.verification.expire', 60);

            return (new MailMessage)
                ->subject("{$institution} — Verify your email address")
                ->greeting('Verify your email address')
                ->line('Click the button below to verify your email address and continue your Servitech account setup.')
                ->action('Verify email address', $url)
                ->line("This verification link expires in {$expiresMinutes} minutes, and only the most recent link can be used.")
                ->line('If you did not create an account, no further action is required.')
                ->salutation("Regards,\n{$institution}");
        });

        ResetPasswordNotification::toMailUsing(function (object $notifiable, string $token): MailMessage {
            if (! $notifiable instanceof CanResetPassword && ! $notifiable instanceof Model && ! $notifiable instanceof Authenticatable) {
                throw new InvalidArgumentException('The password reset recipient must be an authenticatable or resettable model.');
            }

            $institution = trim((string) config('institution.name', 'Servitech Institute Asia Inc.'));

            if ($institution === '') {
                $institution = 'Servitech Institute Asia Inc.';
            }

            $broker = (string) config('auth.defaults.passwords', 'users');
            $expiresMinutes = (int) config("auth.passwords.{$broker}.expire", 60);
            $url = Filament::getResetPasswordUrl($token, $notifiable);

            return (new MailMessage)
                ->subject("{$institution} — Reset your password")
                ->greeting('Reset your password')
                ->line('We received a request to reset the password for your Servitech account. Select the button below to choose a new password.')
                ->action('Reset password', $url)
                ->line("This password reset link expires in {$expiresMinutes} minutes.")
                ->line('If you did not request a password reset, no further action is required. If you need help, contact support.')
                ->salutation("Regards,\n{$institution}");
        });
    }

    public function panel(Panel $panel): Panel
    {
        return TalaPanelTheme::configure($panel)
            ->id('applicant')
            ->globalSearch(false)
            ->path('applicant')
            ->login(ContextualLogin::class)
            ->registration(RegisterApplicant::class)
            ->passwordReset()
            ->emailVerification(ApplicantEmailVerification::class)
            ->emailChangeVerification()
            ->profile(AccountSecurity::class, isSimple: false)
            ->multiFactorAuthentication(
                TalaAppAuthentication::make()->recoverable(),
                setUpRequiredAction: RequiredMultiFactorSetup::class,
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureStaffMfaIsEnabled::class)
            ->databaseNotifications(
                condition: fn (): bool => ! TalaPanelTheme::isMandatoryMfaSetupRoute(),
                livewireComponent: LiveDatabaseNotifications::class,
            )
            ->databaseNotificationsPolling('30s')
            ->brandName('Servitech Institute Asia')
            ->plugin(
                AuthDesignerPlugin::make()
                    ->defaults(TalaPanelTheme::authLayout(...))
                    ->login(fn (AuthPageConfig $config) => $config
                        ->usingPage(ContextualLogin::class)
                    )
                    ->registration(fn (AuthPageConfig $config) => $config
                        ->usingPage(RegisterApplicant::class)
                    )
                    ->passwordReset(fn (AuthPageConfig $config) => $config
                        ->usingPage(RequestPasswordReset::class)
                        ->usingResetPage(ResetPassword::class)
                    )
                    ->emailVerification(fn (AuthPageConfig $config) => $config
                        ->usingPage(ApplicantEmailVerification::class)
                    )
                    ->themeToggle()
            )
            ->renderHook(
                PanelsRenderHook::SIMPLE_PAGE_START,
                function (array $scopes): View {
                    $showRegisterBackLink = false;

                    if (request()->routeIs('filament.applicant.auth.register')) {
                        try {
                            $showRegisterBackLink = app(ApplicantEntryReadinessService::class)->registrationIsAvailable();
                        } catch (QueryException $exception) {
                            report($exception);
                            $showRegisterBackLink = false;
                        }
                    }

                    return view('filament.components.auth-back-link', [
                        'showBackToSignIn' => in_array(RequestPasswordReset::class, $scopes, true)
                            || in_array(ResetPassword::class, $scopes, true)
                            || request()->routeIs('filament.*.auth.password-reset.*')
                            || $showRegisterBackLink,
                    ]);
                },
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn (): HtmlString => auth()->check() && ! TalaPanelTheme::isMandatoryMfaSetupRoute()
                    ? new HtmlString(view('filament.components.tala-quick-tour', ['role' => 'applicant'])->render())
                    : new HtmlString(''),
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): HtmlString => auth()->check() && ! TalaPanelTheme::isMandatoryMfaSetupRoute()
                    ? app(Vite::class)(['resources/js/tala-quick-tour.js'])
                    : new HtmlString(''),
            )
            ->discoverResources(in: app_path('Filament/Applicant/Resources'), for: 'App\Filament\Applicant\Resources')
            ->discoverPages(in: app_path('Filament/Applicant/Pages'), for: 'App\Filament\Applicant\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                $badgeCounts = app(NavigationBadgeCounts::class);
                $user = auth()->user();
                $user = $user instanceof User ? $user : null;

                $actionBadge = fn (): ?string => ($count = $badgeCounts->applicantActionCount($user)) > 0 ? (string) $count : null;

                // #94: one overview plus a "My application" parent whose sub-options name every place (same expand-on-active pattern as staff roles).
                return $builder->items([
                    NavigationItem::make('Application status')
                        ->icon(Heroicon::OutlinedMap)
                        ->url(fn (): string => Dashboard::getUrl(panel: 'applicant'))
                        ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(
                            'filament.applicant.pages.dashboard',
                            'filament.applicant.pages.enrollment',
                        )),
                    NavigationItem::make('My application')
                        ->icon(Heroicon::OutlinedDocumentText)
                        ->url(fn (): string => Application::getNavigationUrl())
                        ->badge($actionBadge, 'warning')
                        ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(
                            'filament.applicant.pages.application',
                            'filament.applicant.pages.requirements',
                            'filament.applicant.pages.submission-receipt',
                            'filament.applicant.pages.history',
                        ))
                        ->childItems([
                            NavigationItem::make('Application form')
                                ->icon(Heroicon::OutlinedPencilSquare)
                                ->url(fn (): string => Application::getNavigationUrl())
                                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs('filament.applicant.pages.application', 'filament.applicant.pages.submission-receipt')),
                            NavigationItem::make('Documents')
                                ->icon(Heroicon::OutlinedPaperClip)
                                ->url(fn (): string => Requirements::getUrl(panel: 'applicant'))
                                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs('filament.applicant.pages.requirements')),
                            NavigationItem::make('Receipts & activity')
                                ->icon(Heroicon::OutlinedClock)
                                ->url(fn (): string => ApplicationHistory::getUrl(panel: 'applicant'))
                                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs('filament.applicant.pages.history')),
                        ]),
                ]);
            })
            ->userMenuItems([
                'quick_tour' => Action::make('quick_tour')
                    ->label('Quick tour')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->sort(-1)
                    ->url(null)
                    ->postToUrl(false)
                    ->visible(fn (): bool => ! TalaPanelTheme::isMandatoryMfaSetupRoute())
                    ->alpineClickHandler(<<<'JS'
                        close();
                        const mobile = window.innerWidth < 1024;
                        if (mobile && $store?.sidebar?.isOpen) {
                            $store.sidebar.close();
                        }
                        $nextTick(() => {
                            const trigger = mobile
                                ? document.querySelector('.fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn')
                                : ($el.closest('.fi-user-menu')?.querySelector('.fi-user-menu-trigger') ?? document.querySelector('.fi-user-menu-trigger'));
                            window.dispatchEvent(new CustomEvent('tala:start-quick-tour', { detail: { returnFocusEl: trigger } }));
                        });
                        JS),
            ])
            ->discoverWidgets(in: app_path('Filament/Applicant/Widgets'), for: 'App\Filament\Applicant\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                RedirectGraduatedApplicantToStudentHub::class,
                Authenticate::class,
                EnforceCanonicalSessionPolicy::class,
            ])
            ->persistentMiddleware([
                RedirectGraduatedApplicantToStudentHub::class,
                EnforceCanonicalSessionPolicy::class,
            ]);
    }
}
