@include('filament.admin.fee-plans.styles')
@php
    $draft = $plan->state === \App\Models\FeePlan::StateDraft;
    $superseded = $plan->state === \App\Models\FeePlan::StateSuperseded;
    $status = \App\Actions\Finance\AccountingDisplay::feePlanStatusLabel($plan->state);
    $statusColor = \App\Actions\Finance\AccountingDisplay::feePlanStatusColor($plan->state);
    $currentPlan = $versions->firstWhere('state', \App\Models\FeePlan::StatePublished);
    $calculator = app(\App\Actions\Finance\FeePlanCalculator::class);
    $hasPerUnit = $plan->hasPerUnitCharges();
    $hasScopedCharges = $calculator->hasScopedCharges($plan->charges);
    $fixedCents = $calculator->fixedChargesTotalCents($plan->charges);
    $perUnitCents = $calculator->perUnitRateTotalCents($plan->charges);
    $totalCharges = $plan->charges->sum('amount');
    $enrollmentPayment = $plan->obligations->where('required_for_enrollment', true)->sum('amount');
    $enrollmentObligation = $plan->obligations->firstWhere('required_for_enrollment', true);
    $chargeCount = $plan->charges->count();
    $paymentCount = $plan->obligations->count();
    $yearBreakdowns = $breakdowns ?? $calculator->yearLevelBreakdowns($plan->program_id, $plan->term_id, $plan->charges, $plan->obligations);

    $summaryChargesText = $hasPerUnit
        ? \App\Actions\Finance\AccountingDisplay::cents($perUnitCents).' / unit'.($fixedCents > 0 ? ' + '.\App\Actions\Finance\AccountingDisplay::cents($fixedCents).' fixed' : '')
        : \App\Actions\Finance\AccountingDisplay::money($totalCharges);

    $summaryEnrollmentText = \App\Actions\Finance\AccountingDisplay::money($enrollmentPayment);
    if ($enrollmentObligation instanceof \App\Models\FeePlanObligation) {
        $summaryEnrollmentText = match ($enrollmentObligation->allocation_mode) {
            \App\Models\FeePlanObligation::AllocationPercentage => rtrim(rtrim(number_format((float) ($enrollmentObligation->percentage ?? 0), 2, '.', ''), '0'), '.').'% of remaining balance',
            \App\Models\FeePlanObligation::AllocationBalance => $paymentCount === 1 ? '100% of assessed total' : 'Remaining balance',
            default => \App\Actions\Finance\AccountingDisplay::money($enrollmentPayment),
        };
    }
    $statusMeta = match (true) {
        $draft && filled($readiness) => 'Needs attention before publishing',
        $draft => $plan->supersedes ? 'Ready · Updates current plan' : 'Ready for approval',
        $superseded => 'Replaced by a newer plan',
        $plan->published_at !== null => 'Published '.\App\Actions\Finance\AccountingDisplay::dateTime($plan->published_at, 'M j, Y'),
        default => 'Current for new assessments',
    };

    $summaryMetricItems = [
        [
            'label' => 'Plan status',
            'value' => $status,
            'icon' => $draft && $readiness
                ? 'heroicon-o-exclamation-triangle'
                : ($superseded ? 'heroicon-o-archive-box' : 'heroicon-o-check-circle'),
            'tone' => $draft && $readiness
                ? 'warning'
                : ($plan->state === \App\Models\FeePlan::StatePublished || ($draft && ! $readiness) ? 'success' : 'default'),
            'meta' => $statusMeta,
        ],
        [
            'label' => $hasPerUnit ? 'Fee structure' : 'Total charges',
            'value' => $summaryChargesText,
            'icon' => 'heroicon-o-banknotes',
            'tone' => 'default',
            'meta' => $chargeCount.' '.str('charge')->plural($chargeCount).($hasPerUnit ? ' · Varies by units' : ' · Fixed total'),
        ],
        [
            'label' => 'Enrollment payment',
            'value' => $summaryEnrollmentText,
            'icon' => 'heroicon-o-credit-card',
            'tone' => 'default',
            'meta' => $enrollmentObligation?->due_at
                ? 'Due '.\App\Actions\Finance\AccountingDisplay::dateTime($enrollmentObligation->due_at, 'M j, Y')
                : 'Required for enrollment',
        ],
        [
            'label' => 'Schedule',
            'value' => $paymentCount.' '.str('payment')->plural($paymentCount),
            'icon' => 'heroicon-o-calendar-days',
            'tone' => 'default',
            'meta' => $superseded ? 'Existing assessments unchanged' : 'Applies to new assessments',
        ],
    ];
