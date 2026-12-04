@php
    $previewName = filled($name ?? null) ? (string) $name : 'Program name preview';
    $isPlaceholderName = blank($name ?? null);
    $previewYears = is_int($durationYears ?? null) && $durationYears > 0 ? $durationYears : null;
    $previewDescription = filled($description ?? null) ? (string) $description : null;
    $previewActive = (bool) ($isActive ?? true);
@endphp

<div class="tala-program-preview">
    <div class="tala-program-preview__heading">
        <span class="tala-program-preview__label">Public catalog card preview</span>
        <span class="tala-program-preview__hint">How prospective applicants see this program on the landing page</span>
    </div>

    <div class="tala-program-preview__card" aria-label="Live public program card preview">
        <div class="tala-program-preview__top">
            <div class="tala-program-preview__title-row">
                <p @class(['tala-program-preview__title', 'is-placeholder' => $isPlaceholderName])>
                    {{ $previewName }}
                </p>

                <x-filament::badge :color="$previewActive ? 'success' : 'gray'" size="sm" class="shrink-0">
                    {{ $previewActive ? 'Public when active' : 'Hidden while inactive' }}
                </x-filament::badge>
            </div>

            @if ($previewYears !== null)
                <p class="tala-program-preview__duration tabular-nums">
                    {{ $previewYears }} {{ \Illuminate\Support\Str::plural('year', $previewYears) }}
                </p>
            @endif
        </div>

        <div class="tala-program-preview__body">
            @if ($previewDescription !== null)
                <p class="tala-program-preview__description">{{ $previewDescription }}</p>
            @else
                <p class="tala-program-preview__empty">
                    No description added yet. Optional — add career focus or outcomes so applicants know what the program covers.
                </p>
            @endif
        </div>
    </div>
</div>
