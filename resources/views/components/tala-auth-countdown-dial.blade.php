<div class="tala-idle-dial" aria-hidden="true">
    <span class="tala-countdown-charm tala-countdown-charm--spark">
        <svg viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z"/></svg>
    </span>
    <span class="tala-countdown-charm tala-countdown-charm--ring">
        <svg viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="8.5"/></svg>
    </span>
    <span class="tala-countdown-charm tala-countdown-charm--plus">
        <svg viewBox="0 0 24 24" focusable="false"><path d="M12 4 V 20 M4 12 H 20"/></svg>
    </span>
    {{ $slot }}
    <svg class="tala-idle-plane" viewBox="0 0 220 120" focusable="false">
        <path class="tala-idle-plane-trail" d="M6 96 C 46 108, 74 70, 52 56 C 30 42, 22 78, 62 80 C 104 82, 132 46, 168 34" />
        <path d="M170 22 L 214 8 L 190 46 L 183 33 Z" />
        <path class="tala-idle-plane-fold" d="M183 33 L 214 8 L 176 30 Z" />
    </svg>
    <span class="tala-countdown-charm tala-countdown-charm--dot"></span>
</div>
