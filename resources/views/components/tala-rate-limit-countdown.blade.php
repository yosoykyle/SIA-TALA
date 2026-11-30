@props([
    'remainingSeconds' => null,
    'totalSeconds' => null,
    'context' => null,
    'showUseAnotherAccount' => false,
    'footerHtml' => null,
    'mood' => 'Hold on a moment',
    'title' => 'Too many attempts',
    'summary' => 'To protect accounts, please wait until the timer finishes before trying again.',
])

@php
    $livewire = isset($this) ? $this : null;
    $remaining = max(0, (int) ($remainingSeconds ?? $livewire?->rateLimitRemainingSeconds ?? 0));
    $total = max(1, $remaining, (int) ($totalSeconds ?? $livewire?->rateLimitTotalSeconds ?? 60));
    $resolvedContext = (string) ($context ?? $livewire?->rateLimitContext ?? 'login');
    $phase = $remaining > 0 && $remaining <= 10 ? 'calm' : 'warm';
    $remainingText = (string) $remaining;
    $firstDigit = strlen($remainingText) > 1 ? substr($remainingText, 0, -1) : $remainingText;
    $secondDigit = strlen($remainingText) > 1 ? substr($remainingText, -1) : '';
    $progressScale = round(max(0, min(1, $remaining / $total)), 4);
    $resolvedMood = filled($mood ?? null) ? (string) $mood : 'Hold on a moment';
    $resolvedTitle = filled($title ?? null) ? (string) $title : 'Too many attempts';
    $resolvedSummary = filled($summary ?? null) ? (string) $summary : 'To protect accounts, please wait until the timer finishes before trying again.';
    $cssVersion = is_file(public_path('css/tala-auth-countdown.css')) ? filemtime(public_path('css/tala-auth-countdown.css')) : '1';
    $jsVersion = is_file(public_path('js/tala-auth-countdown.js')) ? filemtime(public_path('js/tala-auth-countdown.js')) : '1';
    $scriptUrl = asset('js/tala-auth-countdown.js').'?v='.$jsVersion;
@endphp

<link rel="stylesheet" href="{{ asset('css/tala-auth-countdown.css').'?v='.$cssVersion }}">
<section
    class="tala-auth-countdown tala-auth-verify-card"
    data-tala-auth-countdown
    data-context="{{ $resolvedContext }}"
    data-phase="{{ $phase }}"
    data-remaining-seconds="{{ $remaining }}"
    data-total-seconds="{{ $total }}"
    data-script-url="{{ $scriptUrl }}"
    role="region"
    aria-labelledby="tala-auth-countdown-title"
    aria-describedby="tala-auth-countdown-summary"
    x-data="{
        init() {
            this.$el.__talaWire = this.$wire;
            if (window.talaAuthCountdownMount) {
                window.talaAuthCountdownMount(this.$el, this.$wire);
                return;
            }
            if (!document.querySelector('script[data-tala-auth-countdown-loader]')) {
                const script = document.createElement('script');
                script.src = this.$el.dataset.scriptUrl;
                script.dataset.talaAuthCountdownLoader = 'true';
                document.head.appendChild(script);
            }
        }
    }"
>
    <div class="tala-auth-countdown__body">
        <p class="tala-idle-mood">{{ $resolvedMood }}</p>
        <x-tala-auth-countdown-dial>
            <div class="tala-idle-count">
                <div class="tala-idle-numeral"><span>{{ $firstDigit }}</span><span>{{ $secondDigit }}</span></div>
                <span class="tala-idle-unit">seconds</span>
            </div>
        </x-tala-auth-countdown-dial>
        <div class="tala-auth-countdown-progress" aria-hidden="true">
            <div class="tala-auth-countdown-progress-fill" style="transform: scaleX({{ $progressScale }})"></div>
        </div>
        <div class="tala-idle-copy">
            <h2 id="tala-auth-countdown-title">{{ $resolvedTitle }}</h2>
            <p class="tala-idle-summary" id="tala-auth-countdown-summary">{{ $resolvedSummary }}</p>
            <p class="sr-only" aria-live="polite" data-auth-countdown-live>
                Please wait {{ $remaining }} seconds before trying again.
            </p>
        </div>
    </div>
    @if ($showUseAnotherAccount || filled($footerHtml))
        <div class="tala-auth-verify-card__actions tala-idle-actions">
            @if ($showUseAnotherAccount)
                <x-filament::button
                    type="button"
                    color="gray"
                    wire:click="useAnotherAccount"
                    data-rate-limit-use-another-account
                >
                    Use another account
                </x-filament::button>
            @endif
            @if (filled($footerHtml))
                {{ $footerHtml }}
            @endif
        </div>
    @endif
</section>
<script src="{{ $scriptUrl }}" data-navigate-once></script>
