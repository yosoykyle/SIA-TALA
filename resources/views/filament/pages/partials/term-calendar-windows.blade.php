@props([
    'windows' => [],
    'locked' => false,
])
<dl @class(['tala-calendar-activity-list', 'is-locked' => $locked])>
    @foreach ($windows as $window)
        <div @class([
            'tala-calendar-activity',
            'is-recorded' => ($window['opens_on_iso'] ?? null) !== null,
            'is-unset' => ($window['opens_on_iso'] ?? null) === null,
            'is-locked' => $locked,
            'is-highlighted' => (bool) ($window['is_highlighted'] ?? false),
        ])>
            <dt>
                <x-filament::icon :icon="$window['icon']" aria-hidden="true" />
                <span class="tala-calendar-activity__label">
                    <span>{{ $window['label'] }}</span>
                    @if (filled($window['inline_tag'] ?? null))
                        <span class="tala-calendar-inline-tag">{{ $window['inline_tag'] }}</span>
                    @endif
                    @if (filled($window['hint'] ?? null))
                        <span class="tala-calendar-activity__hint">{{ $window['hint'] }}</span>
                    @elseif (filled($window['note'] ?? null))
                        <small>{{ $window['note'] }}</small>
                    @endif
                </span>
            </dt>
            <dd>
                @if (filled($window['opens_on_iso'] ?? null) && filled($window['closes_on_iso'] ?? null))
                    <div class="tala-calendar-activity-period">
                        <strong class="tabular-nums">
                            <time datetime="{{ $window['opens_on_iso'] }}">{{ $window['opens_on_label'] }}</time>
                            –
                            <time datetime="{{ $window['closes_on_iso'] }}">{{ $window['closes_on_label'] }}</time>
                        </strong>
                        @if (filled($window['cutoff_label'] ?? null))
                            <small class="tabular-nums">
                                @if (filled($window['closes_at_iso'] ?? null))
                                    <time datetime="{{ $window['closes_at_iso'] }}">{{ $window['cutoff_label'] }}</time>
                                @else
                                    {{ $window['cutoff_label'] }}
                                @endif
                            </small>
                        @endif
                    </div>
                    <x-filament::badge :color="$window['status_color'] ?? 'gray'" size="sm">{{ $window['status'] }}</x-filament::badge>
                @else
                    <span class="tala-calendar-unset">Not set</span>
                @endif
            </dd>
        </div>
    @endforeach
</dl>
