@include('filament.admin.fee-plans.styles')
@php
    $hasPerUnit = (bool) ($reviewed['has_per_unit'] ?? false);
    $fixedCents = (int) ($reviewed['fixed_total_cents'] ?? 0);
    $perUnitRateCents = (int) ($reviewed['per_unit_rate_cents'] ?? 0);
    $payments = collect($reviewed['payments'] ?? []);
    $paymentCount = (int) ($reviewed['payment_count'] ?? $payments->count());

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
                <dd>{{ $paymentCount }} {{ str('installment')->plural($paymentCount) }}</dd>
            </div>
        </dl>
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
