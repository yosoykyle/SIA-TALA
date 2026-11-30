@php
    $hasValidScope = $hasScope ?? false;
    $rows = $breakdowns ?? [];
    $showPerUnit = $hasPerUnit ?? false;
@endphp
<div class="tala-context-inset tala-breakdown-panel" aria-live="polite">
    <div class="tala-breakdown-panel__head">
        <strong class="tala-breakdown-panel__title">Curriculum unit breakdown by year level</strong>
        <span class="accounting-fee-plan-meta">
            {{ $showPerUnit ? 'Estimated totals using each year level’s curriculum units' : 'Curriculum units for the selected program and term' }}
        </span>
    </div>

    @if (! $hasValidScope)
        <p class="accounting-fee-plan-meta">Select a Program and Term above to preview curriculum units and estimated totals by year level.</p>
    @elseif ($rows === [])
        <p class="accounting-fee-plan-meta">Enter valid charge amounts above to preview year-level totals.</p>
    @else
        <div class="tala-breakdown-grid">
            @foreach ($rows as $row)
                @php
                    $noUnitsEncoded = ($row['missing_curriculum'] ?? false) || (float) ($row['units'] ?? 0) <= 0;
                    $scopeMeta = collect([$row['batch_label'] ?? null, $row['curriculum_name'] ?? null])->filter()->unique()->implode(' · ');
                @endphp
                <div class="tala-breakdown-card">
                    <div class="tala-breakdown-card__info">
                        <span class="tala-breakdown-card__title">
                            {{ $row['year_label'] }}
                            @if ($scopeMeta !== '')
                                <span class="tala-breakdown-card__scope">· {{ $scopeMeta }}</span>
                            @endif
                        </span>
                        <span class="accounting-fee-plan-meta tala-breakdown-card__formula">
                            @if ($noUnitsEncoded)
                                0 curriculum units encoded for this term type (draft save still allowed)
                            @elseif ($showPerUnit)
                                {{ $row['units_label'] }} × {{ \App\Actions\Finance\AccountingDisplay::cents((int) ($row['per_unit_cents'] > 0 && (float) $row['units'] > 0 ? round($row['per_unit_cents'] / (float) $row['units']) : 0)) }} = {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['per_unit_cents']) }}
                                @if ((int) ($row['fixed_cents'] ?? 0) > 0)
                                    + {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['fixed_cents']) }} fixed
                                @endif
                            @else
                                {{ $row['units_label'] }}
                            @endif
                        </span>
                    </div>
                    <strong class="tala-breakdown-card__total">
                        @if ($noUnitsEncoded && $showPerUnit)
                            {{ \App\Actions\Finance\AccountingDisplay::cents((int) ($row['fixed_cents'] ?? 0)) }} fixed
                        @else
                            {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}
                        @endif
                    </strong>
                </div>
            @endforeach
        </div>
    @endif
</div>
