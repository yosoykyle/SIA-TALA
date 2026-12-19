@if (filled($statusNotice = session('status')))
    @php
        $statusVariant = in_array(session('status_variant'), ['success', 'info', 'warning', 'danger'], true)
            ? session('status_variant')
            : 'info';
        $statusIcon = match ($statusVariant) {
            'success' => 'heroicon-m-check-circle',
            'warning' => 'heroicon-m-exclamation-triangle',
            'danger' => 'heroicon-m-exclamation-circle',
            default => 'heroicon-m-information-circle',
        };
    @endphp
    <div
        x-data="{ open: true }"
        x-show="open"
        x-transition.opacity.duration.150ms
        class="tala-auth-status-banner tala-auth-status-banner--{{ $statusVariant }} tala-access-alert--{{ $statusVariant }} mb-4"
        role="status"
    >
        <x-filament::icon :icon="$statusIcon" class="tala-auth-status-banner__icon" aria-hidden="true" />
        <p class="tala-auth-status-banner__text">{{ $statusNotice }}</p>
        <button
            type="button"
            class="tala-auth-status-banner__close"
            aria-label="Dismiss notice"
            x-on:click="open = false"
        >
            <x-filament::icon icon="heroicon-m-x-mark" class="tala-auth-status-banner__close-icon" aria-hidden="true" />
        </button>
    </div>
@endif
