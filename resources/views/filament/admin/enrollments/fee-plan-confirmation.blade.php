<div class="accounting-plan-confirmation">
    <div class="tala-context-inset">
        <p><strong>{{ \App\Actions\Finance\AccountingDisplay::learnerName($case) }}</strong></p>
        <p>{{ $case->currentProposalVersion?->curriculumVersion?->program?->name ?? \App\Actions\Finance\AccountingDisplay::learnerProgram($case) }} · {{ $case->term?->label }}</p>
    </div>
    @if ($plan)
        @php
            $calculator = app(\App\Actions\Finance\FeePlanCalculator::class);
            $money = app(\App\Support\DecimalMoney::class);
            $proposalUnits = $units ?? (float) ($case->currentProposalVersion?->items->sum('units_snapshot') ?? 0);
            $hasScopedCharges = $calculator->hasScopedCharges($plan->charges);
            $chargesList = (! $hasScopedCharges && isset($materializedCharges))
                ? $materializedCharges
                : $calculator->materializeChargesForEnrollment($plan->charges, $case, $proposalUnits);
            $resolvedTotalCents = (! $hasScopedCharges && isset($totalCents))
                ? $totalCents
                : collect($chargesList)->sum(fn (array $row): int => $money->toCents($row['amount']));
            $obligationsList = (! $hasScopedCharges && isset($materializedObligations))
                ? $materializedObligations
                : $calculator->materializeObligationsForTotal($plan->obligations->sortBy('sequence'), $resolvedTotalCents);
            $planHasPerUnit = $plan->hasPerUnitCharges();
            $unitsFormatted = $calculator->formatUnitCount($proposalUnits);
        @endphp
        <p class="accounting-plan-reference">
            Standard fee plan
            @if ($planHasPerUnit)
                · Computed for {{ $unitsFormatted }} {{ $unitsFormatted === '1' ? 'unit' : 'units' }}
            @endif
            {{ $plan->published_at ? ' · Updated '.\App\Actions\Finance\AccountingDisplay::date($plan->published_at) : '' }}
        </p>
        <div class="accounting-plan-confirmation__grid">
            <section class="tala-context-inset" aria-labelledby="confirmed-plan-charges">
                <h3 id="confirmed-plan-charges">Charges</h3>
                <dl>
                    @foreach ($chargesList as $charge)
                        <div>
                            <dt>{{ $charge['label'] }}</dt>
                            <dd>{{ \App\Actions\Finance\AccountingDisplay::money($charge['amount']) }}</dd>
                        </div>
                    @endforeach
                    <div class="is-total">
                        <dt><strong>Total assessment</strong></dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::cents((int) $resolvedTotalCents) }}</dd>
                    </div>
                </dl>
            </section>
            <section class="tala-context-inset" aria-labelledby="confirmed-plan-payments">
                <h3 id="confirmed-plan-payments">Payment dates</h3>
                <dl>
                    @foreach ($obligationsList as $obligation)
                        @php
                            $mode = $obligation['allocation_mode'] ?? \App\Models\FeePlanObligation::AllocationFixed;
                            $allocationNote = match ($mode) {
                                \App\Models\FeePlanObligation::AllocationPercentage => rtrim(rtrim(number_format((float) ($obligation['percentage'] ?? 0), 2, '.', ''), '0'), '.').'% of remaining balance',
                                \App\Models\FeePlanObligation::AllocationBalance => 'Remaining balance',
                                default => null,
                            };
                        @endphp
                        <div>
                            <dt>
                                {{ $obligation['label'] }}
                                <span>
                                    Due {{ \App\Actions\Finance\AccountingDisplay::dateTime($obligation['due_at'] ?? null) }}
                                    @if ($allocationNote !== null)
                                        · {{ $allocationNote }}
                                    @endif
                                </span>
                            </dt>
                            <dd>{{ \App\Actions\Finance\AccountingDisplay::money($obligation['amount']) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        </div>
        @if (filled($plan->authority_reference) || $plan->authority_date)
            <p class="accounting-plan-reference">Approval note: {{ collect([$plan->authority_reference, $plan->authority_date ? \App\Actions\Finance\AccountingDisplay::date($plan->authority_date) : null])->filter()->implode(' · ') }}</p>
        @endif
        <p>{{ $planHasPerUnit ? 'This records the computed tuition and fixed charges for this student’s current units. Ready initial subjects will be sent to the learner for confirmation.' : 'This records the plan exactly. Ready initial subjects will be sent to the learner for confirmation.' }}</p>
    @else
        <x-tala-access-alert variant="warning">
            <p>The selected plan is unavailable. Close this dialog and review the current Fee Plan.</p>
        </x-tala-access-alert>
    @endif
</div>
