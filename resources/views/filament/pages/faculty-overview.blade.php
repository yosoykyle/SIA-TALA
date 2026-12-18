<x-filament-panels::page>
    <div class="tala-faculty-workflow tala-faculty-overview-layout">
        @if (! $term)
            <x-servitech-empty-state
                illustrated
                heading="No active term yet"
                description="Your teaching overview, weekly schedule, and classes appear here once the Registrar activates a term."
            >
                @foreach ($noTermAttention as $attention)
                    <x-filament::button
                        tag="a"
                        color="gray"
                        size="sm"
                        icon="heroicon-m-arrow-right"
                        icon-position="after"
                        :href="$attention['href']"
                    >
                        {{ $attention['label'] }} ({{ $attention['count'] }})
                    </x-filament::button>
                @endforeach
            </x-servitech-empty-state>
        @else
            <x-record-scope-bar class="tala-faculty-term-card"
                label="Current term"
                icon="heroicon-o-calendar-days"
                :scope-title="$scopeTitle"
                :scope-meta="$scopeMeta"
            />

            @include('filament.pages.partials.faculty-schedule-alerts')

            @if ($actionItems !== [])
                <section class="tala-task-surface overflow-hidden" aria-labelledby="faculty-needs-action-heading">
                    <header class="px-4 py-3 border-b border-[var(--tala-edge)] flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <div>
                            <h2 id="faculty-needs-action-heading" class="tala-overview-card-heading">
                                <x-filament::icon icon="heroicon-o-bell-alert" aria-hidden="true" />
                                <span>Needs your action</span>
                                <x-filament::badge color="gray" class="tabular-nums">{{ count($actionItems) }}</x-filament::badge>
                            </h2>
                        </div>
                    </header>
                    <ul class="list-none m-0 p-0 divide-y divide-[var(--tala-edge)]">
                        @foreach ($actionItems as $item)
                            <li class="px-4 py-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                <div class="flex-1 basis-96 min-w-0 grid gap-1">
                                    <div>
                                        <x-filament::badge :color="$item['severity']">{{ $item['badge'] }}</x-filament::badge>
                                    </div>
                                    <h3 class="text-base font-semibold text-[var(--tala-text)]">{{ $item['title'] }}</h3>
                                    <p class="text-sm text-[var(--tala-muted)]">{{ $item['summary'] }}</p>
                                </div>
                                <div class="flex flex-wrap gap-2 items-center">
                                    <x-filament::button
                                        tag="a"
                                        :color="$item['action_color']"
                                        size="sm"
                                        icon="heroicon-m-arrow-right"
                                        icon-position="after"
                                        :href="$item['action_url']"
                                    >
                                        {{ $item['action_label'] }}
                                    </x-filament::button>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($isGradingPhase)
                @include('filament.pages.partials.faculty-overview-actions')
            @endif

            <section class="tala-task-surface tala-faculty-overview-calendar overflow-hidden" aria-labelledby="faculty-overview-schedule-heading">
                <header class="px-4 py-3 border-b border-[var(--tala-edge)] flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <div class="min-w-0">
                        <h2 id="faculty-overview-schedule-heading" class="tala-overview-card-heading">
                            <x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" />
                            <span>Weekly schedule</span>
                        </h2>
                        @if (($scheduleSummary['totalClassCount'] ?? 0) > 0)
                            <p class="tala-overview-card-subtitle tabular-nums">
                                {{ $scheduleSummary['totalClassCount'] }} {{ \Illuminate\Support\Str::plural('class', $scheduleSummary['totalClassCount']) }}
                                @if ($scheduleSummary['meetingCount'] > 0)
                                    · {{ $scheduleSummary['meetingCount'] }} weekly {{ \Illuminate\Support\Str::plural('meeting', $scheduleSummary['meetingCount']) }}
                                @endif
                                @if ($scheduleSummary['externallyArrangedCount'] > 0)
                                    · {{ $scheduleSummary['externallyArrangedCount'] }} externally arranged
                                @endif
                            </p>
                        @endif
                        @if (($scheduleSummary['examPeriodLabel'] ?? null) !== null)
                            <p class="tala-overview-card-subtitle tabular-nums">Exam period: {{ $scheduleSummary['examPeriodLabel'] }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::button
                            tag="a"
                            :href="$scheduleSummary['academicCalendarUrl']"
                            color="gray"
                            size="sm"
                            icon="heroicon-o-calendar"
                        >
                            Academic calendar
                        </x-filament::button>
                        <x-filament::button
                            tag="a"
                            :href="$scheduleSummary['url']"
                            color="gray"
                            size="sm"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Open full schedule
                        </x-filament::button>
                    </div>
                </header>

                @if ($schedulePresentation !== null)
                    <div class="p-3 sm:p-4">
                        <x-tala-timetable
                            :presentation="$schedulePresentation"
                            focused
                            controlled
                            embedded
                            hide-faculty
                            :show-window="false"
                        />
                    </div>
                @elseif ($externallyArrangedClasses === [])
                    <div class="p-4">
                        <x-servitech-empty-state
                            icon="heroicon-o-calendar-days"
                            :heading="($isTimetablePublished ?? false) ? 'No classes for you this term' : 'Schedule not published yet'"
                            :description="($isTimetablePublished ?? false)
                                ? 'The official timetable is published and has no classes assigned to you. If that is unexpected, contact the Registrar.'
                                : 'Your weekly teaching timetable appears here once the Registrar publishes the official schedule for this term.'"
                        />
                    </div>
                @endif

                @if ($externallyArrangedClasses !== [])
                    <div @class(['px-4 py-3 space-y-2.5', 'border-t border-[var(--tala-edge)]' => $schedulePresentation !== null])>
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 class="text-sm font-semibold text-[var(--tala-text)]">Externally arranged classes</h3>
                            <x-filament::badge color="gray" size="sm" class="tabular-nums">
                                {{ count($externallyArrangedClasses) }} externally arranged {{ \Illuminate\Support\Str::plural('class', count($externallyArrangedClasses)) }}
                            </x-filament::badge>
                        </div>
                        <ul class="list-none m-0 p-0 divide-y divide-[var(--tala-edge)]">
                            @foreach ($externallyArrangedClasses as $external)
                                <li class="py-2 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 text-sm">
                                    <div class="min-w-0">
                                        <span class="font-medium text-[var(--tala-text)]">{{ $external['course_title'] }}</span>
                                        <span class="text-xs text-[var(--tala-muted)]"> · {{ $external['course_code'] }} · {{ $external['section_code'] }}</span>
                                    </div>
                                    <span class="text-xs text-[var(--tala-muted)]">{{ $external['role'] }} · No fixed weekly room</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            @unless ($isGradingPhase)
                @include('filament.pages.partials.faculty-overview-actions')
            @endunless
        @endif
    </div>
</x-filament-panels::page>
