@php
    $kinds = \App\Support\CalendarEntryKinds::all();
    $currentKey = substr($today, 0, 7);
    $start = max(0, (int) array_search($currentKey, array_column($months, 'key'), true));
@endphp

<div class="tala-calendar-panel" x-data="{ month: {{ $start }}, last: {{ max(0, count($months) - 1) }} }">
    @if ($unavailable)
        <x-servitech-empty-state heading-tag="h2" icon="heroicon-o-calendar" heading="The calendar is temporarily unavailable" description="Please try again later, or contact the Registrar for current dates." />
    @elseif (! $hasEntries)
        <x-servitech-empty-state heading-tag="h2" icon="heroicon-o-calendar" heading="No academic calendar yet" description="Dates appear here once the Registrar activates the term calendar." />
    @else
        <div class="tala-calendar-panel__nav">
            <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" label="Previous month" x-on:click="month = Math.max(0, month - 1)" x-bind:disabled="month === 0" />
            <div aria-live="polite">
                @foreach ($months as $index => $month)
                    <h2 x-show="month === {{ $index }}" @if ($index !== $start) x-cloak @endif>{{ $month['label'] }}</h2>
                @endforeach
            </div>
            <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" label="Next month" x-on:click="month = Math.min(last, month + 1)" x-bind:disabled="month === last" />
        </div>

        @foreach ($months as $index => $month)
            @php
                $isCurrent = $month['key'] === $currentKey;
                $listed = $isCurrent && $upcoming !== [] ? $upcoming : $month['entries'];
            @endphp
            <section x-show="month === {{ $index }}" @if ($index !== $start) x-cloak @endif aria-label="{{ $month['label'] }}">
                <div class="tala-calendar-panel__grid" aria-hidden="true">
                    @foreach (['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'] as $weekday)
                        <span class="tala-calendar-panel__weekday">{{ $weekday }}</span>
                    @endforeach
                    @foreach ($month['weeks'] as $week)
                        @foreach ($week['days'] as $day)
                            @php
                                $dayKinds = $day['in_month']
                                    ? collect($month['entries'])->filter(fn (array $entry): bool => $entry['starts_on'] <= $day['iso'] && $entry['ends_on'] >= $day['iso'])->pluck('kind')->unique()->take(3)
                                    : collect();
                            @endphp
                            <span @class(['tala-calendar-panel__day', 'is-today' => $day['in_month'] && $day['iso'] === $today])>
                                @if ($day['in_month'])
                                    <span>{{ $day['day'] }}</span>
                                    <span class="tala-calendar-panel__dots">
                                        @foreach ($dayKinds as $kind)
                                            <i class="calendar-kind--{{ $kind }}"></i>
                                        @endforeach
                                    </span>
                                @endif
                            </span>
                        @endforeach
                    @endforeach
                </div>

                <h3 class="tala-calendar-panel__heading">{{ $isCurrent && $upcoming !== [] ? 'Coming up' : 'Dates this month' }}</h3>
                @if ($listed === [])
                    <p class="tala-calendar-panel__none">No dates recorded for {{ $month['label'] }}.</p>
                @else
                    <ul class="tala-calendar-panel__list" role="list">
                        @foreach ($listed as $entry)
                            @php
                                $starts = \Carbon\CarbonImmutable::parse($entry['starts_on']);
                                $ends = \Carbon\CarbonImmutable::parse($entry['ends_on']);
                            @endphp
                            <li @class(['calendar-kind--'.$entry['kind'], 'is-ended' => $entry['status'] === 'Ended'])>
                                <span class="tala-calendar-panel__icon" aria-hidden="true"><x-filament::icon :icon="$kinds[$entry['kind']]['icon']" /></span>
                                <div>
                                    <p class="tala-calendar-panel__title">{{ $entry['label'] }}</p>
                                    <p class="tala-calendar-panel__date">
                                        <time datetime="{{ $entry['starts_on'] }}">{{ $starts->format('M j') }}</time>@if (! $starts->isSameDay($ends)) – <time datetime="{{ $entry['ends_on'] }}">{{ $ends->format('M j') }}</time>@endif
                                        @if ($entry['no_classes']) · No classes @endif
                                        @if ($entry['status'] === 'Ongoing') · {{ $starts->isSameDay($ends) ? 'Today' : 'Ongoing' }} @endif
                                        @if ($entry['cutoff_label']) · {{ $entry['cutoff_label'] }} @endif
                                        @if ($entry['term']) · {{ $entry['term'] }} @endif
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    @endif

    <a class="tala-calendar-panel__link" {{ \Filament\Support\generate_href_html($link['url'], shouldOpenInNewTab: (bool) $link['public']) }} @if ($link['public']) rel="noopener noreferrer" @endif>
        <span>{{ $link['label'] }}@if ($link['public'])<span class="fi-sr-only"> (opens in a new tab)</span>@endif</span>
        <x-filament::icon :icon="$link['public'] ? 'heroicon-m-arrow-top-right-on-square' : 'heroicon-m-chevron-right'" aria-hidden="true" />
    </a>
</div>
