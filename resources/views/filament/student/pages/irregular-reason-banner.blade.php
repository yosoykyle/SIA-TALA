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
        @php
            $visibleOrigins = array_slice($origins, 0, 3);
            $hiddenOrigins = array_slice($origins, 3);
        @endphp
        <div x-data="{ showAllOrigins: false }">
            <div class="tala-irregular-reason-banner__origins">
                @foreach ($visibleOrigins as $origin)
                    <span class="tala-irregular-origin-chip">{{ $origin['course_code'] }} · {{ $origin['label'] }}</span>
                @endforeach
                @foreach ($hiddenOrigins as $origin)
                    <span class="tala-irregular-origin-chip" x-show="showAllOrigins" x-cloak>{{ $origin['course_code'] }} · {{ $origin['label'] }}</span>
                @endforeach
                @if ($hiddenOrigins !== [])
                    <button
                        type="button"
                        class="tala-irregular-origin-chip cursor-pointer font-semibold"
                        x-on:click="showAllOrigins = !showAllOrigins"
                        x-bind:aria-expanded="showAllOrigins.toString()"
                        x-text="showAllOrigins ? 'Show fewer' : '+{{ count($hiddenOrigins) }} more'"
                    >+{{ count($hiddenOrigins) }} more</button>
                @endif
            </div>
        </div>
    @endif
</div>
