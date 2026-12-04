<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
    @endassets

    <x-tala-term-context-strip
        :options="$terms->mapWithKeys(fn ($option) => [$option->id => $option->switcherLabel()])->all()"
        :selected-term-id="$termId" label="Academic Year and Term"
        :starts-on="$calendar?->administrative_starts_on" :ends-on="$calendar?->administrative_ends_on"
    >
        @if ($term)
            <x-filament::badge :color="$term->stateColor()" size="sm">
                {{ $term->state === \App\Models\Term::StateActive && $timetable ? 'Published' : (\App\Models\Term::stateOptions()[$term->state] ?? $term->state) }}
            </x-filament::badge>
        @endif
    </x-tala-term-context-strip>

    @if ($termId === null)
        <section class="oversight-welcome" aria-labelledby="oversight-welcome-title">
            <div class="oversight-welcome-main">
                <h2 id="oversight-welcome-title">Choose an academic term</h2>
                <p>{{ $terms->isEmpty() ? 'No academic terms are recorded. The Registrar records term setup.' : 'Select an academic year and term to view its calendar, enrollment and class rosters.' }}</p>
            </div>
            <div class="oversight-welcome-records">
                <h3>Institution-wide records</h3>
                <nav aria-label="Institution-wide academic records">
                    @if (\App\Filament\Pages\CatalogCurriculaWorkbench::canAccess())
                        <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Pages\CatalogCurriculaWorkbench::getUrl()">Programs &amp; Curricula</x-filament::button>
                    @endif
                    @foreach (collect($this->approvalAreas())->whereIn('title', ['Grades & Progress', 'Lifecycle & Completion']) as $area)
                        <x-filament::button tag="a" color="gray" outlined :href="$area['url']">{{ $area['action'] }}</x-filament::button>
                    @endforeach
                    @if (\App\Filament\Resources\StudentProfiles\StudentProfileResource::canAccess())
                        <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Resources\StudentProfiles\StudentProfileResource::getUrl('index', ['viewTab' => 'academic-progress'])">Student academic records</x-filament::button>
                    @endif
                </nav>
            </div>
        </section>
    @else
        <div class="oversight-board">
            <section class="oversight-panel oversight-attention tala-task-surface" aria-labelledby="oversight-attention-title">
                <header class="oversight-panel-heading">
                    <h2 id="oversight-attention-title"><x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" /> Needs attention</h2>
                    <x-filament::badge :color="$attention ? 'warning' : 'gray'">{{ count($attention) }} {{ str('finding')->plural(count($attention)) }}</x-filament::badge>
                </header>
                @if ($attention)
                    <ul class="oversight-findings">
                        @foreach ($attention as $finding)
                            <li class="oversight-finding">
                                <div>
                                    <h3>{{ $finding['title'] }}</h3>
                                    <p>{{ $finding['detail'] }}</p>
                                    @if ($finding['scope'] === 'Institution-wide')
                                        <small>{{ $finding['scope'] }}</small>
                                    @endif
                                </div>
                                <div>
                                    <strong>{{ $finding['owner'] }}</strong>
                                    <p>{{ $finding['next_step'] }}</p>
                                </div>
                                <x-filament::button tag="a" color="gray" outlined size="sm" :href="$finding['url']" icon="heroicon-m-arrow-right" icon-position="after" :aria-label="$finding['action'].' — '.$finding['title']">{{ $finding['action'] }}</x-filament::button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="oversight-panel-body oversight-muted">No findings recorded for this term or for institution-wide curricula.</p>
                @endif
            </section>

            <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-calendar-title">
                <header class="oversight-panel-heading">
                    <h2 id="oversight-calendar-title">Term calendar</h2>
                    <x-filament::badge :color="$calendarTimeline['enrollment_status'] === 'Enrollment period open' ? 'success' : 'gray'">{{ $calendarTimeline['enrollment_status'] }}</x-filament::badge>
                </header>
                <div class="oversight-panel-body oversight-calendar-body">
                    @if ($calendarTimeline['months'])
                        <div class="oversight-timeline">
                            <div class="oversight-timeline-grid" aria-hidden="true">
                                @foreach ($calendarTimeline['months'] as $month)
                                    <span class="oversight-month" style="inset-inline-start:{{ $month['left_percent'] }}%"><span>{{ $month['short_label'] }}</span></span>
                                @endforeach
                                @if ($calendarTimeline['today_percent'] !== null)
                                    <span class="oversight-today" style="inset-inline-start:{{ $calendarTimeline['today_percent'] }}%"></span>
                                @endif
                            </div>
                            <dl>
                                @foreach ($calendarTimeline['rows'] as $range)
                                    <div @class(['oversight-timeline-row', 'oversight-timeline-row--teaching' => $range['key'] === 'teaching'])>
                                        <dt>{{ $range['key'] === 'teaching' ? 'Teaching period' : $range['label'] }}</dt>
                                        <dd>
                                            <span class="oversight-date-label">
                                                @if ($range['available'])
                                                    <time datetime="{{ $range['opens_on']->toDateString() }}">{{ $range['opens_on']->format('j M Y') }}</time> – <time datetime="{{ $range['closes_on']->toDateString() }}">{{ $range['closes_on']->format('j M Y') }}</time>
                                                @else
                                                    Dates unavailable
                                                @endif
                                            </span>
                                            <span class="oversight-date-track" aria-hidden="true">
                                                @if ($range['available'])
                                                    <span class="oversight-date-bar oversight-date-bar-{{ $range['key'] }}" style="inset-inline-start:{{ $range['left_percent'] }}%;inline-size:{{ $range['width_percent'] }}%"></span>
                                                @endif
                                            </span>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                        @if ($calendarTimeline['today_percent'] !== null)
                            <p class="oversight-timeline-reference"><span aria-hidden="true"></span> Today <time datetime="{{ $checkedAt->toDateString() }}">{{ $checkedAt->format('j M') }}</time></p>
                        @endif
                    @else
                        <p class="oversight-muted">Calendar dates unavailable. The Registrar records the approved calendar for this term.</p>
                    @endif
                    @if (filled($examination['authority_reference']) || $examination['status'] === 'Available')
                        <p class="oversight-calendar-authority">
                            @if (filled($examination['authority_reference']))
                                Exam period approval: {{ $examination['authority_reference'] }}.
                            @endif
                            @if ($examination['status'] === 'Available')
                                {{ $examination['message'] }}
                            @endif
                        </p>
                    @endif
                </div>
                <nav class="tala-stage-bar oversight-panel-actions" aria-label="Term Planning">
                    <ol class="tala-stage-bar__list">
                        @foreach ($termLinks as $link)
                            <li class="tala-stage-bar__item">
                                <x-tala-term-stage-link
                                    :number="$loop->iteration" :label="$link['label']" :href="$link['url']"
                                    :summary="$link['status']"
                                >
                                    <x-filament::icon icon="heroicon-m-arrow-right" :size="\Filament\Support\Enums\IconSize::Small" aria-hidden="true" />
                                </x-tala-term-stage-link>
                            </li>
                        @endforeach
                    </ol>
                </nav>
            </section>

            <div class="oversight-columns">
                <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-enrollment-title">
                    <header class="oversight-panel-heading">
                        <h2 id="oversight-enrollment-title">Enrollment</h2>
                        <x-filament::badge color="gray">Selected term</x-filament::badge>
                    </header>
                    <div class="oversight-panel-body oversight-figure-body">
                        @if ($enrollmentSummary['total'] > 0)
                            @php
                                $enrollmentStates = ['official' => 'Official', 'in_progress' => 'In progress', 'closed' => 'Closed / not enrolled'];
                                if ($enrollmentSummary['unknown'] > 0) {
                                    $enrollmentStates['unknown'] = 'Unclassified';
                                }
                                $ringStops = [];
                                $share = 0;
                                foreach ($enrollmentStates as $state => $label) {
                                    $nextShare = $share + 100 * $enrollmentSummary[$state] / $enrollmentSummary['total'];
                                    $ringStops[] = "var(--oversight-enrollment-{$state}) {$share}% {$nextShare}%";
                                    $share = $nextShare;
                                }
                                $officialShare = round(100 * $enrollmentSummary['official'] / $enrollmentSummary['total']);
                            @endphp
                            <div class="oversight-enrollment-figure">
                                <div class="oversight-enrollment-ring" style="--oversight-ring:conic-gradient({{ implode(', ', $ringStops) }})">
                                    <p><strong>{{ $officialShare }}%</strong> official</p>
                                </div>
                                <div>
                                    <p class="oversight-figure"><strong>{{ number_format($enrollmentSummary['total']) }}</strong> {{ str('enrollment case')->plural($enrollmentSummary['total']) }}</p>
                                    <dl class="oversight-legend">
                                        @foreach ($enrollmentStates as $state => $label)
                                            <div><dt><span aria-hidden="true" style="--oversight-swatch:var(--oversight-enrollment-{{ $state }})"></span>{{ $label }}</dt><dd>{{ number_format($enrollmentSummary[$state]) }}</dd></div>
                                        @endforeach
                                    </dl>
                                </div>
                            </div>
                        @else
                            <p class="oversight-muted">No enrollment cases are recorded for this term.</p>
                        @endif
                    </div>
                    <footer class="oversight-panel-actions">
                        <x-filament::button tag="a" color="gray" outlined size="sm" :href="$enrollmentSummary['url']" icon="heroicon-m-arrow-right" icon-position="after">View enrollment cases</x-filament::button>
                    </footer>
                </section>

                <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-grades-title">
                    <header class="oversight-panel-heading">
                        <h2 id="oversight-grades-title">Grades &amp; Progress</h2>
                        <x-filament::badge color="gray">Selected term</x-filament::badge>
                    </header>
                    <div class="oversight-panel-body oversight-figure-body">
                        @if ($gradeSummary['total'] > 0)
                            @php
                                $gradeStates = ['released' => 'Released', 'submitted' => 'Submitted', 'returned' => 'Returned', 'overdue' => 'Overdue', 'draft' => 'Draft'];
                                if ($gradeSummary['unknown'] > 0) {
                                    $gradeStates['unknown'] = 'Unclassified';
                                }
                                $maxStateCount = max(array_intersect_key($gradeSummary, $gradeStates));
                                $releaseShare = round(100 * $gradeSummary['released'] / $gradeSummary['total']);
                            @endphp
                            <p class="oversight-figure"><strong>{{ $releaseShare }}%</strong> released · {{ number_format($gradeSummary['total']) }} {{ str('class roster')->plural($gradeSummary['total']) }}</p>
                            <dl class="oversight-grade-figure" style="--oversight-series-count:{{ count($gradeStates) }}">
                                @foreach ($gradeStates as $state => $label)
                                    <div>
                                        <dt>{{ $label }}</dt>
                                        <dd>
                                            <strong>{{ number_format($gradeSummary[$state]) }}</strong>
                                            <span aria-hidden="true" style="--oversight-height:{{ $gradeSummary[$state] / $maxStateCount }};--oversight-swatch:var(--oversight-grade-{{ $state }})"></span>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        @else
                            <p class="oversight-muted">No class rosters are recorded for this term.</p>
                        @endif
                    </div>
                    <footer class="oversight-panel-actions">
                        <x-filament::button tag="a" color="gray" outlined size="sm" :href="$gradeSummary['url']" icon="heroicon-m-arrow-right" icon-position="after">View class rosters</x-filament::button>
                    </footer>
                </section>
            </div>

            <div class="oversight-columns">
                <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-intake-title">
                    <header class="oversight-panel-heading">
                        <h2 id="oversight-intake-title">Admission Cycle readiness</h2>
                        <x-filament::badge :color="$admissionCycleReadiness['blocked_count'] > 0 ? 'warning' : ($admissionCycleReadiness['open_count'] > 0 ? 'success' : 'gray')">
                            @if ($admissionCycleReadiness['blocked_count'] > 0)
                                {{ $admissionCycleReadiness['blocked_count'] }} blocked
                            @elseif ($admissionCycleReadiness['open_count'] > 0)
                                {{ $admissionCycleReadiness['open_count'] }} open
                            @elseif (count($admissionCycleReadiness['cycles']) > 0)
                                {{ count($admissionCycleReadiness['cycles']) }} {{ str('cycle')->plural(count($admissionCycleReadiness['cycles'])) }}
                            @else
                                None for term
                            @endif
                        </x-filament::badge>
                    </header>
                    <div class="oversight-panel-body oversight-figure-body">
                        @if ($admissionCycleReadiness['cycles'] !== [])
                            <dl class="oversight-legend">
                                @foreach ($admissionCycleReadiness['cycles'] as $cycle)
                                    <div>
                                        <dt>{{ $cycle['code'] }} · {{ $cycle['label'] }}</dt>
                                        <dd>
                                            {{ $cycle['status_label'] }}
                                            @if ($cycle['programs_count'] > 0)
                                                · {{ $cycle['programs_count'] }} {{ str('program')->plural($cycle['programs_count']) }}
                                            @endif
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        @elseif ($admissionCycleReadiness['upcoming_count'] > 0)
                            <p class="oversight-muted">No admission cycles target this term. {{ $admissionCycleReadiness['upcoming_count'] }} upcoming {{ str('cycle')->plural($admissionCycleReadiness['upcoming_count']) }} configured for other open terms.</p>
                        @else
                            <p class="oversight-muted">No admission cycles are configured for this term.</p>
                        @endif
                    </div>
                </section>

                <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-fee-plan-title">
                    <header class="oversight-panel-heading">
                        <h2 id="oversight-fee-plan-title">Accounting Fee Plan readiness</h2>
                        @if (! $feePlanReadiness['applicable'])
                            <x-filament::badge color="gray">Not required</x-filament::badge>
                        @elseif ($feePlanReadiness['missing_count'] > 0)
                            <x-filament::badge color="warning">{{ $feePlanReadiness['missing_count'] }} missing</x-filament::badge>
                        @else
                            <x-filament::badge color="success">Ready</x-filament::badge>
                        @endif
                    </header>
                    <div class="oversight-panel-body oversight-figure-body">
                        @if (! $feePlanReadiness['applicable'])
                            <p class="oversight-muted">Special terms do not require a separate published program Fee Plan.</p>
                        @elseif ($feePlanReadiness['missing_count'] > 0)
                            <p class="oversight-figure"><strong>{{ $feePlanReadiness['missing_count'] }}</strong> {{ str('program')->plural($feePlanReadiness['missing_count']) }} missing a published Fee Plan</p>
                            <p class="oversight-muted">{{ collect($feePlanReadiness['missing_programs'])->map(fn (array $p): string => $p['code'].' ('.$p['name'].')')->implode(', ') }}</p>
                        @else
                            <p class="oversight-muted">All offered programs for this term have a published Fee Plan.</p>
                        @endif
                    </div>
                </section>
            </div>

            <section class="oversight-panel tala-task-surface" aria-labelledby="oversight-records-title">
                <header class="oversight-panel-heading">
                    <h2 id="oversight-records-title">Academic records</h2>
                </header>
                <div class="oversight-records">
                    <div class="oversight-panel-body oversight-curriculum-summary">
                        <div>
                            <h3>Curriculum readiness</h3>
                            @if ($curriculumSummary['total'] > 0)
                                <p class="oversight-figure"><strong>{{ $curriculumSummary['ready'] }}</strong> of {{ $curriculumSummary['total'] }} {{ str('program')->plural($curriculumSummary['total']) }} with an active curriculum @if ($curriculumSummary['successor_drafts'] > 0) · {{ $curriculumSummary['successor_drafts'] }} successor {{ str('draft')->plural($curriculumSummary['successor_drafts']) }} in progress @endif</p>
                                <div class="oversight-curriculum-track" aria-hidden="true">
                                    <span style="inline-size:{{ 100 * $curriculumSummary['ready'] / $curriculumSummary['total'] }}%"></span>
                                </div>
                            @else
                                <p class="oversight-muted">No programs recorded yet.</p>
                            @endif
                        </div>
                        <x-filament::button tag="a" color="gray" outlined size="sm" :href="\App\Filament\Pages\CatalogCurriculaWorkbench::getUrl(['oversightTermId' => $termId])" icon="heroicon-m-arrow-right" icon-position="after">Programs &amp; Curricula</x-filament::button>
                    </div>
                    <nav class="oversight-panel-body oversight-record-links" aria-labelledby="oversight-student-records-title">
                        <h3 id="oversight-student-records-title">Student records</h3>
                        <div>
                            @if (\App\Filament\Resources\StudentProfiles\StudentProfileResource::canAccess())
                                <x-filament::button tag="a" color="gray" outlined size="sm" :href="\App\Filament\Resources\StudentProfiles\StudentProfileResource::getUrl('index', ['oversightTermId' => $termId, 'viewTab' => 'academic-progress'])">Academic progress</x-filament::button>
                            @endif
                            @foreach (collect($this->approvalAreas())->where('title', 'Lifecycle & Completion') as $area)
                                <x-filament::button tag="a" color="gray" outlined size="sm" :href="$area['url']">{{ $area['action'] === 'Lifecycle Exceptions' ? 'Lifecycle' : $area['action'] }}</x-filament::button>
                            @endforeach
                        </div>
                    </nav>
                </div>
            </section>
            <p class="oversight-checked">Checked {{ $checkedAt->format('j M Y, g:i A') }} · Read-only source records</p>
        </div>
    @endif
</x-filament-panels::page>
