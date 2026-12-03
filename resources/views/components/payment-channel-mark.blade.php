@props([
    'provider' => null,
    'channelType' => null,
    'size' => 'md',
])

@php
    $normalizedProvider = strtolower(trim((string) $provider));
    $normalizedType = strtolower(trim((string) $channelType));

    $brand = match (true) {
        str_contains($normalizedProvider, 'gcash') || $normalizedType === 'gcash' || $normalizedType === 'gcash_manual' => 'gcash',
        str_contains($normalizedProvider, 'maya') || str_contains($normalizedProvider, 'paymaya') => 'maya',
        str_contains($normalizedProvider, 'gotyme') || str_contains($normalizedProvider, 'go tyme') => 'gotyme',
        str_contains($normalizedProvider, 'grab') => 'grabpay',
        str_contains($normalizedProvider, 'shopee') => 'shopeepay',
        str_contains($normalizedProvider, 'palawan') => 'palawanpay',
        str_contains($normalizedProvider, 'coins') => 'coinsph',
        str_contains($normalizedProvider, 'land bank') || str_contains($normalizedProvider, 'landbank') || $normalizedProvider === 'lbp' => 'landbank',
        str_contains($normalizedProvider, 'bdo') || str_contains($normalizedProvider, 'banco de oro') => 'bdo',
        str_contains($normalizedProvider, 'bpi') || str_contains($normalizedProvider, 'philippine islands') => 'bpi',
        str_contains($normalizedProvider, 'metrobank') || str_contains($normalizedProvider, 'metropolitan bank') => 'metrobank',
        str_contains($normalizedProvider, 'unionbank') || str_contains($normalizedProvider, 'union bank') || $normalizedProvider === 'ubp' => 'unionbank',
        str_contains($normalizedProvider, 'security bank') || str_contains($normalizedProvider, 'securitybank') || $normalizedProvider === 'sbc' => 'securitybank',
        str_contains($normalizedProvider, 'pnb') || str_contains($normalizedProvider, 'philippine national bank') => 'pnb',
        str_contains($normalizedProvider, 'rcbc') || str_contains($normalizedProvider, 'rizal commercial') => 'rcbc',
        str_contains($normalizedProvider, 'chinabank') || str_contains($normalizedProvider, 'china bank') || $normalizedProvider === 'cbc' => 'chinabank',
        str_contains($normalizedProvider, 'dbp') || str_contains($normalizedProvider, 'development bank') => 'dbp',
        str_contains($normalizedProvider, 'cash') || str_contains($normalizedProvider, 'cashier') || $normalizedType === 'cash' => 'cash',
        in_array($normalizedType, ['bank_transfer', 'bank'], true) => 'bank_fallback',
        in_array($normalizedType, ['e_wallets', 'e_wallet', 'ewallet'], true) => 'ewallet_fallback',
        default => 'ewallet_fallback',
    };

    $category = match ($brand) {
        'cash' => 'cash',
        'landbank', 'bdo', 'bpi', 'metrobank', 'unionbank', 'securitybank', 'pnb', 'rcbc', 'chinabank', 'dbp', 'bank_fallback' => 'bank',
        default => 'ewallet',
    };

    $sizeClass = $size === 'sm' ? 'tala-payment-mark--sm' : 'tala-payment-mark--md';
@endphp

<span
    {{ $attributes->class(['tala-payment-mark', $sizeClass, "tala-payment-mark--{$category}", "tala-payment-mark--{$brand}"]) }}
    aria-hidden="true"
