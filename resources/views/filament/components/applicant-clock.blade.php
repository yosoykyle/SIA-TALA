@php($now = now()->timezone('Asia/Manila'))

{{-- Shared topbar calendar button. The panel shows the live date and time and the academic calendar, loaded only when opened (#94). --}}
<div
    class="tala-clock-root"
    x-data="{
        now: new Date(),
        date: { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'Asia/Manila' },
        day: { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'Asia/Manila' },
        time: { hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' },
        format(options) { return new Intl.DateTimeFormat('en-US', options).format(this.now) },
        timer: null,
        init() { this.timer = setInterval(() => this.now = new Date(), 15000) },
        destroy() { clearInterval(this.timer) },
    }"
>
<x-filament::dropdown placement="bottom-end" shift teleport width="sm" max-height="min(42rem, calc(100dvh - 6rem))">
    <x-slot:trigger>
        <button type="button" class="tala-clock" title="Academic calendar" data-tala-clock>
            <x-filament::icon icon="heroicon-o-calendar-days" class="tala-clock__icon" aria-hidden="true" />
            <span class="fi-sr-only">Academic calendar. </span>
            <time class="tala-clock__date" datetime="{{ $now->toDateString() }}" x-bind:datetime="now.toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })" x-text="format(day)">{{ $now->format('D, M j') }}</time>
            <time class="tala-clock__time" datetime="{{ $now->toIso8601String() }}" x-bind:datetime="now.toISOString()" x-text="format(time)">{{ $now->format('g:i A') }}</time>
        </button>
    </x-slot:trigger>

    <div
        class="tala-clock-now"
        data-tala-clock-now
    >
        <time datetime="{{ $now->toDateString() }}" x-bind:datetime="now.toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })" x-text="format(date)">{{ $now->format('D, M j, Y') }}</time>
        <time datetime="{{ $now->toIso8601String() }}" x-bind:datetime="now.toISOString()" x-text="format(time)">{{ $now->format('g:i A') }}</time>
    </div>

    <div
        x-data="{
            html: '',
            state: 'idle',
            loadedAt: 0,
            async load() {
                if (this.state === 'loading' || (this.state === 'ready' && Date.now() - this.loadedAt < 60000)) { return }
                this.state = this.html ? 'ready' : 'loading'
                try {
                    const response = await fetch(@js(route('academic-calendar.panel')), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } })
                    if (response.status === 401 || response.redirected) { window.location.reload(); return }
                    if (! response.ok) { throw new Error('calendar') }
                    this.html = await response.text()
                    this.loadedAt = Date.now()
                    this.state = 'ready'
                } catch {
                    this.state = this.html ? 'ready' : 'failed'
                }
            },
        }"
        x-intersect="load()"
    >
        <div class="tala-calendar-panel__status" x-show="state === 'idle' || state === 'loading'" role="status">
            <x-filament::loading-indicator class="h-5 w-5" />
            <span>Loading calendar</span>
        </div>
        <div x-show="state === 'failed'" x-cloak>
            <x-servitech-empty-state heading-tag="h2" icon="heroicon-o-exclamation-circle" heading="The calendar could not load" description="Check your connection and try again.">
                <x-filament::button color="gray" size="sm" x-on:click="load()">Try again</x-filament::button>
            </x-servitech-empty-state>
        </div>
        <div x-show="state === 'ready'" x-cloak x-html="html"></div>
    </div>
</x-filament::dropdown>
</div>
