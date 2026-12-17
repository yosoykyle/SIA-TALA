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
    $feePlanViewUrl = fn (int $feePlanId): string => \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $feePlanId]);
@endphp
@if ($readinessAlerts !== [])
    <section class="tala-access-alert tala-access-alert--warning accounting-readiness-banner" role="status" aria-label="Fee plan readiness">
        <div class="accounting-readiness">
            @if ($readinessSingleTerm !== null && $readinessSingleProgram !== null)
                @php
                    $singleTermTitle = $formatAlertTerm($readinessSingleTerm);
                    $singleTimingText = $formatAlertTiming($readinessSingleTerm, $singleTermTitle);
                    $singleDraftId = $readinessSingleProgram['draft_fee_plan_id'] ?? null;
                @endphp
                <div class="accounting-readiness__single">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                        </span>
                        <div class="accounting-readiness__copy">
                            @if ($singleDraftId !== null)
                                <p class="accounting-readiness__title">{{ $singleTimingText }} — {{ $readinessSingleProgram['code'] }} draft Fee Plan is waiting to publish.</p>
                            @else
                                <p class="accounting-readiness__title">{{ $singleTimingText }}, but {{ $readinessSingleProgram['code'] }} has no published Fee Plan yet.</p>
                            @endif
                            <p class="accounting-readiness__desc">Students in {{ $readinessSingleProgram['name'] }} ({{ $readinessSingleProgram['code'] }}) cannot start enrollment until Accounting publishes its Fee Plan.</p>
                        </div>
                    </div>
                    <div class="accounting-readiness__actions">
                        @if ($singleDraftId !== null)
                            <x-filament::button
                                tag="a"
                                :href="$feePlanViewUrl($singleDraftId)"
                                color="warning"
                                size="sm"
                                icon="heroicon-m-arrow-right"
                                icon-position="after"
                                :aria-label="'Review and publish draft fee plan for '.$readinessSingleProgram['code'].' ('.$singleTermTitle.')'"
                            >
                                Review &amp; publish
                            </x-filament::button>
                        @else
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
                        @endif
                    </div>
                </div>
            @elseif ($readinessSingleTerm !== null)
                @php
                    $singleTermTitle = $formatAlertTerm($readinessSingleTerm);
                    $singleTimingText = $formatAlertTiming($readinessSingleTerm, $singleTermTitle);
                    $missingPrograms = $readinessSingleTerm['missing_programs'];
                    $allHaveDrafts = collect($missingPrograms)->every(fn (array $program): bool => ($program['draft_fee_plan_id'] ?? null) !== null);
                    $inlineLimit = count($missingPrograms) <= 4 ? count($missingPrograms) : 3;
                    $programGroups = array_filter([
                        ['items' => array_slice($missingPrograms, 0, $inlineLimit), 'overflow' => false],
                        ['items' => array_slice($missingPrograms, $inlineLimit), 'overflow' => true],
                    ], fn (array $group): bool => $group['items'] !== []);
                @endphp
                <div class="accounting-readiness__header">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                        </span>
                        <div class="accounting-readiness__copy">
                            @if ($allHaveDrafts)
                                <p class="accounting-readiness__title">{{ $singleTimingText }} — {{ $readinessTotalPrograms }} draft Fee Plans waiting to publish</p>
                            @else
                                <p class="accounting-readiness__title">{{ $singleTimingText }} — {{ $readinessTotalPrograms }} programs missing published Fee Plans</p>
                            @endif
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
                            @php
                                $draftId = $missingProgram['draft_fee_plan_id'] ?? null;
                            @endphp
                            <li class="accounting-readiness__row">
                                <div class="accounting-readiness__row-info">
                                    <div class="accounting-readiness__row-title">
                                        <span>{{ $missingProgram['code'] }}</span>
                                        @if ($draftId !== null)
                                            <span class="accounting-readiness__pill accounting-readiness__pill--soon">Draft saved · Unpublished</span>
                                        @endif
                                    </div>
                                    <p class="accounting-readiness__row-meta">{{ $missingProgram['name'] }}</p>
                                </div>
                                <div class="accounting-readiness__actions">
                                    @if ($draftId !== null)
                                        <x-filament::button
                                            tag="a"
                                            :href="$feePlanViewUrl($draftId)"
                                            color="warning"
                                            size="sm"
                                            outlined
                                            icon="heroicon-m-arrow-right"
                                            icon-position="after"
                                            :aria-label="'Review and publish draft fee plan for '.$missingProgram['code'].' ('.$singleTermTitle.')'"
                                        >
                                            Review &amp; publish
                                        </x-filament::button>
                                    @else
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
                                $inlineTermLimit = $alertProgramCount <= 4 ? $alertProgramCount : 3;
                                $inlineTermPrograms = array_slice($alertPrograms, 0, $inlineTermLimit);
                                $overflowTermPrograms = array_slice($alertPrograms, $inlineTermLimit);
                            @endphp
                            <li class="accounting-readiness__term-group">
                                <div class="accounting-readiness__term-head">
                                    <div class="accounting-readiness__row-title">
                                        <span>{{ $alertTiming }}</span>
                                        <span @class(['accounting-readiness__pill', 'accounting-readiness__pill--soon' => $alert['status'] !== 'open'])>{{ $alert['status'] === 'open' ? 'Open now' : 'Opening soon' }}</span>
                                    </div>
                                    <p class="accounting-readiness__row-meta">
                                        {{ $alertProgramCount }} {{ \Illuminate\Support\Str::plural('program', $alertProgramCount) }} waiting for a published Fee Plan
                                    </p>
                                </div>
                                <ul class="accounting-readiness__sublist" aria-label="Programs missing published fee plans for {{ $alertTermTitle }}">
                                    @foreach ($inlineTermPrograms as $missingProgram)
                                        @php $draftId = $missingProgram['draft_fee_plan_id'] ?? null; @endphp
                                        <li class="accounting-readiness__row">
                                            <div class="accounting-readiness__row-info">
                                                <div class="accounting-readiness__row-title">
                                                    <span>{{ $missingProgram['code'] }}</span>
                                                    @if ($draftId !== null)
                                                        <span class="accounting-readiness__pill accounting-readiness__pill--soon">Draft saved · Unpublished</span>
                                                    @endif
                                                </div>
                                                <p class="accounting-readiness__row-meta">{{ $missingProgram['name'] }}</p>
                                            </div>
                                            <div class="accounting-readiness__actions">
                                                @if ($draftId !== null)
                                                    <x-filament::button
                                                        tag="a"
                                                        :href="$feePlanViewUrl($draftId)"
                                                        color="warning"
                                                        size="sm"
                                                        outlined
                                                        icon="heroicon-m-arrow-right"
                                                        icon-position="after"
                                                        :aria-label="'Review and publish draft fee plan for '.$missingProgram['code'].' ('.$alertTermTitle.')'"
                                                    >
                                                        Review &amp; publish
                                                    </x-filament::button>
                                                @else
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
                                                @endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($overflowTermPrograms !== [])
                                    <details class="accounting-readiness__disclosure accounting-readiness__disclosure--nested">
                                        <summary class="accounting-readiness__disclosure-toggle">
                                            <span>Show {{ count($overflowTermPrograms) }} more {{ \Illuminate\Support\Str::plural('program', count($overflowTermPrograms)) }}</span>
                                            <x-filament::icon icon="heroicon-m-chevron-down" class="accounting-readiness__disclosure-chevron" />
                                        </summary>
                                        <ul class="accounting-readiness__sublist accounting-readiness__disclosure-body">
                                            @foreach ($overflowTermPrograms as $missingProgram)
                                                @php $draftId = $missingProgram['draft_fee_plan_id'] ?? null; @endphp
                                                <li class="accounting-readiness__row">
                                                    <div class="accounting-readiness__row-info">
                                                        <div class="accounting-readiness__row-title">
                                                            <span>{{ $missingProgram['code'] }}</span>
                                                            @if ($draftId !== null)
                                                                <span class="accounting-readiness__pill accounting-readiness__pill--soon">Draft saved · Unpublished</span>
                                                            @endif
                                                        </div>
                                                        <p class="accounting-readiness__row-meta">{{ $missingProgram['name'] }}</p>
                                                    </div>
                                                    <div class="accounting-readiness__actions">
                                                        @if ($draftId !== null)
                                                            <x-filament::button
                                                                tag="a"
                                                                :href="$feePlanViewUrl($draftId)"
                                                                color="warning"
                                                                size="sm"
                                                                outlined
                                                                icon="heroicon-m-arrow-right"
                                                                icon-position="after"
                                                                :aria-label="'Review and publish draft fee plan for '.$missingProgram['code'].' ('.$alertTermTitle.')'"
                                                            >
                                                                Review &amp; publish
                                                            </x-filament::button>
                                                        @else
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
                                                        @endif
                                                    </div>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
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
