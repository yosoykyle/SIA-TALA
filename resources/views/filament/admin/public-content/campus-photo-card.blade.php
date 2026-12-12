@php
    $photo = $getRecord();
@endphp

<div @class(['tala-photo-card', 'tala-photo-card--hidden' => ! $photo->is_visible])>
    <img src="{{ $photo->url() }}" alt="" width="640" height="400" loading="lazy" decoding="async" draggable="false">
    <x-tala-progressive-blur />
    <div class="tala-photo-card__copy">
        <p class="tala-photo-card__title">{{ $photo->description }}</p>
        <span class="tala-photo-card__state">
            <x-filament::icon :icon="$photo->is_visible ? 'heroicon-o-eye' : 'heroicon-o-eye-slash'" aria-hidden="true" />
            <span>{{ $photo->is_visible ? 'Shown' : 'Hidden' }}</span>
        </span>
    </div>
</div>
