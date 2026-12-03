@php
    $guidanceHref = $actionUrl ?? $enrollmentUrl ?? null;
    $guidanceButtonLabel = $guidanceActionLabel ?? $actionLabel ?? null;
    $isBlocked = ($effect['effect'] ?? null) === \App\Models\AcademicDecision::EffectBlocked;
@endphp
<x-servitech-task-state class="{{ $guidanceClass ?? '' }}" :heading="$guidanceHeading ?? $effect['label']" :description="$guidanceReason ?? $effect['student_reason']" :scope="$effect['scope_label']" office="Registrar Office" :blocked="$isBlocked" :attention="! $isBlocked" aria-label="Enrollment guidance">
    @if (filled($guidanceHref) && filled($guidanceButtonLabel))
        <x-slot:footer>
            <x-filament::button tag="a" color="gray" :href="$guidanceHref" icon="heroicon-m-arrow-right" icon-position="after">{{ $guidanceButtonLabel }}</x-filament::button>
        </x-slot:footer>
    @endif
</x-servitech-task-state>
