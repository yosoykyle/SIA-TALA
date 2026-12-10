@props([
    'items' => [],
    'ariaLabel' => 'Summary metrics',
])

@php
    $itemCount = count($items);
@endphp

<section aria-label="{{ $ariaLabel }}" {{ $attributes->class(['tala-metric-bar']) }}>
    <div @class([
        'tala-metric-bar__grid',
        'tala-metric-bar__grid--divided',
        'tala-metric-bar__grid--3' => $itemCount === 3,
        'tala-metric-bar__grid--5' => $itemCount === 5,
    ])>
        @foreach ($items as $item)
            @php
                $href = $item['href'] ?? null;
                $action = $item['action'] ?? null;
                $spa = (bool) ($item['spa'] ?? true);
                $isInteractive = filled($href) || filled($action);
                $active = (bool) ($item['active'] ?? false);
                $tone = in_array(($item['tone'] ?? 'default'), ['default', 'success', 'warning', 'danger'], true)
                    ? (string) $item['tone']
                    : 'default';
                $icon = $item['icon'] ?? null;
                $meta = $item['meta'] ?? null;
                $tag = filled($href) ? 'a' : (filled($action) ? 'button' : 'div');
            @endphp
            <{{ $tag }}
                @if (filled($href))
                    href="{{ $href }}"
                    @if (filled($action))
                        wire:click.prevent="{{ $action }}"
                    @elseif ($spa)
                        wire:navigate
                    @endif
                    @if ($active) aria-current="page" @endif
                @elseif (filled($action))
                    type="button"
                    wire:click="{{ $action }}"
                    @if ($active) aria-pressed="true" @endif
                @endif
                @class([
                    'tala-metric-bar__cell',
                    'tala-metric-bar__cell--interactive' => $isInteractive,
                    'tala-metric-bar__cell--'.$tone => ! $active,
                    'is-active' => $active,
                ])
            >
                <div class="tala-metric-bar__top">
                    <span class="tala-metric-bar__label">{{ $item['label'] }}</span>
                    @if (filled($icon))
                        <x-filament::icon
                            :icon="$icon"
                            @class([
                                'tala-metric-bar__icon',
                                'tala-metric-bar__icon--'.$tone => ! $active,
                            ])
                        />
                    @endif
                </div>
                <p class="tala-metric-bar__value">{{ $item['value'] }}</p>
                @if (isset($item['used'], $item['capacity']) && $item['capacity'] > 0)
                    <div class="tala-capacity-meter" role="meter" aria-label="{{ $item['label'] }}" aria-valuemin="0" aria-valuemax="{{ $item['capacity'] }}" aria-valuenow="{{ $item['used'] }}" aria-valuetext="{{ $item['used'] }} of {{ $item['capacity'] }} used">
                        <div
                            @class(['tala-capacity-meter__fill', 'is-high' => $item['used'] >= $item['capacity'] * 0.8 && $item['used'] < $item['capacity'], 'is-full' => $item['used'] >= $item['capacity']])
                            style="inline-size: {{ min(100, round($item['used'] / $item['capacity'] * 100)) }}%"
                        ></div>
                    </div>
                @endif
                @if (filled($meta))
                    <p class="tala-metric-bar__note">{{ $meta }}</p>
                @endif
            </{{ $tag }}>
        @endforeach
    </div>
</section>
