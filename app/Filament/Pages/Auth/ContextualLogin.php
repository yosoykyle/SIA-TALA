<?php

namespace App\Filament\Pages\Auth;

use App\Actions\Applicants\ApplicantEntryReadinessService;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\Auth\Concerns\HasAuthRateLimitCountdown;
use App\Models\User;
use Caresome\FilamentAuthDesigner\Pages\Auth\Login;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;

class ContextualLogin extends Login
{
    use HasAuthRateLimitCountdown;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getRateLimitCountdownContentComponent(),
                $this->getFormContentComponent(),
                $this->getMultiFactorChallengeFormContentComponent(),
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return parent::getFormContentComponent()
            ->extraAttributes(['novalidate' => true])
            ->visible(fn (): bool => blank($this->userUndertakingMultiFactorAuthentication) && ! $this->isAuthRateLimited());
    }

    public function getMultiFactorChallengeFormContentComponent(): Component
    {
        return parent::getMultiFactorChallengeFormContentComponent()
            ->extraAttributes([
                'novalidate' => true,
                'class' => 'tala-auth-verify-card tala-auth-mfa-card',
            ])
            ->visible(fn (): bool => filled($this->userUndertakingMultiFactorAuthentication) && ! $this->isAuthRateLimited());
    }

    protected function shouldShowRateLimitUseAnotherAccount(): bool
    {
        return true;
    }

    protected function getEmailFormComponent(): TextInput
    {
        $component = parent::getEmailFormComponent();
        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament login email component must be a text input.');
        }

        return $component
            ->autocomplete('username')
            ->extraInputAttributes([
                'x-on:focus-email-input.window' => '$nextTick(() => $el.focus())',
            ]);
    }

    protected function getPasswordFormComponent(): TextInput
    {
        $component = parent::getPasswordFormComponent();
        if (! $component instanceof TextInput) {
            throw new LogicException('The Filament login password component must be a text input.');
        }

        return $component
            ->hint(Filament::hasPasswordReset() ? view('filament.components.password-recovery-link') : null);
    }

    protected function getRememberFormComponent(): Checkbox
    {
        $component = parent::getRememberFormComponent();
        if (! $component instanceof Checkbox) {
            throw new LogicException('The Filament remember-device component must be a checkbox.');
        }

        return $component->label('Remember device')->default(false)
            ->helperText('For student and applicant accounts only; ignored for staff.')
            ->visible(fn (): bool => Filament::getCurrentOrDefaultPanel()->getId() !== 'admin');
    }

    public function registerAction(): Action
    {
        return parent::registerAction()
            ->visible(fn (): bool => $this->isApplicantRegistrationAvailable());
    }

    public function isApplicantRegistrationAvailable(): bool
    {
        try {
            return app(ApplicantEntryReadinessService::class)->registrationIsAvailable();
        } catch (QueryException $exception) {
            report($exception);

            return false;
        }
    }

    public function getTitle(): string|Htmlable
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getTitle();
        }

        return 'Sign in';
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        if (Filament::getCurrentOrDefaultPanel()->getId() === 'applicant' && ! $this->isApplicantRegistrationAvailable()) {
            return new HtmlString(view('filament.components.admission-availability-link')->render());
        }

        return 'Access your Servitech account. For students, applicants, and staff.';
    }

    public const AuthenticatingSessionKey = 'tala.contextual_login_in_progress';

    #[Locked]
    public ?string $requestedContext = null;

    public function mount(): void
    {
        $queryContext = request()->query('context');
        $this->requestedContext = is_string($queryContext) && $queryContext !== '' ? $queryContext : null;

        if ($this->requestedContext !== null) {
            session()->put('tala.requested_context', $this->requestedContext);
        } else {
            session()->forget('tala.requested_context');
        }

        if (Filament::auth()->check()) {
            session()->forget('url.intended');

            $user = Filament::auth()->user();
            if ($user instanceof User) {
                /** @var WorkspaceContextResolver $resolver */
                $resolver = app(WorkspaceContextResolver::class);
                $available = $resolver->availableContexts($user);

                $resolver->explainUnavailableEntry($this->requestedContext, $available);

                if (is_string($this->requestedContext) && array_key_exists($this->requestedContext, $available)) {
                    redirect()->to($resolver->select($user, $this->requestedContext));

                    return;
                }

                if (count($available) === 1) {
                    $context = array_key_first($available);
                    redirect()->to($resolver->select($user, $context));

                    return;
                }

                if (count($available) > 1) {
                    $currentPanelId = Filament::getCurrentOrDefaultPanel()->getId();
                    $selected = $resolver->selected($user);
                    $selectedPanel = $selected ? ($available[$selected]['panel'] ?? null) : null;

                    if ($selected !== null && $selectedPanel === $currentPanelId) {
                        redirect()->to($resolver->destinationFor($user, $selected));

                        return;
                    }

                    redirect()->route('workspace-chooser');

                    return;
                }

                redirect()->to('/');

                return;
            }

            redirect()->to(Filament::getUrl());

            return;
        }

        parent::mount();

        $verifiedEmail = session()->pull('tala.verified_email');
        if (is_string($verifiedEmail) && trim($verifiedEmail) !== '') {
            $this->form->fill([
                'email' => Str::lower(trim($verifiedEmail)),
            ]);
        }
    }

    public function authenticate(): ?LoginResponse
    {
        session()->forget('url.intended');

        if (is_string($this->data['email'] ?? null)) {
            $this->data['email'] = Str::lower(trim($this->data['email']));
        }

        $validated = $this->form->getState();
        $email = Str::lower(trim((string) ($validated['email'] ?? '')));
        $user = User::query()->where('email', $email)->first();
        $rateLimitingKey = 'tala-login:'.$email.'|'.request()->ip();
        $wasMultiFactorChallenge = filled($this->userUndertakingMultiFactorAuthentication);
        $mfaUser = $wasMultiFactorChallenge ? $this->getUserUndertakingMultiFactorAuthentication() : null;

        if ($wasMultiFactorChallenge && (bool) ($this->data['multiFactor']['app']['useRecoveryCode'] ?? false)) {
            $this->data['multiFactor']['app']['code'] = null;
            $this->resetValidation('data.multiFactor.app.code');
        }

        if (! $wasMultiFactorChallenge && RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
            $this->triggerLoginRateLimitCountdown($rateLimitingKey);
            $this->resetErrorBag();
            $this->resetValidation();

            return null;
        }

        $this->clearAuthRateLimit();

        if ($user?->isStaffCapable()) {
            $this->data['remember'] = false;
        }

        session()->put(self::AuthenticatingSessionKey, true);
        $this->clearRateLimiter(method: 'authenticate');

        if (! $wasMultiFactorChallenge) {
            // Livewire property updates on data.email/data.password can hydrate previously discovered
            // schemas before authenticate() runs, caching multiFactorChallengeForm as empty while
            // userUndertakingMultiFactorAuthentication is still null. Clear any stale empty cache so
            // parent::authenticate() builds the MFA challenge schema with the authenticated user.
            $this->cacheSchema('multiFactorChallengeForm', null);
        }

        try {
            $this->rejectDisabledAccountWithCorrectPassword($user);

            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            if ($wasMultiFactorChallenge && $mfaUser instanceof Authenticatable) {
                $mfaRateLimitingKey = $this->multiFactorRateLimitingKey($mfaUser);
                $remainingMfaAttempts = RateLimiter::remaining($mfaRateLimitingKey, maxAttempts: 5);

                if ($remainingMfaAttempts <= 0) {
                    $this->startFullCooldownWindow($mfaRateLimitingKey);
                    $this->triggerMfaRateLimitCountdown($mfaRateLimitingKey);

                    throw $exception;
                }

                throw $this->appendRateLimitRemainingWarning($exception, $remainingMfaAttempts);
            }

            RateLimiter::hit($rateLimitingKey, 60);
            $remainingLoginAttempts = RateLimiter::remaining($rateLimitingKey, maxAttempts: 5);

            if ($remainingLoginAttempts <= 0) {
                $this->startFullCooldownWindow($rateLimitingKey);
                $this->triggerLoginRateLimitCountdown($rateLimitingKey);

                throw $exception;
            }

            throw $this->appendRateLimitRemainingWarning($exception, $remainingLoginAttempts);
        } finally {
            session()->forget(self::AuthenticatingSessionKey);
        }

        if ($response instanceof LoginResponse) {
            session()->forget('url.intended');
            RateLimiter::clear($rateLimitingKey);

            $authenticatedUser = Filament::auth()->user();

            if ($wasMultiFactorChallenge && $authenticatedUser instanceof User) {
                RateLimiter::clear($this->multiFactorRateLimitingKey($authenticatedUser));

                activity()
                    ->performedOn($authenticatedUser)
                    ->causedBy($authenticatedUser)
                    ->event('mfa_challenge_succeeded')
                    ->log('MFA challenge succeeded');
            }
        }

        return $response;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if ($user instanceof User) {
            return $user->canAuthenticate();
        }

        return parent::isUserAllowedToAccessPanel($user);
    }

    /**
     * A disabled account is named only after its password is proven correct, so the message does not disclose account status to someone who does not hold the credentials.
     *
     * @throws ValidationException
     */
    private function rejectDisabledAccountWithCorrectPassword(?User $user): void
    {
        if (! $user instanceof User || $user->status !== User::StatusDisabled) {
            return;
        }

        if (! Hash::check((string) ($this->data['password'] ?? ''), $user->password)) {
            return;
        }

        throw ValidationException::withMessages([
            'data.email' => 'Access to this account is disabled. Contact support for help.',
        ]);
    }

    protected function isMultiFactorChallengeSubmissionRateLimited(): bool
    {
        $mfaUser = $this->getUserUndertakingMultiFactorAuthentication();

        if (! $mfaUser instanceof Authenticatable) {
            return parent::isMultiFactorChallengeSubmissionRateLimited();
        }

        $rateLimitingKey = $this->multiFactorRateLimitingKey($mfaUser);

        if (RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
            $this->triggerMfaRateLimitCountdown($rateLimitingKey);
            $this->resetErrorBag();
            $this->resetValidation();

            return true;
        }

        return false;
    }

    protected function isMultiFactorChallengeRateLimited(Authenticatable $user): bool
    {
        $rateLimitingKey = $this->multiFactorRateLimitingKey($user);

        if (RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
            $this->triggerMfaRateLimitCountdown($rateLimitingKey);
            $this->resetErrorBag();
            $this->resetValidation();

            return true;
        }

        $this->clearAuthRateLimit();

        RateLimiter::hit($rateLimitingKey, 60);

        return false;
    }

    private function startFullCooldownWindow(string $rateLimitingKey, int $maxAttempts = 5, int $cooldownSeconds = 60): void
    {
        RateLimiter::clear($rateLimitingKey);
        RateLimiter::increment($rateLimitingKey, $cooldownSeconds, $maxAttempts);
    }

    private function triggerLoginRateLimitCountdown(string $rateLimitingKey): void
    {
        $secondsUntilAvailable = RateLimiter::availableIn($rateLimitingKey);
        $this->data['email'] = null;
        $this->data['password'] = null;
        $this->data['remember'] = false;
        $this->form->fill($this->data);
        $this->startAuthRateLimitCountdown($secondsUntilAvailable, 'login', 60);

        $this->getRateLimitedNotification(new TooManyRequestsException(
            static::class,
            'authenticate',
            request()->ip(),
            $secondsUntilAvailable,
        ))?->send();
    }

    private function triggerMfaRateLimitCountdown(string $rateLimitingKey): void
    {
        $secondsUntilAvailable = RateLimiter::availableIn($rateLimitingKey);
        $this->cacheSchema('multiFactorChallengeForm', null);
        $this->multiFactorChallengeForm->fill();
        $this->startAuthRateLimitCountdown($secondsUntilAvailable, 'mfa', 60);

        $this->getRateLimitedNotification(new TooManyRequestsException(
            static::class,
            'authenticate',
            request()->ip(),
            $secondsUntilAvailable,
        ))?->send();
    }

    private function multiFactorRateLimitingKey(Authenticatable $user): string
    {
        return 'tala-mfa:'.$user->getAuthIdentifier().'|'.request()->ip();
    }

    public function getHeading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getHeading();
        }

        return 'Sign in';
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getMultiFactorChallengeFormActions(): array
    {
        return [
            $this->getMultiFactorAuthenticateFormAction(),
            $this->useAnotherAccountAction(),
        ];
    }

    public function useAnotherAccountAction(): Action
    {
        return Action::make('useAnotherAccount')
            ->label('Use another account')
            ->color('gray')
            ->action(fn () => $this->restartAuthentication());
    }

    public function restartAuthentication(): void
    {
        $this->clearAuthRateLimit();
        $this->userUndertakingMultiFactorAuthentication = null;

        $this->data = [
            'email' => null,
            'password' => null,
            'remember' => false,
        ];

        $this->form->fill($this->data);
        $this->cacheSchema('multiFactorChallengeForm', null);
        $this->discoveredSchemaNames = array_values(array_filter(
            $this->discoveredSchemaNames,
            fn (string $name): bool => $name !== 'multiFactorChallengeForm',
        ));
        unset($this->data['multiFactor']);

        $this->resetErrorBag();
        $this->resetValidation();

        $this->dispatch('focus-email-input');
    }

    public function useAnotherAccount(): void
    {
        $this->restartAuthentication();
    }

    public function restartMultiFactorChallenge(): void
    {
        $this->restartAuthentication();
    }
}