@endphp
<div class="accounting-fee-plan-detail">
    <x-tala-metric-bar :items="$summaryMetricItems" aria-label="Fee plan summary" />

    @if ($draft && $readiness)
        <x-tala-access-alert variant="warning" title="Draft needs attention before publishing" icon="heroicon-o-exclamation-triangle" class="accounting-inline-alert">
            <div class="accounting-inline-alert__row">
                <span class="accounting-inline-alert__copy">{{ $readiness }}</span>
                @if ($currentPlan && $currentPlan->id !== $plan->id)
                    <x-filament::link icon="heroicon-m-arrow-right" icon-position="after" :href="\App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $currentPlan])">Open current plan</x-filament::link>
                @endif
            </div>
        </x-tala-access-alert>
    @elseif ($currentPlan && $currentPlan->id !== $plan->id)
        <x-tala-access-alert :variant="$superseded ? 'neutral' : 'info'" :icon="$superseded ? 'heroicon-o-archive-box' : 'heroicon-o-information-circle'" class="accounting-inline-alert">
            <div class="accounting-inline-alert__row">
                <span class="accounting-inline-alert__copy">
                    {{ $superseded
                        ? 'Replaced by a newer plan. Existing assessments stay unchanged.'
                        : 'Updates the current published plan once approved. Existing assessments stay unchanged.' }}
                </span>
                <x-filament::link icon="heroicon-m-arrow-right" icon-position="after" :href="\App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $currentPlan])">Open current plan</x-filament::link>
            </div>
        </x-tala-access-alert>
    @endif

    @if ($plan->isChargeEditingLocked())
        @include('filament.admin.fee-plans.charge-lock-notice', ['notice' => $plan->chargeLockNotice()])
    @endif

    <div class="accounting-fee-plan-workspace accounting-fee-plan-workspace--full">
        <div class="accounting-fee-plan-top-grid">
            <section class="accounting-fee-plan-panel tala-task-surface" aria-labelledby="fee-plan-charges">
                <div class="accounting-fee-plan-panel__header">
                    <h2 id="fee-plan-charges">Charges</h2>
                    <span class="accounting-fee-plan-meta">{{ $chargeCount }} {{ str('item')->plural($chargeCount) }}</span>
                </div>
                <x-data-table label="Fee plan charges" class="accounting-fee-plan-table-wrap">
                    <thead>
                        <tr>
                            <th scope="col">Charge</th>
                            <th scope="col" class="tala-data-table-number">{{ $hasPerUnit ? 'Rate / Amount' : 'Amount' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($plan->charges as $charge)
                            @php
                                $isPerUnit = $charge->isPerUnit();
                                $scopeSummary = $charge->scopeSummary();
                                $chargeTypeText = $isPerUnit
                                    ? 'Per unit'
                                    : ($hasPerUnit ? 'Fixed' : (filled($charge->category) ? \App\Actions\Finance\AccountingDisplay::feePlanChargeCategoryLabel($charge->category) : null));
                                $chargeMeta = collect([$chargeTypeText, $scopeSummary])->filter()->implode(' · ');
                            @endphp
                            <tr>
                                <th scope="row">
                                    {{ $charge->label }}
                                    @if ($chargeMeta !== '')
                                        <span class="tala-data-table-secondary">{{ $chargeMeta }}</span>
                                    @endif
                                </th>
                                <td class="tala-data-table-number">
                                    {{ \App\Actions\Finance\AccountingDisplay::money($charge->amount) }}@if ($isPerUnit) / unit @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="2" class="accounting-fee-plan-table-empty">No charges recorded. Edit the draft to add charges.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($plan->charges->isNotEmpty())
                        <tfoot>
                            @if ($hasPerUnit)
                                <tr class="accounting-fee-plan-table-total">
                                    <th scope="row">Fixed charges subtotal</th>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents($fixedCents) }}</td>
                                </tr>
                                <tr class="accounting-fee-plan-table-total">
                                    <th scope="row">Per-unit tuition rate</th>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents($perUnitCents) }} / unit</td>
                                </tr>
                            @else
                                <tr class="accounting-fee-plan-table-total">
                                    <th scope="row">Total term charges</th>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::money($totalCharges) }}</td>
                                </tr>
                            @endif
                        </tfoot>
                    @endif
                </x-data-table>
            </section>

            <section class="accounting-fee-plan-panel tala-task-surface" aria-labelledby="fee-plan-payments">
                <div class="accounting-fee-plan-panel__header">
                    <h2 id="fee-plan-payments">Payment schedule</h2>
                </div>
                <ol class="accounting-fee-plan-payments">
                    @forelse ($plan->obligations as $payment)
                        @php
                            $dueAt = $payment->due_at?->timezone(config('app.display_timezone', 'Asia/Manila'));
                            $paymentAmountLabel = match ($payment->allocation_mode) {
                                \App\Models\FeePlanObligation::AllocationPercentage => rtrim(rtrim(number_format((float) ($payment->percentage ?? 0), 2, '.', ''), '0'), '.').'% of remaining balance',
                                \App\Models\FeePlanObligation::AllocationBalance => 'Remaining balance',
                                default => \App\Actions\Finance\AccountingDisplay::money($payment->amount),
                            };
                        @endphp
                        <li @class(['is-enrollment-required' => $payment->required_for_enrollment])>
                            <x-public-date-leaf :date="$dueAt" month-format="M" class="calendar-leaf--compact" />
                            <div class="accounting-fee-plan-payment-description">
                                <div class="accounting-fee-plan-payment-title">
                                    <h3>{{ $payment->label }}</h3>
                                    @if ($payment->required_for_enrollment)
                                        <span class="accounting-fee-plan-required accounting-fee-plan-required-pill">Required for enrollment</span>
                                    @endif
                                </div>
                                @if ($dueAt)
                                    <p>{{ \App\Actions\Finance\AccountingDisplay::dateTime($payment->due_at) }}</p>
                                @else
                                    <p>Payment date not recorded.</p>
                                @endif
                            </div>
                            <strong class="accounting-fee-plan-payment-amount">{{ $paymentAmountLabel }}</strong>
                        </li>
                    @empty
                        <li class="accounting-fee-plan-empty">{{ $draft ? 'No payment dates recorded. Edit the draft to add payments.' : 'No payment dates are recorded for this plan.' }}</li>
                    @endforelse
                </ol>
            </section>
        </div>

        @if (($hasPerUnit || $hasScopedCharges) && $yearBreakdowns !== [])
            <section class="accounting-fee-plan-panel accounting-fee-plan-full-band tala-task-surface" aria-labelledby="fee-plan-year-levels">
                <div class="accounting-fee-plan-panel__header">
                    <h2 id="fee-plan-year-levels">Curriculum unit breakdown by year level</h2>
                    <span class="accounting-fee-plan-meta">Estimated per year level</span>
                </div>
                <x-data-table label="Curriculum unit breakdown by year level" class="accounting-fee-plan-table-wrap">
                    <thead>
                        <tr>
                            <th scope="col">Year level</th>
                            <th scope="col" class="tala-data-table-number">Curriculum units</th>
                            <th scope="col" class="tala-data-table-number">Per-unit charges</th>
                            <th scope="col" class="tala-data-table-number">Fixed charges</th>
                            <th scope="col" class="tala-data-table-number">Estimated total</th>
                            <th scope="col">Payment schedule</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($yearBreakdowns as $row)
                            @php
                                $noUnits = ($row['missing_curriculum'] ?? false) || (float) ($row['units'] ?? 0) <= 0;
                                $scopeMeta = collect([$row['batch_label'] ?? null, $row['curriculum_name'] ?? null])->filter()->unique()->implode(' · ');
                                $hasNewEntrantDiff = (bool) ($row['has_new_entrant_difference'] ?? false);
                                $newEntrant = is_array($row['new_entrant'] ?? null) ? $row['new_entrant'] : null;
                                $formatSchedule = static fn (array $obligations): string => collect($obligations)
                                    ->map(fn (array $obligation): string => ($obligation['label'] ?? 'Payment').': '.\App\Actions\Finance\AccountingDisplay::money($obligation['amount'] ?? '0.00'))
                                    ->implode(' · ');
                                $continuingSchedule = $formatSchedule($row['obligations'] ?? []);
                                $newEntrantSchedule = $newEntrant !== null ? $formatSchedule($newEntrant['obligations'] ?? []) : '';
                            @endphp
                            @if ($hasNewEntrantDiff && $newEntrant !== null)
                                <tr>
                                    <th scope="row">
                                        {{ $row['year_label'] }} · New entrant
                                        @if ($scopeMeta !== '')
                                            <span class="tala-data-table-secondary">{{ $scopeMeta }}</span>
                                        @endif
                                    </th>
                                    <td class="tala-data-table-number">
                                        @if ($noUnits)
                                            <span class="accounting-fee-plan-meta">0 units encoded</span>
                                        @else
                                            {{ $row['units_label'] }}
                                        @endif
                                    </td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['per_unit_cents']) }}</td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['fixed_cents']) }}</td>
                                    <td class="tala-data-table-number"><strong>{{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['total_cents']) }}</strong></td>
                                    <td>{{ $newEntrantSchedule !== '' ? $newEntrantSchedule : '—' }}</td>
                                </tr>
                                <tr>
                                    <th scope="row">
                                        {{ $row['year_label'] }} · Continuing
                                        @if ($scopeMeta !== '')
                                            <span class="tala-data-table-secondary">{{ $scopeMeta }}</span>
                                        @endif
                                    </th>
                                    <td class="tala-data-table-number">
                                        @if ($noUnits)
                                            <span class="accounting-fee-plan-meta">0 units encoded</span>
                                        @else
                                            {{ $row['units_label'] }}
                                        @endif
                                    </td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['per_unit_cents']) }}</td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['fixed_cents']) }}</td>
                                    <td class="tala-data-table-number"><strong>{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}</strong></td>
                                    <td>{{ $continuingSchedule !== '' ? $continuingSchedule : '—' }}</td>
                                </tr>
                            @else
                                <tr>
                                    <th scope="row">
                                        {{ $row['year_label'] }}
                                        @if ($scopeMeta !== '')
                                            <span class="tala-data-table-secondary">{{ $scopeMeta }}</span>
                                        @endif
                                    </th>
                                    <td class="tala-data-table-number">
                                        @if ($noUnits)
                                            <span class="accounting-fee-plan-meta">0 units encoded</span>
                                        @else
                                            {{ $row['units_label'] }}
                                        @endif
                                    </td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['per_unit_cents']) }}</td>
                                    <td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['fixed_cents']) }}</td>
                                    <td class="tala-data-table-number"><strong>{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}</strong></td>
                                    <td>{{ $continuingSchedule !== '' ? $continuingSchedule : '—' }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </x-data-table>
                <p class="accounting-fee-plan-meta">Individual assessments compute tuition from each student’s actual enrolled units (irregular or overload loads adjust automatically) and apply only charges matching the student’s year level and entrant cohort.</p>
            </section>
        @endif

        <div class="accounting-fee-plan-meta-grid" aria-label="Publication details and plan history">
            @if (! $draft)
                <section class="accounting-fee-plan-panel accounting-fee-plan-approval tala-task-surface" aria-labelledby="fee-plan-approval">
                    <h2 id="fee-plan-approval">Publication details</h2>
                    <dl class="accounting-fee-plan-kv">
                        <div>
                            <dt>Published by</dt>
                            <dd>{{ $plan->publisher?->getFilamentName() ?? 'Accounting' }}</dd>
                        </div>
                        <div>
                            <dt>Published on</dt>
                            <dd>{{ $plan->published_at ? \App\Actions\Finance\AccountingDisplay::dateTime($plan->published_at) : 'Not recorded' }}</dd>
                        </div>
                        @if (filled($plan->authority_reference))
                            <div>
                                <dt>Approval note / memo</dt>
                                <dd>{{ $plan->authority_reference }}</dd>
                            </div>
                        @endif
                        @if ($plan->authority_date)
                            <div>
                                <dt>Approved on</dt>
                                <dd>{{ \App\Actions\Finance\AccountingDisplay::dateTime($plan->authority_date, 'M j, Y') }}</dd>
                            </div>
                        @endif
                        @if (filled($plan->no_payment_required_authority_reference))
                            <div>
                                <dt>Zero-payment approval</dt>
                                <dd>{{ $plan->no_payment_required_authority_reference }}</dd>
                            </div>
                        @endif
                    </dl>
                </section>
            @endif

            <section @class([
                'accounting-fee-plan-panel tala-task-surface',
                'accounting-fee-plan-full-band' => $draft,
            ]) aria-labelledby="fee-plan-versions-heading">
                <div class="accounting-fee-plan-panel__header">
                    <h2 id="fee-plan-versions-heading">Plan history</h2>
                    <span class="accounting-fee-plan-meta">{{ $versions->count() }} {{ str('entry')->plural($versions->count()) }}</span>
                </div>
                <ul class="accounting-fee-plan-versions">
                    @foreach ($versions as $version)
                        @php
                            $versionHeading = match ($version->state) {
                                \App\Models\FeePlan::StatePublished => 'Current',
                                \App\Models\FeePlan::StateDraft => 'Draft',
                                default => 'Past',
                            };
                            $versionDate = $version->published_at
                                ? 'Published '.\App\Actions\Finance\AccountingDisplay::dateTime($version->published_at, 'M j, Y')
                                : ($version->updated_at ? 'Updated '.\App\Actions\Finance\AccountingDisplay::dateTime($version->updated_at, 'M j, Y') : null);
                            $versionHasPerUnit = $version->charges->contains(fn ($c): bool => $c->isPerUnit());
                            $versionChargeLabel = $versionHasPerUnit
                                ? \App\Actions\Finance\AccountingDisplay::cents($calculator->perUnitRateTotalCents($version->charges)).' / unit'
                                : ($version->charges_sum_amount !== null ? \App\Actions\Finance\AccountingDisplay::money($version->charges_sum_amount) : null);
                            $versionMeta = collect([
                                $versionDate ?? 'Saved',
                                $versionChargeLabel,
                            ])->filter()->implode(' · ');
                        @endphp
                        <li @class(['is-current' => $version->id === $plan->id])>
                            @if ($version->id === $plan->id)
                                <div aria-current="page" class="accounting-fee-plan-version-card accounting-fee-plan-version-current">
                                    <div class="accounting-fee-plan-version-card__head">
                                        <strong>{{ $versionHeading }}</strong>
                                        <x-filament::badge size="sm" color="success">Viewing</x-filament::badge>
                                    </div>
                                    <p class="accounting-fee-plan-version-card__meta">{{ $versionMeta }}</p>
                                </div>
                            @else
                                <a class="accounting-fee-plan-version-card" {{ \Filament\Support\generate_href_html(\App\Filament\Resources\FeePlans\FeePlanResource::getUrl('view', ['record' => $version])) }}>
                                    <div class="accounting-fee-plan-version-card__head">
                                        <strong>{{ $versionHeading }}</strong>
                                        <span class="accounting-fee-plan-version-card__open">
                                            <span>Open</span>
                                            <x-filament::icon icon="heroicon-m-chevron-right" />
                                        </span>
                                    </div>
                                    <p class="accounting-fee-plan-version-card__meta">{{ $versionMeta }}</p>
                                </a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>
    </div>
</div>
