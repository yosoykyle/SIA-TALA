@props(['entry', 'icon'])

@php
    $starts = \Carbon\CarbonImmutable::parse($entry['starts_on']);
    $ends = \Carbon\CarbonImmutable::parse($entry['ends_on']);
    $sameDay = $starts->isSameDay($ends);
@endphp

<li @class(['calendar-entry', 'calendar-kind--'.$entry['kind'], 'calendar-entry--ended' => $entry['status'] === 'Ended'])>
    <span class="calendar-entry__icon" aria-hidden="true"><x-filament::icon :icon="$icon" class="tala-public-icon" /></span>
    <div class="calendar-entry__copy">
        <p class="calendar-entry__title">{{ $entry['label'] }}</p>
        <p class="calendar-entry__date">
            <time datetime="{{ $entry['starts_on'] }}">{{ $starts->format('M j') }}</time>
            @if (! $sameDay)
                – <time datetime="{{ $entry['ends_on'] }}">{{ $ends->format('M j') }}</time>
            @endif
            @if ($entry['no_classes'])
                · No classes
            @endif
            @if ($entry['status'] === 'Ongoing')
                · {{ $sameDay ? 'Today' : 'Ongoing' }}
            @endif
        </p>
        @if ($entry['cutoff_label'])
            <p class="calendar-entry__date">{{ $entry['cutoff_label'] }} on the last day, Philippine time</p>
        @endif
    </div>
</li>
