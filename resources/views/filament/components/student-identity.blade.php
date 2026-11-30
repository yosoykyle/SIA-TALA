@props([
    'identityName' => 'Student',
    'identityNumber' => null,
    'identityProgram' => null,
    'identityInitials' => null,
    'identityPhotoUrl' => null,
    'identityStatus' => null,
    'identityStudies' => null,
    'identityShowNumberLabel' => false,
    'identityPhotoAction' => null,
    'identitySecondaryAction' => null,
])
@php
    $resolvedInitials = filled($identityInitials)
        ? (string) $identityInitials
        : collect(preg_split('/\s+/', trim((string) $identityName)) ?: [])
            ->filter()
            ->take(2)
            ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
            ->implode('');
    $resolvedInitials = $resolvedInitials !== '' ? $resolvedInitials : 'ST';
@endphp
<x-record-identity
    :name="$identityName"
    :number="$identityNumber"
    number-label="Student number"
    :show-number-label="$identityShowNumberLabel"
    :program="$identityProgram"
    :initials="$resolvedInitials"
    :photo-url="$identityPhotoUrl"
    role="group"
    aria-label="Student identity"
>
    @if (filled($identityStatus))
        <x-slot:status>
            <x-filament::badge :color="$identityStatus === 'Active' ? 'success' : 'gray'">
                <span class="sr-only">Student status: </span>{{ $identityStatus }}
            </x-filament::badge>
        </x-slot:status>
    @endif
    @if (filled($identityStudies))
        <x-slot:supporting>
            <p><span class="sr-only">Current studies: </span>{{ $identityStudies }}</p>
        </x-slot:supporting>
    @endif
    @if ($identityPhotoAction !== null || $identitySecondaryAction !== null)
        <x-slot:actions>
            @if ($identityPhotoAction !== null){{ $identityPhotoAction }}@endif
            @if ($identitySecondaryAction !== null){{ $identitySecondaryAction }}@endif
        </x-slot:actions>
    @endif
</x-record-identity>
