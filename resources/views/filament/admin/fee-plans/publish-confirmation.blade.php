@include('filament.admin.fee-plans.styles')
@php
    $hasPerUnit = (bool) ($reviewed['has_per_unit'] ?? false);
    $fixedCents = (int) ($reviewed['fixed_total_cents'] ?? 0);
    $perUnitRateCents = (int) ($reviewed['per_unit_rate_cents'] ?? 0);
    $payments = collect($reviewed['payments'] ?? []);
    $paymentCount = $payments->count();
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
    $retainedAccounts = (int) ($reviewed['retained_accounts'] ?? 0);
@endphp
<div class="accounting-fee-plan-confirmation accounting-fee-plan-publish">
    <div class="accounting-fee-plan-confirmation__header">
        <h3>{{ $reviewed['program'] }}</h3>
        <p class="accounting-fee-plan-meta">{{ $reviewed['term'] }}</p>
    </div>

    <div class="accounting-fee-plan-confirmation__group">
        <div class="accounting-fee-plan-confirmation__group-head">
            <h4>Plan summary</h4>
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
        <p>@if (($reviewed['predecessor_version'] ?? null) !== null)After publication, this draft becomes current for new assessments. {{ $retainedAccounts }} existing {{ str('account')->plural($retainedAccounts) }} keep their recorded assessments.@else This plan becomes current for new assessments for this program and term after publication.@endif Waiting regular students for this program and term are automatically assessed on publication using each student’s actual enrolled units.</p>
        <p>Published plans cannot be edited. Review charges and due dates on the page behind this dialog before confirming.</p>
    </div>
</div>
