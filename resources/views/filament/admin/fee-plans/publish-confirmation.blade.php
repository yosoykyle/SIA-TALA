@include('filament.admin.fee-plans.styles')
@php
    $hasPerUnit = (bool) ($reviewed['has_per_unit'] ?? false);
    $fixedCents = (int) ($reviewed['fixed_total_cents'] ?? 0);
    $perUnitRateCents = (int) ($reviewed['per_unit_rate_cents'] ?? 0);
    $breakdowns = $reviewed['year_level_breakdowns'] ?? [];
@endphp
<div class="accounting-fee-plan-confirmation accounting-fee-plan-publish">
    <div class="accounting-fee-plan-confirmation__header">
        <h3>{{ $reviewed['program'] }}</h3>
        <p class="accounting-fee-plan-meta">{{ $reviewed['term'] }}</p>
    </div>

    <div class="accounting-plan-confirmation__grid">
        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>Charges</h4>
            </div>
            <dl>
                @foreach ($reviewed['charges'] as $charge)
                    @php
                        $isPerUnit = ($charge['calculation_type'] ?? \App\Models\FeePlanCharge::CalculationFixed) === \App\Models\FeePlanCharge::CalculationPerUnit;
                    @endphp
                    <div>
                        <dt>
                            {{ $charge['label'] }}
                            @if ($isPerUnit)
                                <span class="accounting-fee-plan-meta">Per unit</span>
                            @endif
                        </dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::money($charge['amount']) }}@if ($isPerUnit) / unit @endif</dd>
                    </div>
                @endforeach
                @if ($hasPerUnit)
                    <div class="is-total">
                        <dt>Fixed charges subtotal</dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::cents($fixedCents) }}</dd>
                    </div>
                    <div class="is-total">
                        <dt>Per-unit tuition rate</dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::cents($perUnitRateCents) }} / unit</dd>
                    </div>
                @else
                    <div class="is-total">
                        <dt>Total charges</dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::money($reviewed['total']) }}</dd>
                    </div>
                @endif
            </dl>
        </div>

        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>Payment schedule</h4>
            </div>
            <dl>
                @foreach ($reviewed['payments'] as $payment)
                    @php
                        $mode = $payment['allocation_mode'] ?? \App\Models\FeePlanObligation::AllocationFixed;
                        $paymentAmountLabel = match ($mode) {
                            \App\Models\FeePlanObligation::AllocationPercentage => rtrim(rtrim(number_format((float) ($payment['percentage'] ?? 0), 2, '.', ''), '0'), '.').'% of assessed total',
                            \App\Models\FeePlanObligation::AllocationBalance => 'Remaining balance',
                            default => \App\Actions\Finance\AccountingDisplay::money($payment['amount']),
                        };
                    @endphp
                    <div>
                        <dt>
                            <span class="accounting-fee-plan-confirmation__payment-title">
                                {{ $payment['label'] }}
                                @if ($payment['required_for_enrollment'])
                                    <span class="accounting-fee-plan-required">Required for enrollment</span>
                                @endif
                            </span>
                            <span class="accounting-fee-plan-confirmation__payment-date">{{ \App\Actions\Finance\AccountingDisplay::dateTime($payment['due_at'] ?? null) }}</span>
                        </dt>
                        <dd>{{ $paymentAmountLabel }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </div>

    @if ($hasPerUnit && $breakdowns !== [])
        <div class="accounting-fee-plan-confirmation__group">
            <div class="accounting-fee-plan-confirmation__group-head">
                <h4>Estimated assessment by year level</h4>
                <span class="accounting-fee-plan-meta">Based on curriculum units</span>
            </div>
            <dl>
                @foreach ($breakdowns as $row)
                    @php
                        $noUnits = ($row['missing_curriculum'] ?? false) || (float) ($row['units'] ?? 0) <= 0;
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
                        </dt>
                        <dd>{{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @endif

    <div class="accounting-fee-plan-confirmation__notes">
        <p>@if ($reviewed['predecessor_version'] !== null)After publication, this draft becomes current for new assessments. {{ $reviewed['retained_accounts'] }} existing {{ str('account')->plural($reviewed['retained_accounts']) }} keep their recorded assessments.@else This plan becomes current for new assessments for this program and term after publication.@endif Waiting regular students for this program and term are automatically assessed on publication using each student’s actual enrolled units.</p>
        <p>Published plans cannot be edited. Future changes start from a new draft.</p>
    </div>
</div>
