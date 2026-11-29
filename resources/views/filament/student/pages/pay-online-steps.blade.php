@php
    $resolvedDisplay = is_array($display ?? null) ? $display : [];
    $electronicCount = count(is_array($resolvedDisplay['electronicChannels'] ?? null) ? $resolvedDisplay['electronicChannels'] : []);
    $badgeText = $electronicCount > 0
        ? $electronicCount.' '.\Illuminate\Support\Str::plural('account', $electronicCount)
        : 'Instructions';
@endphp

<x-supporting-details
    inset
    icon="heroicon-o-credit-card"
    summary="How to pay & school accounts"
    description="Copy school bank transfer or e-wallet account numbers before uploading"
    :badge="$badgeText"
    class="tala-pay-modal-guide"
>
    <section class="tala-pay-steps" aria-labelledby="pay-online-steps-heading">
        <h3 id="pay-online-steps-heading" class="tala-pay-steps__heading">How manual online payment works</h3>
        <ol class="tala-pay-steps__list tala-pay-steps__list--clean">
            <li>
                <span><strong>1. Send payment via an approved school channel below</strong> — Transfer using Bank Transfer or E-Wallet.</span>
            </li>
            <li>
                <span><strong>2. Enter payment details and upload your receipt</strong> — Attach your PDF, JPG, or PNG receipt below.</span>
            </li>
            <li>
                <span><strong>3. Wait for Accounting verification</strong> — Accounting verifies your transfer manually before your balance updates.</span>
            </li>
        </ol>
    </section>

    @include('filament.student.pages.how-to-pay', [
        'display' => $resolvedDisplay,
        'channels' => $channels ?? [],
        'variant' => 'compact',
        'compact' => true,
        'hideHeader' => true,
    ])
</x-supporting-details>
