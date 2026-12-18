@props([
    'code' => '',
    'title' => '',
    'units' => '0.00',
    'flag' => null,
])
<div class="tala-crediting-row__subject">
    <div class="tala-crediting-row__meta">
        <span class="tala-crediting-row__code">{{ $code }}</span>
        <span class="tala-crediting-row__units tala-tabular-nums">{{ (float) $units }} {{ (float) $units === 1.0 ? 'unit' : 'units' }}</span>
        @if (filled($flag))
            <span class="tala-crediting-row__flag">{{ $flag }}</span>
        @endif
    </div>
    <p class="tala-crediting-row__title">{{ $title }}</p>
</div>
