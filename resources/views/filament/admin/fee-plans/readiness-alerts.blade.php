@php
    $readinessAlerts = $this->readinessAlerts();
    $readinessTermCount = count($readinessAlerts);
    $readinessTotalPrograms = collect($readinessAlerts)->sum(
        fn (array $alert): int => count($alert['missing_programs'] ?? []),
    );
    $readinessSingleTerm = $readinessTermCount === 1 ? $readinessAlerts[0] : null;
    $readinessSingleProgram = ($readinessSingleTerm !== null && $readinessTotalPrograms === 1)
        ? ($readinessSingleTerm['missing_programs'][0] ?? null)
        : null;
    $formatAlertTerm = fn (array $alert): string => collect([$alert['academic_year_label'] ?? null, $alert['term_label']])->filter()->implode(' · ');
    $formatAlertTiming = fn (array $alert, string $termTitle): string => $alert['status'] === 'open'
        ? "Enrollment is open for {$termTitle}"
        : "Enrollment opens on {$alert['opens_at']->format('M j, Y')} for {$termTitle}";
@endphp
@if ($readinessAlerts !== [])
    <section class="tala-access-alert tala-access-alert--warning accounting-readiness-banner" role="status" aria-label="Fee plan readiness">
        <div class="accounting-readiness">
            @if ($readinessSingleTerm !== null && $readinessSingleProgram !== null)
                @php
                    $singleTermTitle = $formatAlertTerm($readinessSingleTerm);
                    $singleTimingText = $formatAlertTiming($readinessSingleTerm, $singleTermTitle);
                @endphp
                <div class="accounting-readiness__single">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                        </span>
                        <div class="accounting-readiness__copy">
                            <p class="accounting-readiness__title">{{ $singleTimingText }}, but {{ $readinessSingleProgram['code'] }} has no published Fee Plan yet.</p>
                            <p class="accounting-readiness__desc">Students in {{ $readinessSingleProgram['name'] }} ({{ $readinessSingleProgram['code'] }}) cannot start enrollment until Accounting publishes its Fee Plan.</p>
                        </div>
                    </div>
                    <div class="accounting-readiness__actions">
                        <x-filament::button
                            type="button"
                            color="warning"
                            size="sm"
                            icon="heroicon-m-plus"
                            wire:click="createFeePlanFor({{ $readinessSingleProgram['id'] }}, {{ $readinessSingleTerm['term_id'] }})"
                            :aria-label="'Create fee plan for '.$readinessSingleProgram['code'].' ('.$singleTermTitle.')'"
                        >
                            Create fee plan
                        </x-filament::button>
                    </div>
                </div>
            @elseif ($readinessSingleTerm !== null)
                @php
                    $singleTermTitle = $formatAlertTerm($readinessSingleTerm);
                    $singleTimingText = $formatAlertTiming($readinessSingleTerm, $singleTermTitle);
                    $missingPrograms = $readinessSingleTerm['missing_programs'];
                    $programGroups = array_filter([
                        ['items' => array_slice($missingPrograms, 0, 2), 'overflow' => false],
                        ['items' => array_slice($missingPrograms, 2), 'overflow' => true],
                    ], fn (array $group): bool => $group['items'] !== []);
                @endphp
                <div class="accounting-readiness__header">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                        </span>
                        <div class="accounting-readiness__copy">
                            <p class="accounting-readiness__title">{{ $singleTimingText }} — {{ $readinessTotalPrograms }} programs missing published Fee Plans</p>
                            <p class="accounting-readiness__desc">Students in these programs cannot start enrollment until Accounting publishes their Fee Plans.</p>
                        </div>
                    </div>
                </div>
                @foreach ($programGroups as $group)
                    @if ($group['overflow'])
                        @php
                            $overflowCodes = count($group['items']) <= 3
                                ? ' ('.collect($group['items'])->pluck('code')->implode(', ').')'
                                : '';
                        @endphp
                        <details class="accounting-readiness__disclosure">
                            <summary class="accounting-readiness__disclosure-toggle">
                                <span>Show {{ count($group['items']) }} more {{ \Illuminate\Support\Str::plural('program', count($group['items'])) }}{{ $overflowCodes }}</span>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="accounting-readiness__disclosure-chevron" />
                            </summary>
                            <div class="accounting-readiness__disclosure-body">
                    @endif
                    <ul class="accounting-readiness__list" aria-label="{{ $group['overflow'] ? 'More programs missing published fee plans' : 'Programs missing published fee plans' }}">
                        @foreach ($group['items'] as $missingProgram)
                            <li class="accounting-readiness__row">
                                <div class="accounting-readiness__row-info">
                                    <span class="accounting-readiness__row-title">{{ $missingProgram['code'] }}</span>
                                    <p class="accounting-readiness__row-meta">{{ $missingProgram['name'] }}</p>
                                </div>
                                <div class="accounting-readiness__actions">
                                    <x-filament::button
                                        type="button"
                                        color="warning"
                                        size="sm"
                                        outlined
                                        icon="heroicon-m-plus"
                                        wire:click="createFeePlanFor({{ $missingProgram['id'] }}, {{ $readinessSingleTerm['term_id'] }})"
                                        :aria-label="'Create fee plan for '.$missingProgram['code'].' ('.$singleTermTitle.')'"
                                    >
                                        Create fee plan
                                    </x-filament::button>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if ($group['overflow'])
                            </div>
                        </details>
                    @endif
                @endforeach
            @else
                @php
                    $alertGroups = array_filter([
                        ['items' => array_slice($readinessAlerts, 0, 2), 'overflow' => false],
                        ['items' => array_slice($readinessAlerts, 2), 'overflow' => true],
                    ], fn (array $group): bool => $group['items'] !== []);
                @endphp
                <div class="accounting-readiness__header">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                        </span>
                        <div class="accounting-readiness__copy">
                            <p class="accounting-readiness__title">{{ $readinessTermCount }} terms have {{ $readinessTotalPrograms }} {{ \Illuminate\Support\Str::plural('program', $readinessTotalPrograms) }} missing published Fee {{ \Illuminate\Support\Str::plural('Plan', $readinessTotalPrograms) }}</p>
                            <p class="accounting-readiness__desc">Students in affected programs cannot start enrollment until Accounting publishes their Fee Plans.</p>
                        </div>
                    </div>
                </div>
                @foreach ($alertGroups as $group)
                    @if ($group['overflow'])
                        <details class="accounting-readiness__disclosure">
                            <summary class="accounting-readiness__disclosure-toggle">
                                <span>Show {{ count($group['items']) }} more {{ \Illuminate\Support\Str::plural('term', count($group['items'])) }}</span>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="accounting-readiness__disclosure-chevron" />
                            </summary>
                            <div class="accounting-readiness__disclosure-body">
                    @endif
                    <ul class="accounting-readiness__list" aria-label="{{ $group['overflow'] ? 'More terms missing published fee plans' : 'Terms missing published fee plans' }}">
                        @foreach ($group['items'] as $alert)
                            @php
                                $alertTermTitle = $formatAlertTerm($alert);
                                $alertTiming = $formatAlertTiming($alert, $alertTermTitle);
                                $alertPrograms = $alert['missing_programs'];
                                $alertProgramCount = count($alertPrograms);
                                $inlineTermPrograms = array_slice($alertPrograms, 0, 3);
                                $overflowTermPrograms = array_slice($alertPrograms, 3);
                            @endphp
                            <li class="accounting-readiness__row">
                                <div class="accounting-readiness__row-info">
                                    <div class="accounting-readiness__row-title">
                                        <span>{{ $alertTiming }}</span>
                                        <span @class(['accounting-readiness__pill', 'accounting-readiness__pill--soon' => $alert['status'] !== 'open'])>{{ $alert['status'] === 'open' ? 'Open now' : 'Opening soon' }}</span>
                                    </div>
                                    <p class="accounting-readiness__row-meta">
                                        @if ($alertProgramCount === 1)
                                            Missing Fee Plan: {{ $alertPrograms[0]['code'] }} · {{ $alertPrograms[0]['name'] }}
                                        @else
                                            Missing {{ $alertProgramCount }} Fee Plans: {{ collect($alertPrograms)->pluck('code')->implode(', ') }}
                                        @endif
                                    </p>
                                </div>
                                <div class="accounting-readiness__actions">
                                    @if ($alertProgramCount === 1)
                                        <x-filament::button
                                            type="button"
                                            color="warning"
                                            size="sm"
                                            outlined
                                            icon="heroicon-m-plus"
                                            wire:click="createFeePlanFor({{ $alertPrograms[0]['id'] }}, {{ $alert['term_id'] }})"
                                            :aria-label="'Create fee plan for '.$alertPrograms[0]['code'].' ('.$alertTermTitle.')'"
                                        >
                                            Create fee plan
                                        </x-filament::button>
                                    @else
                                        @foreach ($inlineTermPrograms as $missingProgram)
                                            <x-filament::button
                                                type="button"
                                                color="warning"
                                                size="sm"
                                                outlined
                                                icon="heroicon-m-plus"
                                                wire:click="createFeePlanFor({{ $missingProgram['id'] }}, {{ $alert['term_id'] }})"
                                                :aria-label="'Create fee plan ('.$missingProgram['code'].') for '.$alertTermTitle"
                                            >
                                                Create fee plan ({{ $missingProgram['code'] }})
                                            </x-filament::button>
                                        @endforeach
                                        @if ($overflowTermPrograms !== [])
                                            <details class="accounting-readiness__disclosure accounting-readiness__disclosure--nested">
                                                <summary class="accounting-readiness__disclosure-toggle">
                                                    <span>Show {{ count($overflowTermPrograms) }} more {{ \Illuminate\Support\Str::plural('program', count($overflowTermPrograms)) }}</span>
                                                    <x-filament::icon icon="heroicon-m-chevron-down" class="accounting-readiness__disclosure-chevron" />
                                                </summary>
                                                <div class="accounting-readiness__actions accounting-readiness__disclosure-body">
                                                    @foreach ($overflowTermPrograms as $missingProgram)
                                                        <x-filament::button
                                                            type="button"
                                                            color="warning"
                                                            size="sm"
                                                            outlined
                                                            icon="heroicon-m-plus"
                                                            wire:click="createFeePlanFor({{ $missingProgram['id'] }}, {{ $alert['term_id'] }})"
                                                            :aria-label="'Create fee plan ('.$missingProgram['code'].') for '.$alertTermTitle"
                                                        >
                                                            Create fee plan ({{ $missingProgram['code'] }})
                                                        </x-filament::button>
                                                    @endforeach
                                                </div>
                                            </details>
                                        @endif
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if ($group['overflow'])
                            </div>
                        </details>
                    @endif
                @endforeach
            @endif
        </div>
    </section>
@endif
