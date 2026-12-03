@php
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();

    // Reuse the SIA trinket vocabulary & scatter field from tala-idle / tala-solver-stage.
    $shapes = [
        'spark' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z"/></svg>',
        'ring' => '<svg viewBox="0 0 24 24" focusable="false"><circle class="tala-role-switch-trinket-line" cx="12" cy="12" r="9"/></svg>',
        'plus' => '<svg viewBox="0 0 24 24" focusable="false"><path class="tala-role-switch-trinket-line" d="M12 3 V 21 M3 12 H 21"/></svg>',
        'squiggle' => '<svg viewBox="0 0 64 20" focusable="false"><path class="tala-role-switch-trinket-line" d="M2 10 C 8 0, 14 20, 20 10 S 32 0, 38 10 S 50 20, 62 10"/></svg>',
        'plane' => '<svg viewBox="0 0 48 44" focusable="false"><path d="M2 16 L 46 2 L 22 40 L 15 27 Z"/></svg>',
        'dot' => '<span class="tala-role-switch-trinket-dot"></span>',
    ];

    // [shape, left%, top%, sizeRem, motion, durationSec, delaySec]
    $scatter = [
        ['spark', 8, 14, 1.4, 'twinkle', 6, -0.4],
        ['ring', 17, 62, 1.1, 'bob', 8, -0.9],
        ['plus', 26, 28, 1.0, 'turn', 24, -1.3],
        ['squiggle', 6, 82, 3.2, 'sway', 9, -1.7],
        ['plane', 21, 88, 1.8, 'glide', 13, -2.1],
        ['dot', 31, 74, 0.5, 'bob', 7, -2.5],
        ['spark', 13, 40, 0.9, 'twinkle', 5, -2.9],
        ['dot', 24, 10, 0.4, 'twinkle', 6, -3.4],
        ['spark', 90, 20, 1.2, 'twinkle', 7, -3.8],
        ['ring', 80, 36, 1.5, 'bob', 10, -4.2],
        ['plus', 71, 14, 1.1, 'turn', 28, -4.6],
        ['squiggle', 84, 70, 3.0, 'sway', 11, -5.0],
        ['plane', 74, 84, 1.6, 'glide', 15, -5.5],
        ['dot', 67, 66, 0.5, 'bob', 8, -5.9],
        ['spark', 93, 52, 0.8, 'twinkle', 5, -6.3],
        ['dot', 77, 54, 0.4, 'twinkle', 6, -6.7],
        ['ring', 43, 92, 0.9, 'bob', 9, -7.1],
        ['plus', 58, 6, 0.8, 'turn', 22, -7.5],
    ];
@endphp
<div
    class="tala-role-switch-veil"
    id="tala-role-switch-veil"
    data-tala-role-switch-overlay
    data-phase="idle"
    data-state="idle"
    data-settled="false"
    hidden
    aria-hidden="true"
