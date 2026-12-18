@props([
    'learnerName' => 'Transferee',
    'learnerInitials' => 'TR',
    'subtitle' => null,
    'hasTorPreview' => false,
    'showTorPreview' => true,
    'summary' => [
        'credited_count' => 0,
        'total_count' => 0,
        'credited_units' => 0.0,
        'total_units' => 0.0,
        'computed_year' => 1,
        'computed_label' => 'First Year',
        'effective_label' => 'First Year',
        'is_overridden' => false,
    ],
])
@php
    $creditedCount = (int) ($summary['credited_count'] ?? 0);
    $totalCount = (int) ($summary['total_count'] ?? 0);
    $creditedUnits = number_format((float) ($summary['credited_units'] ?? 0), 1, '.', '');
    $effectiveLabel = (string) ($summary['effective_label'] ?? 'First Year');
    $isOverridden = (bool) ($summary['is_overridden'] ?? false);
@endphp
<x-record-identity
    :name="$learnerName"
    :program="$subtitle"
    :initials="$learnerInitials"
    role="group"
    aria-label="Transferee crediting summary"
    class="tala-record-identity--access !mt-0"
>
    <x-slot:status>
        <div class="flex flex-wrap items-center gap-1.5">
            <x-filament::badge :color="$creditedCount > 0 ? 'success' : 'gray'" size="sm">
                <span class="tala-tabular-nums">{{ $creditedCount }}/{{ $totalCount }} credited · {{ $creditedUnits }} units</span>
            </x-filament::badge>
            <x-filament::badge :color="$isOverridden ? 'warning' : 'info'" size="sm">
                {{ $isOverridden ? 'Override: '.$effectiveLabel : 'Auto: '.$effectiveLabel }}
            </x-filament::badge>
        </div>
    </x-slot:status>
    @if ($hasTorPreview)
        <x-slot:actions>
            <x-filament::button
                type="button"
                size="sm"
                color="gray"
                outlined
                :icon="$showTorPreview ? 'heroicon-o-eye-slash' : 'heroicon-o-document-magnifying-glass'"
                wire:click="toggleTorPreview"
            >
                {{ $showTorPreview ? 'Hide TOR' : 'Show TOR' }}
            </x-filament::button>
        </x-slot:actions>
    @endif
</x-record-identity>
