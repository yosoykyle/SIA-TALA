@props(['name', 'number' => null, 'program' => null, 'photoUrl' => null, 'initials' => null, 'headingLevel' => 'h2', 'numberLabel' => null, 'showNumberLabel' => false])
@php($headingTag = $headingLevel === 'h1' ? 'h1' : 'h2')
<header {{ $attributes->class(['tala-record-identity', 'tala-identity-surface']) }}>
    @if ($program || $initials)
        <div class="tala-record-identity-art-clip" aria-hidden="true">
            @include('filament.components.learner-journey-art', ['artClass' => 'student-identity-art', 'artAlignment' => 'xMaxYMax meet'])
        </div>
    @endif
    <div class="tala-record-identity-person">
        @isset($avatar){{ $avatar }}@else
            @if ($initials)<div class="student-profile-avatar" aria-hidden="true" x-data="{ failed: false }">@if ($photoUrl)<img src="{{ $photoUrl }}" alt="" width="56" height="56" decoding="async" x-show="! failed" x-on:error="failed = true"><span x-show="failed" x-cloak>{{ $initials }}</span>@else{{ $initials }}@endif</div>@endif
        @endisset
        <div>
            @isset($status)<div class="tala-record-identity-heading">@endisset
            @isset($heading)
                <{{ $headingTag }} {{ $heading->attributes }}>{{ $heading }}</{{ $headingTag }}>
            @else
                <{{ $headingTag }}>{{ $name }}</{{ $headingTag }}>
            @endisset
            @isset($status){{ $status }}</div>@endisset
            @if ($program && filled($number) && ! $showNumberLabel)
                <p class="tala-record-identity-meta"><span>{{ $program }}</span><span class="tala-record-identity-meta__sep" aria-hidden="true">&middot;</span><span>@if ($numberLabel)<span class="sr-only">{{ $numberLabel }}: </span>@endif{{ $number }}</span></p>
            @else
                @if ($program)<p>{{ $program }}</p>@endif
                @if (filled($number))<p>@if ($numberLabel)<span @class(['sr-only' => ! $showNumberLabel, 'tala-record-identity-number-label' => $showNumberLabel])>{{ $numberLabel }}@unless ($showNumberLabel): @endunless</span> @endif{{ $number }}</p>@endif
            @endif
            @isset($supporting){{ $supporting }}@endisset
        </div>
    </div>
    @isset($aside)<div class="tala-record-identity-aside">{{ $aside }}</div>@endisset
    @isset($details){{ $details }}@endisset
    @isset($actions)<div class="tala-record-actions">{{ $actions }}</div>@endisset
</header>
