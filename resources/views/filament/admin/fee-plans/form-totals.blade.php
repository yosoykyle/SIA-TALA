@php
    $variable = $isVariable ?? false;
    $balanced = ! $variable && $chargeTotal !== null && $paymentTotal !== null && $chargeTotal === $paymentTotal;
    $unbalanced = ! $variable && $chargeTotal !== null && $paymentTotal !== null && ! $balanced;
    $statusReady = $variable ? ($scheduleReady ?? false) : $balanced;
    $statusUnready = $variable ? ! ($scheduleReady ?? false) : $unbalanced;
    $estimatedRows = collect($breakdowns ?? [])->filter(fn (array $row): bool => ! ($row['missing_curriculum'] ?? false) && (float) ($row['units'] ?? 0) > 0)->values();
@endphp
<div @class([
    'tala-live-totals',
    'accounting-fee-plan-form-totals',
    'is-balanced' => $statusReady,
    'is-unbalanced' => $statusUnready,
]) role="status" aria-live="polite">
    @if ($variable)
        <dl>
            <div>
                <dt>Fixed charges</dt>
                <dd @class(['is-empty' => ($fixedChargesCents ?? null) === null])>
                    {{ ($fixedChargesCents ?? null) === null ? 'Enter amounts' : \App\Actions\Finance\AccountingDisplay::cents((int) $fixedChargesCents) }}
                </dd>
            </div>
            <div>
                <dt>Per-unit rate</dt>
                <dd @class(['is-empty' => ($perUnitRateCents ?? null) === null || (int) ($perUnitRateCents ?? 0) === 0])>
                    @if (($perUnitRateCents ?? null) === null)
                        Enter rate
                    @elseif ((int) $perUnitRateCents === 0)
                        None
                    @else
                        {{ \App\Actions\Finance\AccountingDisplay::cents((int) $perUnitRateCents) }} / unit
                    @endif
                </dd>
            </div>
        </dl>
        @if ($estimatedRows->isNotEmpty())
            <p class="accounting-fee-plan-meta tala-form-totals__estimates">
                Estimated year-level totals:
                {{ $estimatedRows->map(fn (array $row): string => $row['year_label'].': '.\App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']))->implode(' · ') }}
            </p>
        @endif
        @if (filled($scheduleMessage ?? null))
            <p @class([
                'accounting-fee-plan-form-totals__status',
                'is-balanced' => $statusReady,
                'is-unbalanced' => $statusUnready,
            ])>
                <x-filament::icon :icon="$statusReady ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" aria-hidden="true" />
                <span>{{ $scheduleMessage }}</span>
            </p>
        @endif
    @else
        <dl>
            <div>
                <dt>Total charges</dt>
                <dd @class(['is-empty' => $chargeTotal === null])>{{ $chargeTotal === null ? 'Enter amounts' : \App\Actions\Finance\AccountingDisplay::cents($chargeTotal) }}</dd>
            </div>
            <div>
                <dt>Total payments</dt>
                <dd @class(['is-empty' => $paymentTotal === null])>{{ $paymentTotal === null ? 'Enter amounts' : \App\Actions\Finance\AccountingDisplay::cents($paymentTotal) }}</dd>
            </div>
        </dl>
        @if ($chargeTotal !== null && $paymentTotal !== null)
            <p @class([
                'accounting-fee-plan-form-totals__status',
                'is-balanced' => $balanced,
                'is-unbalanced' => $unbalanced,
            ])>
                <x-filament::icon :icon="$balanced ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" aria-hidden="true" />
                <span>{{ $balanced ? 'Amounts match' : 'Charges and payment dates must add up to the same total. Difference: '.\App\Actions\Finance\AccountingDisplay::cents(abs($chargeTotal - $paymentTotal)) }}</span>
            </p>
        @endif
    @endif
</div>
