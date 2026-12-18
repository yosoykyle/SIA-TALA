@props([
    'facultyName' => 'Faculty',
    'facultyEmail' => null,
    'facultyInitials' => 'FA',
    'facultyPhotoUrl' => null,
    'selectedCount' => 0,
])
<x-record-identity
    :name="$facultyName"
    :program="filled($facultyEmail) ? $facultyEmail.' · School-wide eligibility' : 'School-wide eligibility'"
    :initials="$facultyInitials"
    :photo-url="$facultyPhotoUrl"
    role="group"
    aria-label="Faculty identity"
    class="tala-record-identity--access !mt-0"
>
    <x-slot:status>
        <x-filament::badge :color="$selectedCount > 0 ? 'success' : 'gray'" size="sm">
            {{ $selectedCount === 0 ? 'No subjects selected' : $selectedCount.' '.\Illuminate\Support\Str::plural('subject', $selectedCount).' selected' }}
        </x-filament::badge>
    </x-slot:status>
</x-record-identity>
