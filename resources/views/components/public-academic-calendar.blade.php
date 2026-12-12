@props(['term', 'active' => true])

@php
    $kinds = \App\Support\CalendarEntryKinds::all();
    $today = now(config('app.display_timezone', 'Asia/Manila'))->toDateString();
    $entries = collect([...$term['past'], ...$term['upcoming']])->sortBy([['starts_on', 'asc'], ['ends_on', 'asc']])->values()->all();
    $months = app(\App\Support\CalendarMonthGrid::class)->months($entries);
    $next = collect($term['upcoming'])->first(fn (array $entry): bool => $entry['starts_on'] >= $today) ?? ($term['upcoming'][0] ?? null);
    $following = collect($term['upcoming'])->filter(fn (array $entry): bool => $next && $entry['starts_on'] > $next['starts_on'])->take(3);
    $monthKeys = array_column($months, 'key');
    $openKey = in_array(substr($today, 0, 7), $monthKeys, true)
        ? substr($today, 0, 7)
        : ($next ? substr($next['starts_on'], 0, 7) : end($monthKeys));
    $openMonth = collect($months)->firstWhere('key', $openKey) ?? ($months[0] ?? null);
    $usedKinds = array_intersect_key($kinds, array_flip(array_column($entries, 'kind')));
    $nextStarts = $next ? \Carbon\CarbonImmutable::parse($next['starts_on']) : null;
    $daysAway = $next ? (int) \Carbon\CarbonImmutable::parse($today)->diffInDays($nextStarts, false) : null;
    $calendarPayload = [
        'today' => $today,
        'openKey' => $openKey !== false ? $openKey : null,
        'months' => array_map(static function (array $month): array {
            return [
                'key' => $month['key'],
                'label' => $month['label'],
                'weeks' => array_map(static fn (array $week): array => [
                    'lanes' => $week['lanes'],
                    'days' => array_map(static fn (array $day): array => [
                        'iso' => $day['iso'],
                        'day' => $day['day'],
                        'in_month' => $day['in_month'],
                    ], $week['days']),
                    'bars' => array_map(static fn (array $bar): array => [
                        'label' => $bar['entry']['label'],
                        'kind' => $bar['entry']['kind'],
                        'column' => $bar['column'],
                        'span' => $bar['span'],
                        'lane' => $bar['lane'],
                        'starts' => $bar['starts'],
                        'ends' => $bar['ends'],
                    ], $week['bars']),
                ], $month['weeks']),
                'entries' => array_map(static function (array $entry): array {
                    $starts = \Carbon\CarbonImmutable::parse($entry['starts_on']);
                    $ends = \Carbon\CarbonImmutable::parse($entry['ends_on']);

                    return [
                        'label' => $entry['label'],
                        'kind' => $entry['kind'],
                        'starts_on' => $entry['starts_on'],
                        'ends_on' => $entry['ends_on'],
                        'starts_label' => $starts->format('M j'),
                        'ends_label' => $ends->format('M j'),
                        'same_day' => $starts->isSameDay($ends),
                        'status' => $entry['status'],
                        'no_classes' => (bool) $entry['no_classes'],
                        'cutoff_label' => $entry['cutoff_label'],
                    ];
                }, $month['entries']),
            ];
        }, $months),
    ];
@endphp

