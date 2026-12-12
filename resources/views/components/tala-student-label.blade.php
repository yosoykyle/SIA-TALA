@props([
    'name',
    'subtitle' => null,
    'initials' => '',
    'photoUrl' => null,
])
<div class="tala-student-label">
    <span class="tala-student-label__avatar" aria-hidden="true" x-data="{ photoFailed: false }">
        @if (filled($photoUrl))
            <img src="{{ $photoUrl }}" alt="" width="36" height="36" loading="lazy" decoding="async" style="inline-size:100%;block-size:100%;object-fit:cover;border-radius:inherit;" x-show="!photoFailed" x-on:error="photoFailed = true">
        @endif
        <span x-show="{{ filled($photoUrl) ? 'photoFailed' : 'true' }}">{{ $initials }}</span>
    </span>
    <div>
        <strong>{{ $name }}</strong>
        @if (filled($subtitle))
            <span>{{ $subtitle }}</span>
        @endif
    </div>
</div>
