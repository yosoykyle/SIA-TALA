{{-- Sticky live unit meter and instant validation banner pinned above the subject picker. --}}
@php
    $selectedUnitsText = $selectedUnitsLabel;
    $maxUnitsText = $maxUnitsLabel;
    $hasAlerts = $alerts !== [];
    $isOverLimit = (bool) ($overUnitLimit ?? false);
    $unitPercent = $maxUnits !== null && $maxUnits > 0
        ? min(100, (int) round(($selectedUnits / $maxUnits) * 100))
        : ($selectedUnits > 0 ? 100 : 0);
@endphp
<div
    @class([
        'tala-irregular-live-banner',
        'tala-irregular-live-banner--danger' => $hasAlerts,
        'tala-irregular-live-banner--ready' => ! $hasAlerts && $subjectCount > 0,
    ])
    role="{{ $hasAlerts ? 'alert' : 'status' }}"
    aria-live="polite"
>
    <div class="tala-irregular-live-banner__meter">
        <div class="tala-irregular-live-banner__counts">
            <strong class="tala-tabular-nums">{{ $meterLabel }}</strong>
            <span class="tala-irregular-live-banner__subjects tala-tabular-nums">{{ $subjectCount }} {{ \Illuminate\Support\Str::plural('subject', $subjectCount) }}</span>
        </div>
        @if ($maxUnits !== null)
            <div class="tala-irregular-live-banner__bar" aria-hidden="true">
                <span @class(['is-over' => $isOverLimit]) style="inline-size: {{ $unitPercent }}%"></span>
            </div>
        @endif
    </div>

    @if ($hasAlerts)
        <ul class="tala-irregular-live-banner__alerts">
            @foreach ($alerts as $alert)
                <li>
                    <x-filament::icon icon="heroicon-m-exclamation-triangle" class="tala-irregular-live-banner__alert-icon" aria-hidden="true" />
                    <span>{{ $alert }}</span>
                </li>
            @endforeach
        </ul>
    @elseif ($subjectCount === 0)
        <p class="tala-irregular-live-banner__hint">Select at least one class below to build your irregular load.</p>
    @else
        <p class="tala-irregular-live-banner__hint tala-irregular-live-banner__hint--ok">
            <x-filament::icon icon="heroicon-m-check-circle" class="tala-irregular-live-banner__ok-icon" aria-hidden="true" />
            <span>No schedule clashes, duplicate subjects, or unit limit issues detected.</span>
        </p>
    @endif
</div>
