{{-- Announcements card frame, shared by the landing page and the System Administrator preview. Styles: tala-foundation.css. --}}
@props([
    'count' => 0,
    'unavailable' => false,
    'headingTag' => 'h2',
    'headingId' => null,
])

<article {{ $attributes->class('tala-public-announcements') }}>
    <header class="tala-public-announcements__head">
        <span class="tala-public-announcements__mark" aria-hidden="true"><x-filament::icon icon="heroicon-o-megaphone" /></span>
        <div class="tala-public-announcements__intro">
            <{{ $headingTag }} class="tala-public-announcements__title" @if ($headingId) id="{{ $headingId }}" @endif>School announcements</{{ $headingTag }}>
            <p class="tala-public-announcements__note">Official advisories from Servitech</p>
        </div>
        <span @class(['tala-public-announcements__status', 'is-active' => $count > 0])>
            {{ $count > 0 ? $count.' active' : ($unavailable ? 'Unavailable' : 'Up to date') }}
        </span>
    </header>
    <div @class(['tala-public-announcements__list', 'tala-public-announcements__list--multiple' => $count > 1])>
        {{ $slot }}
    </div>
</article>
