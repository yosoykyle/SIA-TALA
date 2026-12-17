@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
@php
    $summary = $overviewSummary ?? [];
    $assessmentCount = (int) ($counts['assessment'] ?? 0);
    $proofCount = (int) ($counts['proof'] ?? 0);
    $changesCount = (int) ($counts['student_changes'] ?? 0);
    $paymentCount = $proofCount;
    $awaitingPaymentCount = (int) ($counts['payment'] ?? 0);
    $uniqueReviewCount = array_key_exists('uniqueReviewCount', $summary)
        ? (int) $summary['uniqueReviewCount']
        : ($assessmentCount + $paymentCount + $awaitingPaymentCount + $changesCount);
    $hasPendingWork = $uniqueReviewCount > 0;
    $priorityStep = match (true) {
        $assessmentCount > 0 => 'assessment',
        $paymentCount > 0 => 'payments',
        $awaitingPaymentCount > 0 => 'awaiting_payment',
        $changesCount > 0 => 'student_changes',
        default => null,
    };
    $draftPlans = (int) ($summary['feePlanDraftCount'] ?? 0);
    $publishedPlans = (int) ($summary['feePlanPublishedCount'] ?? 0);
    $allPublishedPlans = (int) ($summary['feePlanAllPublishedCount'] ?? $publishedPlans);
    $activeTermLabel = $summary['activeTermLabel'] ?? 'No active term';
    $activeTermNames = array_values(array_filter(
        $summary['activeTermNames'] ?? (filled($summary['activeTermLabel'] ?? null) && ($summary['activeTermId'] ?? null) !== null ? [$summary['activeTermLabel']] : []),
    ));
    $openAccounts = (int) ($summary['openAccountsCount'] ?? 0);
    $torOpen = (int) ($summary['torOpenCount'] ?? 0);
    $torRestricted = (int) ($summary['torRestrictedCount'] ?? 0);
    $queueUrl = fn (string $key): string => \App\Filament\Resources\Enrollments\EnrollmentResource::getUrl('index', ['tab' => $key]);
    $needsReviewMeta = $hasPendingWork
        ? $uniqueReviewCount.' '.\Illuminate\Support\Str::plural('account', $uniqueReviewCount).' '.($uniqueReviewCount === 1 ? 'needs' : 'need').' review · Across all active and prior terms'
        : 'No account reviews waiting · Across all active and prior terms';
    $activeTermsSummary = $activeTermNames !== []
        ? 'Active terms: '.implode(' · ', $activeTermNames)
        : 'No active term';
    $feePlanReadinessAlerts = $summary['feePlanReadinessAlerts'] ?? [];
    $hasReadinessAlerts = $feePlanReadinessAlerts !== [];
    $readinessTermCount = count($feePlanReadinessAlerts);
    $readinessTotalPrograms = collect($feePlanReadinessAlerts)->sum(
        fn (array $alert): int => count($alert['missing_programs'] ?? []),
    );
    $readinessSingleTerm = $readinessTermCount === 1 ? $feePlanReadinessAlerts[0] : null;
    $readinessSingleProgram = ($readinessSingleTerm !== null && $readinessTotalPrograms === 1)
        ? ($readinessSingleTerm['missing_programs'][0] ?? null)
        : null;
    $feePlanCreateUrl = fn (int $termId, int $programId): string => \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('index', [
        'term' => $termId,
        'create_program' => $programId,
    ]);
    $formatAlertTerm = fn (array $alert): string => collect([$alert['academic_year_label'] ?? null, $alert['term_label']])->filter()->implode(' · ');
    $formatAlertTiming = fn (array $alert, string $termTitle): string => $alert['status'] === 'open'
        ? "Enrollment is open for {$termTitle}"
        : "Enrollment opens on {$alert['opens_at']->format('M j, Y')} for {$termTitle}";
