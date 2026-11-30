@props(['presentation', 'sourceKey', 'showModeToggle' => true])
@php
    $dayShortLabels = [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];
    $groupedMeetings = collect($presentation['meetings'] ?? [])
        ->sort(static function (array $left, array $right): int {
            $dayCompare = ((int) ($left['day'] ?? 99)) <=> ((int) ($right['day'] ?? 99));
            if ($dayCompare !== 0) {
                return $dayCompare;
            }

            $startCompare = ((int) ($left['start'] ?? 9999)) <=> ((int) ($right['start'] ?? 9999));
            if ($startCompare !== 0) {
                return $startCompare;
            }

            return strcmp((string) ($left['courseCode'] ?? ''), (string) ($right['courseCode'] ?? ''));
        })
        ->values()
        ->groupBy(fn (array $meeting): string => (string) ($meeting['day'] ?? 'unknown'));

    $agendaDays = $groupedMeetings->map(function ($meetings, $dayKey) use ($dayShortLabels): array {
        $dayNum = is_numeric($dayKey) ? (int) $dayKey : null;
        $first = $meetings->first();
        $fullLabel = (string) ($first['dayLabel'] ?? 'Day unavailable');
        $shortLabel = $dayNum !== null && isset($dayShortLabels[$dayNum])
            ? $dayShortLabels[$dayNum]
            : \Illuminate\Support\Str::limit($fullLabel, 3, '');

        return [
            'key' => (string) $dayKey,
            'shortLabel' => $shortLabel,
            'fullLabel' => $fullLabel,
            'meetings' => $meetings->values(),
        ];
    })->values();
@endphp
<div
    x-data="{
        isDesktop: window.matchMedia('(min-width: 64rem)').matches,
        scheduleMode: window.matchMedia('(min-width: 64rem)').matches ? 'weekly' : 'list',
        selectedDay: 'all',
        init() {
            const mediaQuery = window.matchMedia('(min-width: 64rem)');
            const syncViewport = (event) => {
                this.isDesktop = event.matches;
                @if (! $showModeToggle)
                    this.scheduleMode = event.matches ? 'weekly' : 'list';
                @else
                    if (! event.matches) {
                        this.scheduleMode = 'list';
                    }
                @endif
            };
            if (typeof mediaQuery.addEventListener === 'function') {
                mediaQuery.addEventListener('change', syncViewport);
            } else if (typeof mediaQuery.addListener === 'function') {
                mediaQuery.addListener(syncViewport);
            }
        }
    }"
    class="enrollment-schedule" wire:key="learner-schedule-{{ $sourceKey }}"
>
    @if ($showModeToggle)
        <div class="enrollment-schedule-tools hidden lg:flex" x-show="isDesktop">
            <x-tala-navigation label="Schedule view" stretch>
                <x-filament::tabs.item
                    alpine-active="scheduleMode === 'weekly'"
                    icon="heroicon-o-calendar-days"
                    x-bind:aria-current="scheduleMode === 'weekly' ? 'true' : false"
                    x-on:click="scheduleMode = 'weekly'"
                >
                    Weekly
                </x-filament::tabs.item>
                <x-filament::tabs.item
                    alpine-active="scheduleMode === 'list'"
                    icon="heroicon-o-list-bullet"
                    x-bind:aria-current="scheduleMode === 'list' ? 'true' : false"
                    x-on:click="scheduleMode = 'list'"
                >
                    List
                </x-filament::tabs.item>
            </x-tala-navigation>
        </div>
        <p class="sr-only" role="status" x-text="scheduleMode === 'weekly' ? 'Showing weekly schedule' : 'Showing meeting list'"></p>
    @endif
    <div x-show="scheduleMode === 'weekly'" class="enrollment-schedule-week">
        <h3 class="sr-only">Weekly schedule</h3>
        <x-tala-timetable :presentation="$presentation" focused controlled embedded :show-window="false" />
    </div>
    <div x-cloak x-show="scheduleMode === 'list'" class="enrollment-agenda">
        @if ($agendaDays->isNotEmpty())
            <div class="student-schedule-day-chips" role="group" aria-label="Filter classes by day">
                <button
                    type="button"
                    class="student-schedule-day-chip"
                    x-bind:class="{ 'is-active': selectedDay === 'all' }"
                    x-bind:aria-pressed="selectedDay === 'all' ? 'true' : 'false'"
                    x-on:click="selectedDay = 'all'"
                >
                    All days
                </button>
                @foreach ($agendaDays as $agendaDay)
                    <button
                        type="button"
                        class="student-schedule-day-chip"
                        x-bind:class="{ 'is-active': selectedDay === '{{ $agendaDay['key'] }}' }"
                        x-bind:aria-pressed="selectedDay === '{{ $agendaDay['key'] }}' ? 'true' : 'false'"
                        x-on:click="selectedDay = '{{ $agendaDay['key'] }}'"
                    >
                        {{ $agendaDay['shortLabel'] }}
                    </button>
                @endforeach
            </div>
        @endif
        @foreach ($agendaDays as $agendaDay)
            @php
                $dayCount = $agendaDay['meetings']->count();
            @endphp
            <section class="enrollment-agenda-day" x-show="selectedDay === 'all' || selectedDay === '{{ $agendaDay['key'] }}'">
                <header class="enrollment-agenda-day__header">
                    <h3>{{ $agendaDay['fullLabel'] }}</h3>
                    <span class="enrollment-agenda-day__count">{{ $dayCount }} {{ \Illuminate\Support\Str::plural('class', $dayCount) }}</span>
                </header>
                <ul class="enrollment-agenda-list">
                    @foreach ($agendaDay['meetings'] as $meeting)
                        @php
                            $isOnline = strtolower((string) ($meeting['modality'] ?? '')) === 'online';
                            $modalityLabel = $isOnline ? 'Online' : 'Face-to-face';
                        @endphp
                        <li class="enrollment-agenda-row">
                            <div class="enrollment-agenda-row__time">
                                <span class="enrollment-agenda-time tabular-nums">{{ $meeting['time'] ?: 'Time unavailable' }}</span>
                                <span @class([
                                    'enrollment-agenda-modality',
                                    'enrollment-agenda-modality--mobile',
                                    'is-online' => $isOnline,
                                ])>{{ $modalityLabel }}</span>
                            </div>
                            <div class="enrollment-agenda-row__subject">
                                <h4>{{ $meeting['courseTitle'] ?: $meeting['courseCode'] }}</h4>
                                <p class="enrollment-agenda-row__code">
                                    <span>{{ $meeting['courseCode'] }}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>{{ $meeting['class'] }}</span>
                                    @if (($meeting['component'] ?? 'Meeting') !== 'Meeting')
                                        <span aria-hidden="true">·</span>
                                        <span>{{ $meeting['component'] }}</span>
                                    @endif
                                </p>
                                <p class="enrollment-agenda-row__meta">
                                    <span>{{ $meeting['room'] }}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>{{ $meeting['faculty'] }}</span>
                                </p>
                                @if (! $meeting['plottable'])
                                    <p class="enrollment-agenda-row__warning">Meeting time is unavailable or invalid. Contact the Registrar.</p>
                                @endif
                                @if ($meeting['offGrid'])
                                    <p class="enrollment-agenda-row__warning">Outside the published teaching window. Contact the Registrar.</p>
                                @endif
                            </div>
                            <div class="enrollment-agenda-row__end">
                                <span @class([
                                    'enrollment-agenda-modality',
                                    'is-online' => $isOnline,
                                ])>{{ $modalityLabel }}</span>
                                <span class="enrollment-agenda-row__room">{{ $meeting['room'] }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</div>
