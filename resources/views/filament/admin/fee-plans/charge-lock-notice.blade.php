@if (filled($notice ?? null))
    @php
        $parts = explode(' Legal basis: ', (string) $notice, 2);
        $summaryText = $parts[0] ?? (string) $notice;
        $legalBasis = $parts[1] ?? null;
    @endphp
    <x-tala-access-alert
        variant="warning"
        title="Charges locked for this ongoing term"
    >
        <p>{{ $summaryText }}</p>
        @if (filled($legalBasis))
            <p class="accounting-lock-citation">Legal basis: {{ $legalBasis }}</p>
        @endif
    </x-tala-access-alert>
@endif
