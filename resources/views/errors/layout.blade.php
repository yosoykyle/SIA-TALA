<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-tala-system-appearance>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $statusCode }} — {{ $pageTitle }} | Servitech Institute Asia Inc.</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" href="{{ asset('images/brand/servitech-crest-favicon.png') }}">
    <script>
        (() => {
            try {
                const stored = localStorage.getItem('theme') || localStorage.getItem('filament:theme:mode');
                const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                const mode = stored === 'dark' || stored === 'light' ? stored : (prefersDark ? 'dark' : 'light');
                document.documentElement.dataset.talaAppearance = mode;
                document.documentElement.classList.toggle('dark', mode === 'dark');

                const prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const motionPaused = prefersReduced || localStorage.getItem('talaErrorMotionPaused') === 'true';
                if (motionPaused) {
                    document.documentElement.dataset.motionPaused = 'true';
                    document.documentElement.classList.add('tala-motion-paused');
                }
            } catch (_) {}
        })();
    </script>
    <link rel="stylesheet" href="{{ asset('fonts/filament/filament/inter/index.css') }}">
    <link rel="stylesheet" href="{{ asset('css/tala-foundation.css') }}">
    <link rel="stylesheet" href="{{ asset('css/tala-error.css') }}">
</head>
<body class="admission-recovery" data-recovery-code="{{ $statusCode }}">
    <div class="error-ambient-stage" aria-hidden="true">
        <div class="error-dot-matrix tala-dot-matrix"></div>
        <span class="error-aurora-ribbon error-aurora-ribbon--a"></span>
        <span class="error-aurora-ribbon error-aurora-ribbon--b"></span>
        <span class="error-aurora-ribbon error-aurora-ribbon--c"></span>
        <div class="error-ambient-trinkets">
            <span class="error-bg-trinket error-bg-trinket--tl-spark" data-tone="primary">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z" /></svg>
            </span>
            <span class="error-bg-trinket error-bg-trinket--tr-ring" data-tone="secondary">
                <svg viewBox="0 0 24 24" focusable="false"><circle class="error-bg-line" cx="12" cy="12" r="8.75" /></svg>
            </span>
            <span class="error-bg-trinket error-bg-trinket--tr-dot" data-tone="primary">
                <span class="error-bg-dot"></span>
            </span>
            <span class="error-bg-trinket error-bg-trinket--bl-arc" data-tone="secondary">
                <svg viewBox="0 0 32 20" focusable="false"><path class="error-bg-line" d="M3 16 C 9 4, 23 4, 29 16" /></svg>
            </span>
            <span class="error-bg-trinket error-bg-trinket--br-plus" data-tone="primary">
                <svg viewBox="0 0 24 24" focusable="false"><path class="error-bg-line" d="M12 3.5 V 20.5 M3.5 12 H 20.5" /></svg>
            </span>
            <span class="error-bg-trinket error-bg-trinket--br-star" data-tone="secondary">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M12 2.5 L 14.1 9.9 L 21.5 12 L 14.1 14.1 L 12 21.5 L 9.9 14.1 L 2.5 12 L 9.9 9.9 Z" /></svg>
            </span>
        </div>
    </div>
    <a class="tala-skip-link" href="#error-content">Skip to main content</a>
    @php
        $authenticatedUser = null;

        if (in_array($statusCode, [403, 404, 429], true)) {
            try {
                $candidateUser = auth()->user();
                if ($candidateUser instanceof \App\Models\User) {
                    $authenticatedUser = $candidateUser;
                }
            } catch (\Throwable) {
                $authenticatedUser = null;
            }
        }

        $workspacePath = $authenticatedUser?->authorizedWorkspacePath();
        $workspaceName = $authenticatedUser?->authorizedWorkspaceName();
        $canReturnToWorkspace = $authenticatedUser !== null && $workspacePath !== null && $workspaceName !== null;
        $canSwitchAccount = $statusCode === 403 && $canReturnToWorkspace;
        $isVerificationRoute = $statusCode === 403
            && request()->routeIs('filament.*.auth.email-verification.verify');
        $verificationPanelId = match (true) {
            request()->routeIs('filament.student.auth.email-verification.verify') => 'student',
            request()->routeIs('filament.admin.auth.email-verification.verify') => 'admin',
            default => 'applicant',
        };
        $verificationPromptRoute = "filament.{$verificationPanelId}.auth.email-verification.prompt";
        $verificationLoginRoute = "filament.{$verificationPanelId}.auth.login";
        $isSignedInVerificationFailure = $isVerificationRoute
            && $authenticatedUser !== null
            && ! $authenticatedUser->hasVerifiedEmail();
        $isGuestVerificationFailure = $isVerificationRoute && $authenticatedUser === null;
        $guidance = match (true) {
            $isSignedInVerificationFailure => 'This verification link is expired, malformed, or no longer the newest link. Request a new link from the verification page.',
            $isGuestVerificationFailure => 'This verification link is expired, malformed, or no longer the newest link. Sign in to request a new verification link.',
            $statusCode === 404 && $canReturnToWorkspace => 'Check the address, then return to '.$workspaceName.' and open the page from your navigation.',
            default => $guidance,
        };
        $mood = match (true) {
            $statusCode === 404 => 'This page wandered off.',
            $statusCode === 403 => 'This door is not yours to open.',
            $statusCode === 419 => 'You were away for a while.',
            $statusCode === 429 => 'Slow down a little.',
            $statusCode === 503 => 'We are tidying up.',
            $statusCode >= 500 => 'That one is on us.',
            default => 'Something is not right with that request.',
        };
    @endphp

    <main id="error-content" class="error-shell" aria-labelledby="error-title" tabindex="-1">
        <article class="error-card error-stage">
            <a
                class="brand"
                href="{{ $canReturnToWorkspace ? url($workspacePath) : url('/') }}"
                aria-label="{{ $canReturnToWorkspace ? 'Return to '.$workspaceName : 'Servitech Institute Asia home' }}"
            >
                <x-tala-panel-brand crest="outlined" />
            </a>

            <div class="error-hero">
            <div class="error-numeral" aria-hidden="true">
                @foreach (str_split((string) $statusCode) as $digit)<span>{{ $digit }}</span>@endforeach
                <svg class="error-plane" viewBox="0 0 220 120" focusable="false">
                    <path class="error-plane-trail" d="M6 96 C 46 108, 74 70, 52 56 C 30 42, 22 78, 62 80 C 104 82, 132 46, 168 34" />
                    <path class="error-plane-body" d="M170 22 L 214 8 L 190 46 L 183 33 Z" />
                    <path class="error-plane-fold" d="M183 33 L 214 8 L 176 30 Z" />
                </svg>
                <svg class="error-trinket error-trinket-spark" viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z" /></svg>
                <svg class="error-trinket error-trinket-spark error-trinket-spark-small" viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z" /></svg>
                <svg class="error-trinket error-trinket-ring" viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="9" /></svg>
                <svg class="error-trinket error-trinket-plus" viewBox="0 0 24 24" focusable="false"><path d="M12 3 V 21 M3 12 H 21" /></svg>
                <svg class="error-trinket error-trinket-squiggle" viewBox="0 0 64 20" focusable="false"><path d="M2 10 C 8 0, 14 20, 20 10 S 32 0, 38 10 S 50 20, 62 10" /></svg>
                <svg class="error-trinket error-trinket-plane" viewBox="0 0 48 44" focusable="false"><path d="M2 16 L 46 2 L 22 40 L 15 27 Z" /></svg>
                <span class="error-trinket error-trinket-dot"></span>
                <span class="error-trinket error-trinket-dot error-trinket-dot-far"></span>
            </div>
            <div class="error-copy">
            <p class="error-mood">{{ $mood }}</p>
            <p class="status-code sr-only">Error {{ $statusCode }}</p>
            <h1 id="error-title">{{ $pageTitle }}</h1>
            <p class="summary">{{ $summary }}</p>

            <section class="next-step" aria-labelledby="next-step-title">
                <h2 id="next-step-title">What you can do</h2>
                <p>{{ $guidance }}</p>
            </section>

            <div class="error-actions">
                @if ($isSignedInVerificationFailure)
                    <a class="primary-action" href="{{ route($verificationPromptRoute) }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3.5 6.5h17v11h-17zM4 7l8 6.5L20 7" /></svg>Request a new verification link</a>
                    <button class="secondary-action" type="button" data-open-account-switch><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 4 3 8l4 4M3 8h13a4 4 0 0 1 4 4M17 20l4-4-4-4M21 16H8a4 4 0 0 1-4-4" /></svg>Use another account</button>
                @elseif ($isGuestVerificationFailure)
                    <a class="primary-action" href="{{ route($verificationLoginRoute) }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3" /></svg>Sign in to request a new link</a>
                    <a class="secondary-action" href="{{ url('/') }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 11.5 12 4l9 7.5M5.5 10v9.5h13V10M10 19.5v-5h4v5" /></svg>Back to home</a>
                @elseif ($canSwitchAccount)
                    <a class="primary-action" href="{{ url($workspacePath) }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10 6 4 12l6 6M4 12h16" /></svg>Return to {{ $workspaceName }}</a>
                    <button class="secondary-action" type="button" data-open-account-switch><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 4 3 8l4 4M3 8h13a4 4 0 0 1 4 4M17 20l4-4-4-4M21 16H8a4 4 0 0 1-4-4" /></svg>Use another account</button>
                @elseif ($canReturnToWorkspace)
                    <a class="primary-action" href="{{ url($workspacePath) }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10 6 4 12l6 6M4 12h16" /></svg>Return to {{ $workspaceName }}</a>
                @elseif ($statusCode === 419)
                    <a class="primary-action" href="{{ route('public.sign-in') }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3" /></svg>Sign in again</a>
                    <a class="secondary-action" href="{{ url('/') }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 11.5 12 4l9 7.5M5.5 10v9.5h13V10M10 19.5v-5h4v5" /></svg>Back to home</a>
                @else
                    <a class="primary-action" href="{{ url('/') }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 11.5 12 4l9 7.5M5.5 10v9.5h13V10M10 19.5v-5h4v5" /></svg>Back to home</a>
                @endif
            </div>

            <div class="error-utility-bar">
                <nav class="error-support" aria-label="Support">
                    <a class="error-support-link" href="{{ route('home', ['modal' => 'support']) }}">
                        <span>Contact support</span>
                        <svg class="error-support-link__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false">
                            <path fill-rule="evenodd" d="M3 10a.75.75 0 0 1 .75-.75h10.638L10.23 5.29a.75.75 0 1 1 1.04-1.08l5.5 5.25a.75.75 0 0 1 0 1.08l-5.5 5.25a.75.75 0 1 1-1.04-1.08l4.158-3.96H3.75A.75.75 0 0 1 3 10Z" clip-rule="evenodd" />
                        </svg>
                    </a>
                </nav>
                <button
                    type="button"
                    class="error-motion-toggle"
                    data-error-motion-toggle
                    aria-pressed="false"
                    aria-label="Pause background motion"
                    title="Pause background motion"
                >
                    <svg class="error-motion-toggle__icon error-motion-toggle__icon--pause" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false">
                        <path d="M5.75 3a.75.75 0 0 0-.75.75v12.5c0 .414.336.75.75.75h1.5a.75.75 0 0 0 .75-.75V3.75A.75.75 0 0 0 7.25 3h-1.5ZM12.75 3a.75.75 0 0 0-.75.75v12.5c0 .414.336.75.75.75h1.5a.75.75 0 0 0 .75-.75V3.75a.75.75 0 0 0-.75-.75h-1.5Z" />
                    </svg>
                    <svg class="error-motion-toggle__icon error-motion-toggle__icon--play" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false">
                        <path d="M6.3 2.84A1.5 1.5 0 0 0 4 4.11v11.78a1.5 1.5 0 0 0 2.3 1.27l9.344-5.891a1.5 1.5 0 0 0 0-2.538L6.3 2.841Z" />
                    </svg>
                    <span class="sr-only" data-error-motion-label>Pause background motion</span>
                </button>
            </div>
            </div>
            </div>
        </article>
    </main>

    @if ($canSwitchAccount)
        <dialog class="account-switch-dialog" data-account-switch-dialog aria-labelledby="account-switch-title">
            <form method="dialog" class="dialog-close-form">
                <button class="dialog-close" type="submit" aria-label="Close account switch confirmation">&times;</button>
            </form>
            <h2 id="account-switch-title">Use another account?</h2>
            <p>
                You are signed in as <strong>{{ $authenticatedUser->getFilamentName() }}</strong>
                ({{ $authenticatedUser->email }}). Continuing will securely sign out this account.
            </p>
            <div class="dialog-actions">
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="primary-action" type="submit"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14 4h5.5v16H14M10 8l-4 4 4 4M6 12h10" /></svg>Sign out and continue</button>
                </form>
                <a class="secondary-action" href="{{ url($workspacePath) }}"><svg class="action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10 6 4 12l6 6M4 12h16" /></svg>Stay in {{ $workspaceName }}</a>
            </div>
        </dialog>
    @endif
    <script src="{{ asset('js/tala-error.js') }}" defer></script>
</body>
</html>
