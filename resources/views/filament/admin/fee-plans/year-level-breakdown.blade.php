@php
    $hasValidScope = $hasScope ?? false;
    $rows = $breakdowns ?? [];
    $showPerUnit = $hasPerUnit ?? false;
    $showScoped = $hasScopedCharges ?? false;
@endphp
<div class="tala-context-inset tala-breakdown-panel" aria-live="polite">
    <div class="tala-breakdown-panel__head">
        <strong class="tala-breakdown-panel__title">Curriculum unit breakdown by year level</strong>
        <span class="accounting-fee-plan-meta">
            @if ($showPerUnit)
                Estimated totals using each year level’s curriculum units
            @elseif ($showScoped)
                Estimated totals and payment schedule per year level
            @else
                Curriculum units for the selected program and term
            @endif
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
                    $hasNewEntrantDiff = (bool) ($row['has_new_entrant_difference'] ?? false);
                    $newEntrant = is_array($row['new_entrant'] ?? null) ? $row['new_entrant'] : null;
                    $formatSchedule = static fn (array $obligations): string => collect($obligations)
                        ->map(fn (array $obligation): string => ($obligation['label'] ?? 'Payment').': '.\App\Actions\Finance\AccountingDisplay::money($obligation['amount'] ?? '0.00'))
                        ->implode(' · ');
                    $continuingSchedule = $formatSchedule($row['obligations'] ?? []);
                    $newEntrantSchedule = $newEntrant !== null ? $formatSchedule($newEntrant['obligations'] ?? []) : '';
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
                            @if ($noUnitsEncoded && $showPerUnit)
                                0 curriculum units encoded for this term type (draft save still allowed)
                            @elseif ($showPerUnit)
                                {{ $row['units_label'] }} × {{ \App\Actions\Finance\AccountingDisplay::cents((int) ($row['per_unit_cents'] > 0 && (float) $row['units'] > 0 ? round($row['per_unit_cents'] / (float) $row['units']) : 0)) }} = {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['per_unit_cents']) }}
                                @if ((int) ($row['fixed_cents'] ?? 0) > 0)
                                    + {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['fixed_cents']) }} fixed
                                @endif
                            @elseif ($noUnitsEncoded)
                                0 curriculum units encoded for this term type (draft save still allowed)
                            @else
                                {{ $row['units_label'] }}
                            @endif
                        </span>
                        @if ($hasNewEntrantDiff && $newEntrant !== null)
                            <span class="accounting-fee-plan-meta tala-breakdown-card__formula">
                                <strong>New entrant:</strong> {{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['total_cents']) }}@if ($newEntrantSchedule !== '') ({{ $newEntrantSchedule }})@endif
                            </span>
                            <span class="accounting-fee-plan-meta tala-breakdown-card__formula">
                                <strong>Continuing:</strong> {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}@if ($continuingSchedule !== '') ({{ $continuingSchedule }})@endif
                            </span>
                        @elseif ($continuingSchedule !== '')
                            <span class="accounting-fee-plan-meta tala-breakdown-card__formula">
                                Schedule: {{ $continuingSchedule }}
                            </span>
                        @endif
                    </div>
                    <strong class="tala-breakdown-card__total">
                        @if ($hasNewEntrantDiff && $newEntrant !== null)
                            New: {{ \App\Actions\Finance\AccountingDisplay::cents((int) $newEntrant['total_cents']) }} · Cont: {{ \App\Actions\Finance\AccountingDisplay::cents((int) $row['total_cents']) }}
                        @elseif ($noUnitsEncoded && $showPerUnit)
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
