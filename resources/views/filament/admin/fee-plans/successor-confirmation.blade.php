@include('filament.admin.fee-plans.styles')
@php
    $hasPerUnit = (bool) ($reviewed['has_per_unit'] ?? false);
    $hasScopedCharges = (bool) ($reviewed['has_scoped_charges'] ?? false);
    $fixedCents = (int) ($reviewed['fixed_total_cents'] ?? 0);
    $perUnitRateCents = (int) ($reviewed['per_unit_rate_cents'] ?? 0);
    $payments = collect($reviewed['payments'] ?? []);
    $paymentCount = (int) ($reviewed['payment_count'] ?? $payments->count());
    $breakdowns = $reviewed['year_level_breakdowns'] ?? [];
    $scopedCharges = collect($reviewed['charges'] ?? [])
        ->filter(fn (array $charge): bool => filled($charge['scope_summary'] ?? null))
        ->values();
    $hasCohortDifferences = collect($breakdowns)->contains(fn (array $row): bool => (bool) ($row['has_new_entrant_difference'] ?? false))
        || collect($breakdowns)->pluck('total_cents')->unique()->count() > 1
        || collect($breakdowns)->pluck('fixed_cents')->unique()->count() > 1;

    $summaryChargesText = $hasPerUnit
        ? \App\Actions\Finance\AccountingDisplay::cents($perUnitRateCents).' / unit'.($fixedCents > 0 ? ' + '.\App\Actions\Finance\AccountingDisplay::cents($fixedCents).' fixed' : '')
        : \App\Actions\Finance\AccountingDisplay::money($reviewed['total'] ?? 0);

    $enrollmentObligation = $payments->firstWhere('required_for_enrollment', true);
    $summaryEnrollmentText = \App\Actions\Finance\AccountingDisplay::money($reviewed['enrollment_payment'] ?? 0);
    if (is_array($enrollmentObligation)) {
        $mode = $enrollmentObligation['allocation_mode'] ?? \App\Models\FeePlanObligation::AllocationFixed;
        $summaryEnrollmentText = match ($mode) {
            \App\Models\FeePlanObligation::AllocationPercentage => rtrim(rtrim(number_format((float) ($enrollmentObligation['percentage'] ?? 0), 2, '.', ''), '0'), '.').'% of remaining balance',
            \App\Models\FeePlanObligation::AllocationBalance => $paymentCount === 1 ? '100% of assessed total' : 'Remaining balance',
            default => \App\Actions\Finance\AccountingDisplay::money($reviewed['enrollment_payment'] ?? ($enrollmentObligation['amount'] ?? 0)),
        };
    }
@endphp
<div class="accounting-fee-plan-confirmation">
    <div class="accounting-fee-plan-confirmation__header">
        <h3>{{ $reviewed['program'] }}</h3>
        <p class="accounting-fee-plan-meta">{{ $reviewed['term'] }} · Current plan published {{ \App\Actions\Finance\AccountingDisplay::dateTime($reviewed['published_at'] ?? null, 'M j, Y', 'date unavailable') }}</p>
    </div>

    @if (($reviewed['charges_locked'] ?? false) && filled($reviewed['charge_lock_notice'] ?? null))
        @include('filament.admin.fee-plans.charge-lock-notice', ['notice' => $reviewed['charge_lock_notice']])
    @endif

    <div class="accounting-plan-confirmation__grid">
        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>Copied plan summary</h4>
            </div>
            <dl>
                <div>
                    <dt>{{ $hasPerUnit ? 'Fee structure' : 'Total charges' }}</dt>
                    <dd>{{ $summaryChargesText }}</dd>
                </div>
                <div>
                    <dt>Enrollment payment</dt>
                    <dd>{{ $summaryEnrollmentText }}</dd>
                </div>
                <div>
                    <dt>Scheduled payments</dt>
                    <dd>{{ $paymentCount }}</dd>
                </div>
                @if ($hasScopedCharges && $scopedCharges->isNotEmpty())
                    <div>
                        <dt>Scoped charges</dt>
                        <dd>{{ $scopedCharges->map(fn (array $charge): string => $charge['label'].' ('.$charge['scope_summary'].')')->implode(' · ') }}</dd>
                    </div>
                @endif
            </dl>
        </div>

        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>What copying does</h4>
            </div>
            <div class="accounting-fee-plan-confirmation__notes">
                @if ($reviewed['charges_locked'] ?? false)
                    <p>The new draft preserves all tuition and fee charges unchanged. Only payment due dates may be updated before publishing.</p>
                @else
                    <p>The new draft copies these charges and payment dates. This plan stays current until the draft is approved and published.</p>
                @endif
                <p>Existing assessments and payments stay unchanged.</p>
                @if (filled($reviewed['authority_reference'] ?? null))
                    <p class="accounting-fee-plan-meta">Current approval: {{ $reviewed['authority_reference'] }}</p>
                @endif
            </div>
        </div>
    </div>

    @if (($hasPerUnit || $hasCohortDifferences) && $breakdowns !== [])
        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>Estimated assessment by year level</h4>
                <span class="accounting-fee-plan-meta">{{ $hasPerUnit ? 'Based on curriculum units and payment schedule' : 'Based on scoped charges and payment schedule' }}</span>
            </div>
            <dl>
                @foreach ($breakdowns as $row)
                    @php
                        $noUnits = ($row['missing_curriculum'] ?? false) || (float) ($row['units'] ?? 0) <= 0;
                        $hasNewEntrantDiff = (bool) ($row['has_new_entrant_difference'] ?? false);
                        $newEntrant = is_array($row['new_entrant'] ?? null) ? $row['new_entrant'] : null;
                        $formatSchedule = static fn (array $obligations): string => collect($obligations)
                            ->map(fn (array $obligation): string => ($obligation['label'] ?? 'Payment').': '.\App\Actions\Finance\AccountingDisplay::money($obligation['amount'] ?? '0.00'))
                            ->implode(' · ');
                        $continuingSchedule = $formatSchedule($row['obligations'] ?? []);
                        $newEntrantSchedule = $newEntrant !== null ? $formatSchedule($newEntrant['obligations'] ?? []) : '';
                    @endphp
                    <div>
                        <dt>
                            <span>{{ $row['year_label'] }}@if (filled($row['batch_label'] ?? null)) · {{ $row['batch_label'] }}@endif</span>
                            <span class="accounting-fee-plan-meta">
                                @if ($noUnits)
                                    0 curriculum units encoded for this term type
                                @else
                                    {{ $row['units_label'] }} ({{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['per_unit_cents']) }} per-unit + {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['fixed_cents']) }} fixed)
                                @endif
                            </span>
                            @if ($hasNewEntrantDiff && $newEntrant !== null)
                                <span class="accounting-fee-plan-meta">New entrant: {{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['total_cents']) }}@if ($newEntrantSchedule !== '') ({{ $newEntrantSchedule }})@endif</span>
                                <span class="accounting-fee-plan-meta">Continuing: {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}@if ($continuingSchedule !== '') ({{ $continuingSchedule }})@endif</span>
                            @elseif ($continuingSchedule !== '')
                                <span class="accounting-fee-plan-meta">{{ $continuingSchedule }}</span>
                            @endif
                        </dt>
                        <dd>
                            @if ($hasNewEntrantDiff && $newEntrant !== null)
                                {{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['total_cents']) }} (new) / {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }} (cont.)
                            @else
                                {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @endif
</div>
