{{-- One announcement, shared by the landing page and the System Administrator preview. Styles: tala-foundation.css. --}}
@props([
    'title',
    'message' => null,
    'date' => null,
    'linkUrl' => null,
    'linkLabel' => null,
    'headingTag' => 'h3',
])

@php
    $localDate = $date?->copy()->timezone('Asia/Manila');
@endphp

<div {{ $attributes->class('tala-public-announcement') }}>
    <span class="tala-public-announcement__mark" aria-hidden="true"><x-filament::icon icon="heroicon-o-chat-bubble-bottom-center-text" /></span>
    <div class="tala-public-announcement__copy">
        <{{ $headingTag }} class="tala-public-announcement__title tala-content-heading">{{ $title }}</{{ $headingTag }}>
        @if ($localDate)
            <p class="tala-public-announcement__date">Posted <time datetime="{{ $localDate->toIso8601String() }}">{{ $localDate->format('M j, Y') }}</time></p>
        @endif
        @if (filled($message))
            <p class="tala-public-announcement__message tala-content-message">{{ $message }}</p>
        @else
            {{ $slot }}
        @endif
        @if (filled($linkUrl))
            <a class="tala-public-announcement__link tala-content-link" href="{{ $linkUrl }}" target="_blank" rel="noopener noreferrer">
                <span>{{ $linkLabel }}<span class="sr-only visually-hidden"> (opens in a new tab)</span></span>
                <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" aria-hidden="true" />
            </a>
        @endif
    </div>
</div>
