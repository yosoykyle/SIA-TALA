{{-- Compact read-only reason banner when Step 1 (document upload) is not needed. --}}
@php
    $primary = $review['primary'] ?? null;
    $reasons = $review['reasons'] ?? [];
    $origins = $review['failure_origins'] ?? [];
@endphp
<div class="tala-irregular-reason-banner" role="region" aria-label="Irregular enrollment reason">
    <div class="tala-irregular-reason-banner__head">
        <span class="tala-irregular-reason-banner__icon" aria-hidden="true">
            <x-filament::icon icon="heroicon-o-information-circle" />
        </span>
        <div>
            <p class="tala-irregular-reason-banner__title">{{ $review['status_label'] ?? 'Irregular' }}</p>
            @if ($primary !== null)
                <p class="tala-irregular-reason-banner__details">{{ $primary['details'] }}</p>
            @endif
        </div>
    </div>
    @if (count($reasons) > 1)
        <ul class="tala-irregular-reason-banner__extra">
            @foreach (array_slice($reasons, 1) as $extra)
                <li><strong>{{ $extra['label'] }}:</strong> {{ $extra['details'] }}</li>
            @endforeach
        </ul>
    @endif
    @if ($origins !== [])
        <x-irregular-origin-chips :origins="$origins" :limit="3" />
    @endif
</div>
