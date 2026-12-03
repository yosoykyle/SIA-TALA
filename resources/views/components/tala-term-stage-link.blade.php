@props(['number', 'label', 'href', 'summary', 'locked' => false])

<a {{ \Filament\Support\generate_href_html($href) }} {{ $attributes->class('tala-stage-bar__step') }}>
    <span class="tala-stage-bar__top">
        <span class="tala-stage-bar__title">
            @if ($locked)
                <x-filament::icon icon="heroicon-o-lock-closed" class="tala-stage-bar__lock-icon" aria-hidden="true" />
            @endif
            <span>{{ $number }}. {{ $label }}</span>
        </span>
        {{ $slot }}
    </span>
    <span class="tala-stage-bar__summary">{{ $summary }}</span>
</a>
