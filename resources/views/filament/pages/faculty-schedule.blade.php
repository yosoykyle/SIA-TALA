<x-filament-panels::page>
    <div class="tala-faculty-workflow">
        @if (! $term)
            <x-servitech-empty-state
                illustrated
                heading="No active term yet"
                description="Your official teaching schedule appears here once the Registrar activates a term."
            />
        @else
            <x-record-scope-bar class="tala-faculty-term-card"
                label="Current term"
                icon="heroicon-o-calendar-days"
                :scope-title="$scopeTitle"
                :scope-meta="$scopeMeta"
            />

            @include('filament.pages.partials.faculty-schedule-alerts')

            @if (($activeSubstitutions ?? []) !== [])
                <x-tala-access-alert variant="warning" title="Temporary substitute coverage">
                    <p class="text-sm">
                        {{ count($activeSubstitutions) === 1 ? '1 active or upcoming temporary substitution involves your schedule.' : count($activeSubstitutions).' active or upcoming temporary substitutions involve your schedule.' }}
                    </p>
                    <ul class="tala-faculty-affected-list mt-1">
                        @foreach ($activeSubstitutions as $sub)
                            <li class="tala-faculty-affected-row">
                                <div class="tala-faculty-affected-row__main">
                                    <x-filament::badge :color="$sub['badge_color']" size="sm">
                                        {{ $sub['badge_label'] }}
                                    </x-filament::badge>
                                    <strong>{{ $sub['course_section'] }}</strong>
                                    <span class="tabular-nums">{{ $sub['date_range'] }}</span>
                                </div>
                                <span class="tala-faculty-affected-row__detail">{{ $sub['detail_line'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-tala-access-alert>
            @endif

            @if ($affectedMeetings !== [])
                <x-tala-access-alert variant="warning" title="Affected by recent change">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <p class="text-sm">
                            {{ count($affectedMeetings) === 1 ? '1 of your classes is affected by a recent change.' : count($affectedMeetings).' of your classes are affected by recent changes.' }}
                            @if ($hasLateAvailabilityImpact)
                                Current classes stay as scheduled until the Registrar publishes an update.
                            @endif
                        </p>
                        @if ($hasLateAvailabilityImpact)
                            <x-filament::button tag="a" color="gray" size="sm" :href="\App\Filament\Pages\MyAvailability::getUrl()">
                                View availability
                            </x-filament::button>
                        @endif
                    </div>
                    <ul class="tala-faculty-affected-list mt-1">
                        @foreach ($affectedMeetings as $affected)
                            <li class="tala-faculty-affected-row">
                                <div class="tala-faculty-affected-row__main">
                                    <x-filament::badge :color="$affected['badge_color']" size="sm">
                                        {{ $affected['badge_label'] }}
                                    </x-filament::badge>
                                    <strong>{{ $affected['course_section'] }}</strong>
                                    <span class="tabular-nums">{{ $affected['schedule_line'] }}</span>
                                </div>
                                <span class="tala-faculty-affected-row__detail">{{ $affected['detail_line'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-tala-access-alert>
            @endif

            @if ($assignmentCount === 0 && ($externallyArrangedClasses ?? []) === [])
                <x-servitech-empty-state
                    illustrated
                    :heading="($isTermPublished ?? false) ? 'No classes for you this term' : 'Your schedule is not published yet'"
                    :description="($isTermPublished ?? false)
                        ? 'The official timetable is published and has no classes assigned to you. If that is unexpected, contact the Registrar.'
                        : 'Your classes appear here when the Registrar publishes the timetable for this term.'"
                >
                    <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\MyAvailability::getUrl()">
                        My availability
                    </x-filament::button>
                    <x-filament::button tag="a" color="gray" :href="$academicCalendarUrl">
                        Academic calendar
                    </x-filament::button>
                </x-servitech-empty-state>
            @else
                {{-- #110: raised exam period strip with clear primary metadata and native action button. --}}
                <section class="tala-task-surface tala-faculty-exam-card" aria-label="Exam period">
                    <div class="tala-faculty-exam-card__main">
                        <span class="tala-faculty-exam-card__icon-wrap" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-calendar" class="size-5" />
                        </span>
                        <div class="tala-faculty-exam-card__copy">
                            <div class="tala-faculty-exam-card__headline">
                                <span class="tala-faculty-exam-card__label">Exam period</span>
                                <strong class="tala-faculty-exam-card__dates tabular-nums">
                                    @if ($examinationPeriod)
                                        {{ $examinationPeriod->opens_on->format('M j') }}–{{ $examinationPeriod->closes_on->format('M j, Y') }}
                                    @else
                                        Dates not configured
                                    @endif
                                </strong>
                            </div>
                            <p class="tala-faculty-exam-card__caption">
                                @if ($examinationPeriod)
                                    Arrange exam times directly with your classes.
                                @else
                                    Contact the Registrar for approved dates.
                                @endif
                            </p>
                        </div>
                    </div>
                    <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-calendar-days" :href="$academicCalendarUrl">
                        Academic calendar
                    </x-filament::button>
                </section>

                @if ($assignmentCount > 0)
                    <section class="tala-task-surface tala-schedule-surface tala-schedule-work {{ $scheduleView === 'week' ? 'tala-schedule-week' : 'tala-schedule-list' }}" aria-label="Official teaching schedule">
                        {{ $this->table }}
                    </section>
                @endif

                @if (($externallyArrangedClasses ?? []) !== [])
                    <section class="tala-task-surface overflow-hidden" aria-labelledby="faculty-externally-arranged-heading">
                        <header class="px-4 py-3 border-b border-[var(--tala-edge)] flex flex-wrap items-baseline justify-between gap-2">
                            <div>
                                <h2 id="faculty-externally-arranged-heading" class="text-base font-semibold text-[var(--tala-text)]">Externally arranged classes</h2>
                                <p class="text-sm text-[var(--tala-muted)]">
                                    Practicum, OJT, or externally arranged subjects assigned to you in this term with no fixed weekly classroom slot.
                                </p>
                            </div>
                            <x-filament::badge color="gray" size="sm" class="tabular-nums">
                                {{ count($externallyArrangedClasses) }} {{ count($externallyArrangedClasses) === 1 ? 'class' : 'classes' }}
                            </x-filament::badge>
                        </header>

                        <x-data-table label="Externally arranged classes" class="tala-faculty-external-table-wrap" records>
                            <thead>
                                <tr>
                                    <th scope="col">Subject</th>
                                    <th scope="col">Class</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Units</th>
                                    <th scope="col">Students</th>
                                    <th scope="col">Arrangement</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($externallyArrangedClasses as $item)
                                    <tr wire:key="faculty-external-class-{{ $loop->index }}">
                                        <th scope="row" class="font-medium">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Subject</span>
                                            <div>{{ $item['course_title'] }}</div>
                                            <div class="text-xs text-[var(--tala-muted)]">{{ $item['course_code'] }}</div>
                                        </th>
                                        <td role="cell">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Class</span>
                                            {{ $item['section_code'] }}
                                        </td>
                                        <td role="cell">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Role</span>
                                            {{ $item['role'] }}
                                        </td>
                                        <td role="cell" class="tabular-nums">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Units</span>
                                            {{ $item['units'] }}
                                        </td>
                                        <td role="cell" class="tabular-nums">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Students</span>
                                            {{ $item['enrolled_count'] }}
                                        </td>
                                        <td role="cell">
                                            <span class="tala-data-table-mobile-label" aria-hidden="true">Arrangement</span>
                                            {{ $item['note'] }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </x-data-table>
                    </section>
                @endif
            @endif
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