>
    {{-- 3-orb living Aura-Glow mesh + breathing edge aura --}}
    <div class="tala-role-switch-glow tala-role-switch-glow--a" aria-hidden="true"></div>
    <div class="tala-role-switch-glow tala-role-switch-glow--b" aria-hidden="true"></div>
    <div class="tala-role-switch-glow tala-role-switch-glow--c" aria-hidden="true"></div>
    <div class="tala-role-switch-edge" aria-hidden="true"></div>

    {{-- Coordinated ambient trinket field --}}
    <div class="tala-role-switch-field" aria-hidden="true">
        @foreach ($scatter as $index => [$shape, $x, $y, $sizeRem, $motion, $duration, $delay])
            @php
                $distance = hypot($x - 50, $y - 46) / 70;
                $rippleDelay = round(min($distance * 0.28, 0.34), 3);
                $tone = $index % 2 === 1 ? 'secondary' : 'primary';
            @endphp
            <span
                class="tala-role-switch-trinket"
                data-shape="{{ $shape }}"
                data-motion="{{ $motion }}"
                data-tone="{{ $tone }}"
                data-x="{{ $x }}"
                data-y="{{ $y }}"
                style="left: {{ $x }}%; top: {{ $y }}%; inline-size: {{ $sizeRem }}rem; --trinket-size: {{ $sizeRem }}rem; --trinket-duration: {{ $duration }}s; --trinket-delay: {{ $delay }}s; --ripple-delay: {{ $rippleDelay }}s;"
            >
                <span class="tala-role-switch-trinket__inner">{!! $shapes[$shape] !!}</span>
            </span>
        @endforeach
    </div>

    {{-- Subtle expanding sonar rings radiating behind the center stage while loading --}}
    <div class="tala-role-switch-sonar-wrap" aria-hidden="true">
        <span class="tala-role-switch-sonar tala-role-switch-sonar--1"></span>
        <span class="tala-role-switch-sonar tala-role-switch-sonar--2"></span>
    </div>

    <div class="tala-role-switch-stage">
        <div class="tala-role-switch-brand" translate="no" aria-hidden="true">
            <img
                src="{{ asset('images/brand/servitech-crest-outlined-192.webp') }}"
                alt=""
                class="tala-role-switch-brand__crest tala-crest-outlined"
                width="40"
                height="40"
                decoding="sync"
                fetchpriority="high"
            >
            <span class="tala-role-switch-brand__name">
                <span class="tala-role-switch-brand__school">Servitech</span>
                <span class="tala-role-switch-brand__institution">Institute Asia</span>
            </span>
        </div>

        <span class="tala-role-switch-divider" aria-hidden="true"></span>

        <p class="tala-role-switch-kicker" aria-hidden="true">
            <span class="tala-role-switch-kicker__indicator">
                <span class="tala-role-switch-pulse-dot"></span>
                <svg class="tala-role-switch-check" viewBox="0 0 20 20" fill="currentColor" focusable="false">
                    <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd"/>
                </svg>
            </span>
            <span class="tala-role-switch-kicker__person" data-tala-role-switch-person></span>
            <span class="tala-role-switch-kicker__sep" data-tala-role-switch-sep hidden>·</span>
            <span class="tala-role-switch-kicker__status" data-tala-role-switch-status>Switching workspace</span>
        </p>

        <div class="tala-role-switch-slot" aria-hidden="true">
            <span class="tala-role-switch-bloom"></span>
            <div class="tala-role-switch-reel-viewport">
                <div class="tala-role-switch-reel" data-tala-role-switch-reel></div>
            </div>
        </div>

        <div class="tala-role-switch-beam" aria-hidden="true">
            <span class="tala-role-switch-beam__fill"></span>
        </div>

        <p
            class="fi-sr-only"
            role="status"
            aria-live="polite"
            data-tala-role-switch-label
        ></p>
    </div>
</div>
<script @if (filled($nonce)) nonce="{{ $nonce }}" @endif data-tala-role-switch-hydrate>
(() => {
    const root = document.documentElement;
    if (root.dataset.talaRoleSwitching !== 'arriving') {
        return;
    }
    const overlay = document.getElementById('tala-role-switch-veil');
    const label = overlay?.querySelector('[data-tala-role-switch-label]');
    const personEl = overlay?.querySelector('[data-tala-role-switch-person]');
    const sepEl = overlay?.querySelector('[data-tala-role-switch-sep]');
    const statusEl = overlay?.querySelector('[data-tala-role-switch-status]');
    const reelEl = overlay?.querySelector('[data-tala-role-switch-reel]');
    const target = (root.dataset.talaRoleTarget || '').trim();
    const personName = (root.dataset.talaRolePerson || '').trim();

    if (overlay) {
        overlay.hidden = false;
        overlay.dataset.phase = 'arriving';
        overlay.dataset.state = 'loading-glow';
        overlay.dataset.settled = 'false';
        overlay.removeAttribute('aria-hidden');
    }
    if (label && target) {
        label.textContent = `Switching to ${target} workspace`;
    }
    if (personEl && personName) {
        personEl.textContent = personName;
        if (sepEl) sepEl.hidden = false;
    }
    if (statusEl) {
        statusEl.textContent = 'Loading workspace';
    }
    if (reelEl && target) {
        reelEl.textContent = '';
        const span = document.createElement('span');
        span.className = 'tala-role-switch-reel__item is-target';
        span.textContent = target;
        reelEl.appendChild(span);
    }
})();
</script>
