<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
    @endassets
    @php
        $hasPendingWork = $totalPending > 0;
        $activeTermLabel = $activeTerm
            ? collect([$activeTerm->label, $activeTerm->academicYear?->name])->filter()->implode(' · ')
            : 'No active term';
        $summaryMeta = $hasPendingWork
            ? $totalPending.' '.(\Illuminate\Support\Str::plural('item', $totalPending)).' waiting across Admissions, Enrollment, Grades, and TOR.'
            : 'All Registrar queues are caught up.';
    @endphp

    <div class="accounting-workbench">
        <section @class([
            'tala-task-surface',
            'accounting-summary-bar',
            'accounting-summary-bar--pending' => $hasPendingWork,
            'accounting-summary-bar--clear' => ! $hasPendingWork,
            'accounting-summary-bar--has-alerts' => $setupFindings !== [],
        ]) aria-label="Registrar operational summary">
            <div class="accounting-summary-bar__row">
                <div class="accounting-summary-bar__lead">
                    <span class="accounting-summary-bar__icon" aria-hidden="true">
                        <x-filament::icon :icon="$hasPendingWork ? 'heroicon-o-inbox-stack' : 'heroicon-o-check-circle'" />
                    </span>
                    <div class="accounting-summary-bar__copy">
                        <span class="accounting-summary-bar__title">{{ $hasPendingWork ? 'Needs your action' : 'Caught up' }}</span>
                        <span class="accounting-summary-bar__meta">{{ $summaryMeta }}</span>
                    </div>
                </div>
                <span class="accounting-summary-bar__term">{{ $activeTermLabel }}</span>
            </div>

            @if ($setupFindings !== [])
                @foreach ($setupFindings as $finding)
                    <div class="accounting-readiness" role="status" aria-label="Setup readiness">
                        <div class="accounting-readiness__single">
                            <div class="accounting-readiness__lead">
                                <span class="accounting-readiness__icon" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                                </span>
                                <div class="accounting-readiness__copy">
                                    <p class="accounting-readiness__title">{{ $finding['reason'] }}</p>
                                    @if (filled($finding['owner'] ?? null) || filled($finding['next_action'] ?? null))
                                        <p class="accounting-readiness__desc">
                                            {{ collect([
                                                filled($finding['owner'] ?? null) ? 'Owner: '.$finding['owner'] : null,
                                                $finding['next_action'] ?? null,
                                            ])->filter()->implode(' · ') }}
                                        </p>
                                    @endif
                                </div>
                            </div>
                            @if ($finding['fix'] ?? null)
                                <div class="accounting-readiness__actions">
                                    <x-filament::button
                                        tag="a"
                                        size="sm"
                                        color="warning"
                                        :href="$finding['fix']['url']"
                                        icon="heroicon-m-arrow-right"
                                        icon-position="after"
                                    >
                                        {{ $finding['fix']['label'] }}
                                    </x-filament::button>
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endif
        </section>

        <section aria-labelledby="registrar-daily-queues-heading">
            <h2 id="registrar-daily-queues-heading" class="sr-only">Daily Registrar queues</h2>
            <ul class="tala-workflow-steps" aria-label="Registrar operational lanes">
                <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityLane === 'admissions', 'tala-workflow-step--active' => $admissionsAction > 0 && $priorityLane !== 'admissions', 'tala-workflow-step--caught-up' => $admissionsAction === 0])>
                    <div class="accounting-step-body">
                        <div class="tala-workflow-step__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-document-magnifying-glass" />
                            </span>
                            @if ($priorityLane === 'admissions')
                                <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                            @endif
                        </div>
                        <h3>Admissions</h3>
                        <x-workspace-figure :value="$admissionsAction" :label="\Illuminate\Support\Str::plural('application', $admissionsAction).' needing action'" />
                        <p>{{ $admissionsDetail }}</p>
                    </div>
                    <div class="tala-workflow-step__action tala-workspace-feature__action">
                        <x-filament::button
                            tag="a"
                            :href="$urls['admissions']"
                            :color="$priorityLane === 'admissions' ? 'primary' : 'gray'"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Open admissions
                        </x-filament::button>
                    </div>
                </li>

                <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityLane === 'enrollment', 'tala-workflow-step--active' => $enrollmentAction > 0 && $priorityLane !== 'enrollment', 'tala-workflow-step--caught-up' => $enrollmentAction === 0])>
                    <div class="accounting-step-body">
                        <div class="tala-workflow-step__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-clipboard-document-list" />
                            </span>
                            @if ($priorityLane === 'enrollment')
                                <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                            @endif
                        </div>
                        <h3>Enrollment</h3>
                        <x-workspace-figure :value="$enrollmentAction" :label="\Illuminate\Support\Str::plural('enrollment', $enrollmentAction).' needing action'" />
                        <p>{{ $enrollmentDetail }}</p>
                    </div>
                    <div class="tala-workflow-step__action tala-workspace-feature__action">
                        <x-filament::button
                            tag="a"
                            :href="$urls['enrollment']"
                            :color="$priorityLane === 'enrollment' ? 'primary' : 'gray'"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Open enrollment
                        </x-filament::button>
                    </div>
                </li>

                <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityLane === 'grades', 'tala-workflow-step--active' => $gradesAction > 0 && $priorityLane !== 'grades', 'tala-workflow-step--caught-up' => $gradesAction === 0])>
                    <div class="accounting-step-body">
                        <div class="tala-workflow-step__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-academic-cap" />
                            </span>
                            @if ($priorityLane === 'grades')
                                <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                            @endif
                        </div>
                        <h3>Grades &amp; INC</h3>
                        <x-workspace-figure :value="$gradesAction" :label="\Illuminate\Support\Str::plural('item', $gradesAction).' to review'" />
                        <p>{{ $gradesDetail }}</p>
                    </div>
                    <div class="tala-workflow-step__action tala-workspace-feature__action">
                        <x-filament::button
                            tag="a"
                            :href="$urls['grades']"
                            :color="$priorityLane === 'grades' ? 'primary' : 'gray'"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Review grades
                        </x-filament::button>
                    </div>
                </li>

                <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityLane === 'tor', 'tala-workflow-step--active' => $torAction > 0 && $priorityLane !== 'tor', 'tala-workflow-step--caught-up' => $torAction === 0])>
                    <div class="accounting-step-body">
                        <div class="tala-workflow-step__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-document-check" />
                            </span>
                            @if ($priorityLane === 'tor')
                                <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                            @endif
                        </div>
                        <h3>Completion &amp; TOR</h3>
                        <x-workspace-figure :value="$torAction" :label="'open TOR '.\Illuminate\Support\Str::plural('request', $torAction)" />
                        <p>Graduation checks, transcript requests, and official outputs.</p>
                    </div>
                    <div class="tala-workflow-step__action tala-workspace-feature__action">
                        <x-filament::button
                            tag="a"
                            :href="$urls['tor']"
                            :color="$priorityLane === 'tor' ? 'primary' : 'gray'"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Open TOR
                        </x-filament::button>
                    </div>
                </li>
            </ul>
        </section>

        <search aria-label="Find a student or application">
            <form wire:submit.prevent="searchLearner" class="tala-task-surface flex flex-wrap items-center gap-3 p-4">
                <div class="min-w-[16rem] flex-1">
                    <x-filament::input.wrapper inline-prefix prefix-icon="heroicon-m-magnifying-glass">
                        <x-filament::input
                            type="search"
                            wire:model="lookupSearch"
                            placeholder="Find a student by name or student number, or enter APP-... reference"
                            aria-label="Find a student or application"
                        />
                    </x-filament::input.wrapper>
                </div>
                <x-filament::button type="submit" color="gray" icon="heroicon-m-magnifying-glass">
                    Search records
                </x-filament::button>
                <x-filament::button tag="a" :href="$urls['records']" color="gray" outlined>
                    Student records
                </x-filament::button>
            </form>
        </search>

        <section class="tala-accounting-directory-section" aria-labelledby="registrar-setup-strip-heading">
            <h2 id="registrar-setup-strip-heading" class="tala-accounting-directory__heading">Academic setup</h2>
            <div class="tala-accounting-directory">
                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-book-open" /></span>
                            <div class="tala-accounting-directory__titles">
                                <h3>Programs &amp; Curricula</h3>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Programs, subject catalog, and curriculum versions.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="$urls['catalog']" color="gray" size="sm" icon="heroicon-m-arrow-right" icon-position="after">Open programs</x-filament::button>
                    </div>
                </article>
                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-squares-2x2" /></span>
                            <div class="tala-accounting-directory__titles">
                                <h3>School Resources</h3>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Faculty subject qualifications and campus rooms.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="$urls['resources']" color="gray" size="sm" icon="heroicon-m-arrow-right" icon-position="after">Open resources</x-filament::button>
                    </div>
                </article>
                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-calendar-days" /></span>
                            <div class="tala-accounting-directory__titles">
                                <h3>Term Planning</h3>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Calendar, sections &amp; classes, assignments, and timetable.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="$urls['planning']" color="gray" size="sm" icon="heroicon-m-arrow-right" icon-position="after">Open planning</x-filament::button>
                    </div>
                </article>
                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-user-plus" /></span>
                            <div class="tala-accounting-directory__titles">
                                <h3>Admission Cycles</h3>
                                <p class="tala-accounting-directory__stat">{{ $openCycles }} open {{ \Illuminate\Support\Str::plural('cycle', $openCycles) }}</p>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Manage intake windows, deadlines, and requirement sets.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="$urls['cycles']" color="gray" size="sm" icon="heroicon-m-arrow-right" icon-position="after">Open cycles</x-filament::button>
                    </div>
                </article>
            </div>
        </section>
    </div>
</x-filament-panels::page>