<article class="bento-card calendar-term" aria-labelledby="calendar-term-{{ $term['id'] }}" data-calendar data-spotlight data-reveal>
    <div class="calendar-board">
        <header class="calendar-board__head">
            <h3 class="bento-card__title" id="calendar-term-{{ $term['id'] }}">{{ $term['title'] }}</h3>
            <div class="calendar-nav" data-calendar-nav hidden>
                <button class="btn btn-secondary-custom btn-icon-action" type="button" data-calendar-step="-1" aria-label="Previous month">
                    <x-filament::icon icon="heroicon-m-chevron-left" class="tala-public-icon" aria-hidden="true" />
                </button>
                <p class="calendar-nav__label" data-calendar-label aria-live="polite"></p>
                <button class="btn btn-secondary-custom btn-icon-action" type="button" data-calendar-step="1" aria-label="Next month">
                    <x-filament::icon icon="heroicon-m-chevron-right" class="tala-public-icon" aria-hidden="true" />
                </button>
            </div>
        </header>

        <script type="application/json" data-calendar-data>{!! json_encode($calendarPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

        <div class="calendar-stage" data-calendar-stage>
            @if ($active && $openMonth !== null)
                <section class="calendar-month" data-calendar-month data-month-key="{{ $openMonth['key'] }}" data-label="{{ $openMonth['label'] }}" data-open aria-label="{{ $openMonth['label'] }}">
                    <div class="calendar-month__grid">
                        <h4 class="calendar-month__title">{{ $openMonth['label'] }}</h4>
                        <div aria-hidden="true">
                            <div class="calendar-weekdays">
                                @foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $weekday)
                                    <span>{{ $weekday }}</span>
                                @endforeach
                            </div>
                            @foreach ($openMonth['weeks'] as $week)
                                <div class="calendar-week" style="--lanes: {{ $week['lanes'] }}">
                                    @foreach ($week['days'] as $index => $day)
                                        <div @class(['calendar-day', 'calendar-day--outside' => ! $day['in_month'], 'calendar-day--today' => $day['in_month'] && $day['iso'] === $today]) style="grid-column: {{ $index + 1 }}">
                                            @if ($day['in_month'])
                                                <span class="calendar-day__number">{{ $day['day'] }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    @foreach ($week['bars'] as $bar)
                                        <div @class(['calendar-bar', 'calendar-kind--'.$bar['entry']['kind'], 'calendar-bar--starts' => $bar['starts'], 'calendar-bar--ends' => $bar['ends']]) style="grid-column: {{ $bar['column'] }} / span {{ $bar['span'] }}; grid-row: {{ $bar['lane'] + 1 }}">
                                            <span>{{ $bar['entry']['label'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="calendar-agenda">
                        <h4 class="calendar-agenda__title">This month</h4>
                        @if ($openMonth['entries'] === [])
                            <p class="calendar-agenda__none">No dates recorded for {{ $openMonth['label'] }}.</p>
                        @else
                            <ol class="calendar-list" role="list">
                                @foreach ($openMonth['entries'] as $entry)
                                    <x-public-calendar-entry :entry="$entry" :icon="$kinds[$entry['kind']]['icon']" />
                                @endforeach
                            </ol>
                        @endif
                    </div>
                </section>
            @endif
        </div>

        <ul class="calendar-legend" role="list" aria-label="Calendar key">
            @foreach ($usedKinds as $kind => ['label' => $label, 'icon' => $icon])
                <li class="calendar-kind--{{ $kind }}">
                    <x-filament::icon :icon="$icon" class="tala-public-icon" aria-hidden="true" />
                    <span>{{ $label }}</span>
                </li>
            @endforeach
        </ul>
    </div>

    <aside class="calendar-next" aria-label="Next dates">
        @if ($next)
            <div class="calendar-next__main">
            <x-public-date-leaf :date="$nextStarts" />
            <div class="calendar-next__copy">
                <p class="calendar-next__when">
                    @if ($daysAway < 0)
                        Happening now
                    @elseif ($daysAway === 0)
                        Today
                    @elseif ($daysAway === 1)
                        Tomorrow
                    @else
                        In {{ $daysAway }} days
                    @endif
                </p>
                <p class="calendar-next__title">{{ $next['label'] }}</p>
                <p class="calendar-next__date"><time datetime="{{ $next['starts_on'] }}">{{ $nextStarts->format('F j, Y') }}</time></p>
                @if ($next['no_classes'])
                    <span class="status-pill calendar-next__pill calendar-kind--no-class">No classes</span>
                @endif
            </div>
            </div>
            @if ($following->isNotEmpty())
                <ol class="calendar-following" role="list" aria-label="Coming up">
                    @foreach ($following as $entry)
                        @php($date = \Carbon\CarbonImmutable::parse($entry['starts_on']))
                        <li class="calendar-kind--{{ $entry['kind'] }}">
                            <time class="calendar-chip" datetime="{{ $entry['starts_on'] }}">
                                <span>{{ $date->format('M') }}</span>
                                <strong>{{ $date->format('j') }}</strong>
                            </time>
                            <div class="calendar-following__copy">
                                <p class="calendar-following__title">{{ $entry['label'] }}</p>
                                <p class="calendar-following__kind">{{ $kinds[$entry['kind']]['label'] }}</p>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        @else
            <x-servitech-empty-state
                heading-tag="h4"
                icon="heroicon-o-calendar-days"
                heading="No upcoming dates"
                description="All recorded dates for this term have passed."
            />
        @endif
    </aside>
</article>