@endphp
<div class="accounting-workbench">
    <section @class([
        'tala-task-surface',
        'accounting-summary-bar',
        'accounting-summary-bar--pending' => $hasPendingWork,
        'accounting-summary-bar--clear' => ! $hasPendingWork,
        'accounting-summary-bar--has-alerts' => $hasReadinessAlerts,
    ]) aria-label="Accounting summary">
        <div class="accounting-summary-bar__row">
            <div class="accounting-summary-bar__lead">
                <span class="accounting-summary-bar__icon" aria-hidden="true">
                    <x-filament::icon :icon="$hasPendingWork ? 'heroicon-o-inbox-stack' : 'heroicon-o-check-circle'" />
                </span>
                <div class="accounting-summary-bar__copy">
                    <span class="accounting-summary-bar__title">Needs review</span>
                    <span class="accounting-summary-bar__meta">{{ $needsReviewMeta }}</span>
                </div>
            </div>
            <span class="accounting-summary-bar__term">{{ $activeTermsSummary }}</span>
        </div>

        @php
            $pendingPromissoryNoteCount = app(\App\Support\NavigationBadgeCounts::class)->accounting()['promissory_notes'] ?? 0;
        @endphp
        @if ($pendingPromissoryNoteCount > 0)
            <div class="accounting-readiness" role="status" aria-label="Pending promissory note requests">
                <div class="accounting-readiness__single">
                    <div class="accounting-readiness__lead">
                        <span class="accounting-readiness__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-document-text" />
                        </span>
                        <div class="accounting-readiness__copy">
                            <p class="accounting-readiness__title">
                                {{ $pendingPromissoryNoteCount }} {{ \Illuminate\Support\Str::plural('promissory note request', $pendingPromissoryNoteCount) }} awaiting review
                            </p>
                            <p class="accounting-readiness__desc">Students with unpaid prior-term balances have requested promissory notes to unlock next-term enrollment.</p>
                        </div>
                    </div>
                    <div class="accounting-readiness__actions">
                        <x-filament::button
                            tag="a"
                            :href="\App\Filament\Resources\Enrollments\EnrollmentResource::getUrl('index', ['tab' => 'accounts', 'scope' => 'all', 'filters' => ['pending_promissory_notes' => ['isActive' => true]]])"
                            color="warning"
                            size="sm"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >
                            Review promissory notes
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        @if ($hasReadinessAlerts)
            <div class="accounting-readiness" role="status" aria-label="Fee plan readiness">
                @if ($readinessSingleTerm !== null && $readinessSingleProgram !== null)
                    @php
                        $singleTermTitle = $formatAlertTerm($readinessSingleTerm);
                        $singleTimingText = $formatAlertTiming($readinessSingleTerm, $singleTermTitle);
                        $singleDraftId = $readinessSingleProgram['draft_fee_plan_id'] ?? null;
                        $feePlanViewUrl = fn (int $feePlanId): string => \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $feePlanId]);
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
                                    tag="a"
                                    :href="$feePlanCreateUrl($readinessSingleTerm['term_id'], $readinessSingleProgram['id'])"
                                    color="warning"
                                    size="sm"
                                    icon="heroicon-m-plus"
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
                        $feePlanViewUrl = fn (int $feePlanId): string => \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $feePlanId]);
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
                                                tag="a"
                                                :href="$feePlanCreateUrl($readinessSingleTerm['term_id'], $missingProgram['id'])"
                                                color="warning"
                                                size="sm"
                                                outlined
                                                icon="heroicon-m-plus"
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
                            ['items' => array_slice($feePlanReadinessAlerts, 0, 2), 'overflow' => false],
                            ['items' => array_slice($feePlanReadinessAlerts, 2), 'overflow' => true],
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
                                    $feePlanViewUrl = fn (int $feePlanId): string => \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $feePlanId]);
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
                                                            tag="a"
                                                            :href="$feePlanCreateUrl($alert['term_id'], $missingProgram['id'])"
                                                            color="warning"
                                                            size="sm"
                                                            outlined
                                                            icon="heroicon-m-plus"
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
                                                                    tag="a"
                                                                    :href="$feePlanCreateUrl($alert['term_id'], $missingProgram['id'])"
                                                                    color="warning"
                                                                    size="sm"
                                                                    outlined
                                                                    icon="heroicon-m-plus"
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
        @endif
    </section>

    <section aria-labelledby="accounting-daily-workflow-heading">
        <h2 id="accounting-daily-workflow-heading" class="sr-only">Daily accounting queues</h2>
        <ul class="tala-workflow-steps" aria-label="Accounting tasks">
            <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityStep === 'assessment', 'tala-workflow-step--active' => $assessmentCount > 0 && $priorityStep !== 'assessment', 'tala-workflow-step--caught-up' => $assessmentCount === 0])>
                <div class="accounting-step-body">
                    <div class="tala-workflow-step__head">
                        <span class="tala-workspace-card__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-document-currency-dollar" />
                        </span>
                        @if ($priorityStep === 'assessment')
                            <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                        @endif
                    </div>
                    <h3 class="tala-workflow-step__title">Assessment reviews</h3>
                    <div class="tala-workflow-step__figure">
                        <x-workspace-figure :value="$assessmentCount" :label="\Illuminate\Support\Str::plural('account', $assessmentCount)" />
                    </div>
                    <p class="tala-workflow-step__desc">Prepare fees for new enrollments, subject changes, and prior payments.</p>
                </div>
                <div class="tala-workflow-step__action tala-workspace-feature__action">
                    <x-filament::button tag="a" :href="$queueUrl('assessment_required')" :color="$priorityStep === 'assessment' ? 'primary' : 'gray'" icon="heroicon-m-arrow-right" icon-position="after">Review assessments</x-filament::button>
                </div>
            </li>
            <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityStep === 'payments', 'tala-workflow-step--active' => $paymentCount > 0 && $priorityStep !== 'payments', 'tala-workflow-step--caught-up' => $paymentCount === 0])>
                <div class="accounting-step-body">
                    <div class="tala-workflow-step__head">
                        <span class="tala-workspace-card__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-document-magnifying-glass" />
                        </span>
                        @if ($priorityStep === 'payments')
                            <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                        @endif
                    </div>
                    <h3 class="tala-workflow-step__title">Submitted receipts</h3>
                    <div class="tala-workflow-step__figure">
                        <x-workspace-figure :value="$proofCount" :label="\Illuminate\Support\Str::plural('account', $proofCount)" />
                    </div>
                    <p class="tala-workflow-step__desc">Compare uploaded receipts against unpaid balances before verifying.</p>
                </div>
                <div class="tala-workflow-step__action tala-workspace-feature__action">
                    <x-filament::button tag="a" :href="$queueUrl('payment_proof')" :color="$priorityStep === 'payments' ? 'primary' : 'gray'" icon="heroicon-m-arrow-right" icon-position="after">Review receipts</x-filament::button>
                </div>
            </li>
            <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityStep === 'awaiting_payment', 'tala-workflow-step--active' => $awaitingPaymentCount > 0 && $priorityStep !== 'awaiting_payment', 'tala-workflow-step--caught-up' => $awaitingPaymentCount === 0])>
                <div class="accounting-step-body">
                    <div class="tala-workflow-step__head">
                        <span class="tala-workspace-card__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-banknotes" />
                        </span>
                        @if ($priorityStep === 'awaiting_payment')
                            <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                        @endif
                    </div>
                    <h3 class="tala-workflow-step__title">Waiting for payment</h3>
                    <div class="tala-workflow-step__figure">
                        <x-workspace-figure :value="$awaitingPaymentCount" :label="\Illuminate\Support\Str::plural('account', $awaitingPaymentCount)" />
                    </div>
                    <p class="tala-workflow-step__desc">Fees ready. Record a Campus Cashier payment to complete enrollment.</p>
                </div>
                <div class="tala-workflow-step__action tala-workspace-feature__action">
                    <x-filament::button tag="a" :href="$queueUrl('awaiting_payment')" :color="$priorityStep === 'awaiting_payment' ? 'primary' : 'gray'" icon="heroicon-m-arrow-right" icon-position="after">Record payments</x-filament::button>
                </div>
            </li>
            <li @class(['tala-workflow-step', 'tala-workflow-step--priority' => $priorityStep === 'student_changes', 'tala-workflow-step--active' => $changesCount > 0 && $priorityStep !== 'student_changes', 'tala-workflow-step--caught-up' => $changesCount === 0])>
                <div class="accounting-step-body">
                    <div class="tala-workflow-step__head">
                        <span class="tala-workspace-card__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-clipboard-document-check" />
                        </span>
                        @if ($priorityStep === 'student_changes')
                            <x-filament::badge color="success" size="sm">Next up</x-filament::badge>
                        @endif
                    </div>
                    <h3 class="tala-workflow-step__title">Student status changes</h3>
                    <div class="tala-workflow-step__figure">
                        <x-workspace-figure :value="$changesCount" :label="\Illuminate\Support\Str::plural('account', $changesCount)" />
                    </div>
                    <p class="tala-workflow-step__desc">Update balances after approved leaves, withdrawals, or program shifts.</p>
                </div>
                <div class="tala-workflow-step__action tala-workspace-feature__action">
                    <x-filament::button tag="a" :href="$queueUrl('student_changes')" :color="$priorityStep === 'student_changes' ? 'primary' : 'gray'" icon="heroicon-m-arrow-right" icon-position="after">Review changes</x-filament::button>
                </div>
            </li>
        </ul>
    </section>

    <div class="accounting-overview-tools">
        <search class="accounting-student-search">
            <form method="get" action="{{ \App\Filament\Resources\Enrollments\EnrollmentResource::getUrl('index') }}" class="tala-task-surface accounting-student-lookup" aria-labelledby="accounting-student-lookup-label">
                <input type="hidden" name="tab" value="accounts">
                <label id="accounting-student-lookup-label" for="accounting-student-lookup-input" class="accounting-student-lookup__label">
                    <span class="tala-workspace-card__icon" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-users" />
                    </span>
                    <span>Find a student or applicant</span>
                </label>
                <div class="accounting-student-lookup__row">
                    <div class="accounting-student-lookup__field">
                        <x-filament::input.wrapper inline-prefix prefix-icon="heroicon-m-magnifying-glass">
                            <x-filament::input type="search" name="search" id="accounting-student-lookup-input" placeholder="Name, student number, or application ref" autocorrect="off" autocapitalize="none" spellcheck="false" enterkeyhint="search" />
                        </x-filament::input.wrapper>
                    </div>
                    <x-filament::button type="submit" color="gray" icon="heroicon-m-arrow-right" icon-position="after" class="accounting-student-lookup__submit">Search accounts</x-filament::button>
                </div>
            </form>
        </search>

        <section class="tala-accounting-directory-section" aria-labelledby="accounting-directory-heading">
            <h2 id="accounting-directory-heading" class="tala-accounting-directory__heading">Setup &amp; directories</h2>
            <div class="tala-accounting-directory">
                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-calculator" />
                            </span>
                            <div class="tala-accounting-directory__titles">
                                <h3>Fee plans</h3>
                                <p class="tala-accounting-directory__stat">{{ $allPublishedPlans }} published · All terms · {{ $draftPlans }} {{ \Illuminate\Support\Str::plural('draft', $draftPlans) }}</p>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Set per-unit tuition, fees, and due dates per program and term.</p>
                        @if (($summary['activeTermId'] ?? null) !== null && $allPublishedPlans !== $publishedPlans)
                            <p class="tala-accounting-directory__meta">{{ $activeTermLabel }}: {{ $publishedPlans }} published</p>
                        @endif
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="\App\Filament\Resources\FeePlans\FeePlanResource::getUrl('index')" color="gray" icon="heroicon-m-arrow-right" icon-position="after">Review fee plans</x-filament::button>
                    </div>
                </article>

                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-building-library" />
                            </span>
                            <div class="tala-accounting-directory__titles">
                                <h3>Payment channels</h3>
                                <p class="tala-accounting-directory__stat">Bank transfer, e-wallets, and Campus Cashier</p>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Set up the bank accounts, e-wallets, and Campus Cashier hours shown to students and applicants.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="\App\Filament\Pages\PaymentChannels::getUrl()" color="gray" icon="heroicon-m-arrow-right" icon-position="after">Manage payment channels</x-filament::button>
                    </div>
                </article>

                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-folder-open" />
                            </span>
                            <div class="tala-accounting-directory__titles">
                                <h3>All student accounts</h3>
                                <p class="tala-accounting-directory__stat">{{ $openAccounts }} open {{ \Illuminate\Support\Str::plural('account', $openAccounts) }}</p>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Look up any account ledger, record Campus Cashier payments, or manage scholarships and approved coverage.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="$queueUrl('accounts')" color="gray" icon="heroicon-m-arrow-right" icon-position="after">Open student accounts</x-filament::button>
                    </div>
                </article>

                <article class="tala-task-surface tala-accounting-directory__card">
                    <div class="tala-accounting-directory__body">
                        <div class="tala-accounting-directory__head">
                            <span class="tala-workspace-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-shield-exclamation" />
                            </span>
                            <div class="tala-accounting-directory__titles">
                                <h3>TOR restrictions</h3>
                                <p class="tala-accounting-directory__stat">{{ $torRestricted }} active {{ \Illuminate\Support\Str::plural('hold', $torRestricted) }} · {{ $torOpen }} open {{ \Illuminate\Support\Str::plural('request', $torOpen) }}</p>
                            </div>
                        </div>
                        <p class="tala-accounting-directory__desc">Review payment holds on Transcript of Records (TOR) requests.</p>
                    </div>
                    <div class="tala-accounting-directory__action">
                        <x-filament::button tag="a" :href="\App\Filament\Resources\TranscriptRequests\TranscriptRequestResource::getUrl('index')" color="gray" icon="heroicon-m-arrow-right" icon-position="after">Review TOR restrictions</x-filament::button>
                    </div>
                </article>
            </div>
        </section>
    </div>
</div>
<x-filament-actions::modals />
