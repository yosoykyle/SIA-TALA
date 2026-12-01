@props([
    'steps' => [],
    'label' => 'Progress',
])
{{--
    Shared illustrated progress steps (#94). Vertical on phones, a horizontal track from 48rem.
    Each step: ['label' => string, 'status' => completed|current|pending|unavailable, 'icon' => heroicon, 'statusText' => ?string, 'detail' => ?string].
    Reusable for any multi-stage record (admission, enrollment, graduation, requests).
--}}
@php($statusWords = ['completed' => 'Done', 'current' => 'In progress', 'pending' => 'Not yet', 'unavailable' => 'Stopped'])
<ol {{ $attributes->class(['tala-steps']) }} aria-label="{{ $label }}">
    @foreach ($steps as $step)
        @php($statusText = $step['statusText'] ?? $statusWords[$step['status']] ?? '')
        <li @class(['tala-steps__item', 'tala-steps__item--'.$step['status']]) @if ($step['status'] === 'current') aria-current="step" @endif>
            <span class="tala-steps__art" aria-hidden="true">
                <x-filament::icon :icon="$step['status'] === 'completed' ? 'heroicon-m-check' : ($step['icon'] ?? 'heroicon-o-ellipsis-horizontal')" />
            </span>
            <span class="tala-steps__text">
                <span class="tala-steps__label">{{ $step['label'] }}</span>
                <span class="tala-steps__status">{{ $statusText }}<span class="fi-sr-only">.</span></span>
                @if (filled($step['detail'] ?? null) && $step['detail'] !== $statusText && $step['detail'] !== 'Pending')
                    <span class="tala-steps__detail">{{ $step['detail'] }}</span>
                @endif
            </span>
        </li>
    @endforeach
</ol>