>
    @switch($brand)
        @case('gcash')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <rect x="4.5" y="4" width="9.5" height="16" rx="2" />
                <path d="M8.5 17h1.5" />
                <path d="M16.5 9a3.5 3.5 0 0 1 0 6" />
                <path d="M19 6.75a6.75 6.75 0 0 1 0 10.5" />
            </svg>
            @break

        @case('maya')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M12 3.5 14.6 9.4 20.5 12 14.6 14.6 12 20.5 9.4 14.6 3.5 12 9.4 9.4Z" />
                <circle cx="12" cy="12" r="2" />
            </svg>
            @break

        @case('gotyme')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <rect x="3" y="5.5" width="18" height="13" rx="2.5" />
                <rect x="6.5" y="9" width="4" height="3" rx="0.75" />
                <path d="M14 9.5h3.5" />
                <path d="M6.5 15h6.5" />
            </svg>
            @break

        @case('grabpay')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <rect x="3.5" y="5" width="17" height="14" rx="2.5" />
                <path d="M12.75 8 9.5 12.25h3l-.75 3.75L15 11.75h-3L12.75 8Z" />
            </svg>
            @break

        @case('shopeepay')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M5.5 8.5h13l-1 10.5a1.5 1.5 0 0 1-1.5 1.5H8a1.5 1.5 0 0 1-1.5-1.5L5.5 8.5Z" />
                <path d="M8.75 8.5V7a3.25 3.25 0 0 1 6.5 0v1.5" />
                <path d="M9.75 14.5 11.25 16l3.25-3.5" />
            </svg>
            @break

        @case('palawanpay')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <circle cx="10" cy="14" r="6" />
                <path d="M8 14h4" />
                <path d="M14.25 9.75 20 4" />
                <path d="M15.5 4H20v4.5" />
            </svg>
            @break

        @case('coinsph')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <ellipse cx="14.5" cy="7.5" rx="5" ry="2" />
                <path d="M9.5 7.5v9c0 1.1 2.24 2 5 2s5-.9 5-2v-9" />
                <path d="M9.5 12c0 1.1 2.24 2 5 2s5-.9 5-2" />
                <circle cx="7" cy="15.5" r="3.25" />
            </svg>
            @break

        @case('landbank')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M4 9.5 12 4.5l8 5" />
                <path d="M7 12v5.5M12 12v5.5M17 12v5.5" />
                <path d="M4 19.5h16" />
                <path d="M12 7.25v2" />
            </svg>
            @break

        @case('bdo')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M3.5 9h17L12 4 3.5 9Z" />
                <path d="M6.5 11.5v5.25M10.25 11.5v5.25M13.75 11.5v5.25M17.5 11.5v5.25" />
                <path d="M4.5 17.5h15M3.25 20h17.5" />
            </svg>
            @break

        @case('bpi')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M5 19.5v-8.75a7 7 0 0 1 14 0v8.75" />
                <path d="M3.5 19.5h17" />
                <path d="M9.5 19.5v-5.25a2.5 2.5 0 0 1 5 0v5.25" />
                <path d="M12 6.25V8.5" />
            </svg>
            @break

        @case('metrobank')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M5 19.5V8.25l4-2.25v13.5" />
                <path d="M9 19.5V5.75L15 3.5v16" />
                <path d="M15 19.5V7.75l4 2.25v9.5" />
                <path d="M3.5 19.5h17" />
            </svg>
            @break

        @case('unionbank')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M6 8.5h11.5m0 0-3-3M17.5 8.5l-3 3" />
                <path d="M18 15.5H6.5m0 0 3-3M6.5 15.5l3 3" />
            </svg>
            @break

        @case('securitybank')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M12 3.5 19 6.25v5.25c0 4.4-2.95 7.9-7 9.25-4.05-1.35-7-4.85-7-9.25V6.25L12 3.5Z" />
                <path d="M9.25 12.25 11.25 14.25 15 10.25" />
            </svg>
            @break

        @case('pnb')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M6 4h9l3.5 3.5V19a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1Z" />
                <path d="M15 4v3.5h3.5" />
                <path d="M8.5 12h7M8.5 15.5h4.5" />
            </svg>
            @break

        @case('rcbc')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <rect x="4.5" y="4.5" width="15" height="15" rx="2.5" />
                <circle cx="12" cy="12" r="3.25" />
                <path d="M12 6.75v2M12 15.25v2M6.75 12h2M15.25 12h2" />
            </svg>
            @break

        @case('chinabank')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M8.5 4h7L20 8.5v7L15.5 20h-7L4 15.5v-7L8.5 4Z" />
                <rect x="9.75" y="9.75" width="4.5" height="4.5" rx="0.75" />
            </svg>
            @break

        @case('dbp')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M4 19.5h16" />
                <path d="M6.5 16.5v-3.5M10.25 16.5V10.5M14 16.5v-8.5M17.75 16.5V5.5" />
            </svg>
            @break

        @case('cash')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <rect x="3.5" y="5.5" width="17" height="10" rx="2" />
                <circle cx="12" cy="10.5" r="2.25" />
                <path d="M6.75 10.5h.01M17.25 10.5h.01" />
                <path d="M5 18.75h14" />
            </svg>
            @break

        @case('bank_fallback')
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M4 10h16L12 5 4 10Z" />
                <path d="M7 12.5v5M12 12.5v5M17 12.5v5" />
                <path d="M4 19.5h16" />
            </svg>
            @break

        @default
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="M4 7.5A2 2 0 0 1 6 5.5h11a1.5 1.5 0 0 1 1.5 1.5v1.5H6a2 2 0 0 0-2 2v6.5A2 2 0 0 0 6 19h12.5a1.5 1.5 0 0 0 1.5-1.5v-7a1.5 1.5 0 0 0-1.5-1.5H15" />
                <path d="M15 12.5h4v3h-4a1.5 1.5 0 0 1 0-3Z" />
            </svg>
    @endswitch
</span>
