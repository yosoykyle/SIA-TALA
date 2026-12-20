@php
    $tone = ($tone ?? 'primary') === 'danger' ? 'danger' : 'primary';
    $eyebrow = (string) ($eyebrow ?? ($tone === 'danger' ? 'Subject to drop' : 'Current official subject'));
    $specification = $course?->termOffering?->curriculumEntry?->courseSpecification;
    $title = $course?->proposalItem?->course_title_snapshot
        ?? $specification?->title
        ?? ($fallbackTitle ?? 'Subject unavailable');
    $courseCode = $course?->proposalItem?->course_code_snapshot
        ?? $specification?->course?->code;
    $classReference = $course?->section?->displayReference();
    $units = $course?->units_snapshot !== null ? (float) $course->units_snapshot : null;
    $metaParts = array_filter([
        filled($classReference) ? $classReference : null,
        $units !== null ? $units.' '.\Illuminate\Support\Str::plural('unit', $units == 1.0 ? 1 : 2) : null,
    ]);
@endphp
<div class="tala-subject-focus-card">
    @if (filled($srSummary ?? null))
        <span class="sr-only">{{ $srSummary }}</span>
    @endif
    <div class="tala-subject-focus-card__header">
        <span class="tala-subject-focus-card__eyebrow">{{ $eyebrow }}</span>
        @if (filled($courseCode))
            <x-filament::badge :color="$tone === 'danger' ? 'danger' : 'gray'" size="sm">{{ $courseCode }}</x-filament::badge>
        @endif
    </div>
    <p class="tala-subject-focus-card__title">{{ $title }}</p>
    @if ($metaParts !== [])
        <p class="tala-subject-focus-card__meta tabular-nums">{{ implode(' · ', $metaParts) }}</p>
    @endif
    @if (filled($note ?? null))
        <p class="tala-subject-focus-card__note">{{ $note }}</p>
    @endif
</div>
