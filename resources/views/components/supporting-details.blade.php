@props([
    'summary',
    'inset' => false,
    'prominent' => false,
    'icon' => null,
    'badge' => null,
    'description' => null,
])

<details {{ $attributes->class([
    'tala-supporting-details',
    'tala-supporting-details--inset' => $inset,
    'tala-supporting-details--prominent' => $prominent,
]) }}>
    <summary class="tala-supporting-details__trigger">
        <span class="tala-supporting-details__lead">
            @if (filled($icon))
                <span class="tala-supporting-details__icon" aria-hidden="true">
                    <x-filament::icon :icon="$icon" />
                </span>
            @endif
            <span class="tala-supporting-details__titles">
                <span class="tala-supporting-details__label">{{ $summary }}</span>
                @if (filled($description))
                    <span class="tala-supporting-details__description">{{ $description }}</span>
                @endif
            </span>
        </span>
        <span class="tala-supporting-details__end">
            @if (filled($badge))
                <span class="tala-supporting-details__badge">{{ $badge }}</span>
            @endif
            <x-filament::icon icon="heroicon-m-chevron-down" class="tala-supporting-details__chevron" aria-hidden="true" />
        </span>
    </summary>
    <div class="tala-supporting-details__content">{{ $slot }}</div>
</details>
