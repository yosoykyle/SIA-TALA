@php
    $resolvedRemainingSeconds = array_key_exists('remainingSeconds', get_defined_vars())
        ? ($remainingSeconds === null ? null : max(0, (int) $remainingSeconds))
        : (isset($expiresAtMilliseconds) && $expiresAtMilliseconds !== null
            ? max(0, (int) floor(($expiresAtMilliseconds - now()->getTimestampMs()) / 1000))
            : null);

    $resolvedClock = $initialClock
        ?? ($resolvedRemainingSeconds !== null
            ? sprintf('%02d:%02d', intdiv($resolvedRemainingSeconds, 60), $resolvedRemainingSeconds % 60)
            : null);
    $expirationMinutes = (int) config('auth.verification.expire', 60);
    $totalSeconds = max(1, $expirationMinutes * 60);
    $cssVersion = filemtime(public_path('css/tala-auth-countdown.css'));
@endphp

<link rel="stylesheet" href="{{ asset('css/tala-auth-countdown.css').'?v='.$cssVersion }}">
<div class="tala-auth-verify-card tala-verification-card tala-auth-countdown" wire:poll.4s.visible="checkVerificationStatus">
    <div class="tala-auth-countdown__body">
        <p class="tala-idle-summary">A verification link was sent to your email address.</p>
        @if ($resolvedRemainingSeconds === null)
            <p class="tala-idle-mood">
                Link expires {{ $expirationMinutes }} minutes after it was sent.
            </p>
        @else
            <div
                wire:key="verification-countdown-{{ $sentAtKey ?? 'active' }}"
                class="tala-verification-clock"
                x-data="{
                    initialSeconds: {{ $resolvedRemainingSeconds }},
                    startedAt: performance.now(),
                    elapsedSeconds: 0,
                    timerId: null,
                    init() {
                        this.timerId = setInterval(() => {
                            this.elapsedSeconds = Math.floor((performance.now() - this.startedAt) / 1000);
                        }, 1000);
                    },
                    destroy() {
                        if (this.timerId !== null) {
                            clearInterval(this.timerId);
                        }
                    },
                    get remainingSeconds() {
                        return Math.max(0, this.initialSeconds - this.elapsedSeconds);
                    },
                    get clock() {
                        const minutes = Math.floor(this.remainingSeconds / 60);
                        const seconds = this.remainingSeconds % 60;

                        return String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
                    },
                }"
            >
                <div x-show="remainingSeconds > 0" @if ($resolvedRemainingSeconds === 0) style="display: none" @endif>
                    <p class="tala-idle-mood" aria-hidden="true">Link expires in</p>
                    <x-tala-auth-countdown-dial>
                        <div class="tala-idle-count">
                            <div class="tala-idle-numeral" x-text="clock">{{ $resolvedClock }}</div>
                            <span class="tala-idle-unit">Minutes : seconds</span>
                        </div>
                    </x-tala-auth-countdown-dial>
                    <p class="sr-only" role="timer" x-text="'Link expires in ' + clock">Link expires in {{ $resolvedClock }}</p>
                    <div class="tala-auth-countdown-progress" aria-hidden="true">
                        <div
                            class="tala-auth-countdown-progress-fill"
                            style="transform: scaleX({{ min(1, $resolvedRemainingSeconds / $totalSeconds) }})"
                            x-bind:style="{ transform: 'scaleX(' + Math.min(1, remainingSeconds / {{ $totalSeconds }}) + ')' }"
                        ></div>
                    </div>
                </div>
                <p class="tala-idle-mood" role="status" x-show="remainingSeconds === 0" @if ($resolvedRemainingSeconds > 0) style="display: none" @endif>
                    This link has expired. Resend a new verification link.
                </p>
            </div>
        @endif

        <p class="tala-idle-summary">
            Only the most recent verification link can be used. This page will continue automatically once you verify.
        </p>
    </div>

    @if (isset($resendActionHtml))
        <div class="tala-auth-verify-card__actions tala-workspace-feature__action">
            {{ $resendActionHtml }}
        </div>
    @endif
</div>
