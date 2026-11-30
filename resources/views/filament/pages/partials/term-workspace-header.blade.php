@php
    $taskTitle = match ($viewTab) {
        'overview' => 'Term calendar',
        'classes' => 'Sections & classes',
        'resources' => 'Faculty & rooms',
        'generate', 'published' => 'Timetable',
        default => 'Term Planning',
    };
    $taskBreadcrumbs = [];
    if ($term) {
        if ($readOnly) {
            $taskBreadcrumbs[\App\Filament\Pages\AcademicApprovals::getUrl(['termId' => $term->id])] = 'Academic Oversight';
        }
        $taskBreadcrumbs[\App\Filament\Pages\TermOverview::getUrl()] = 'Term Planning';
        if ($term->academic_year_id && $term->academicYear) {
            $taskBreadcrumbs[\App\Filament\Pages\TermOverview::getUrl(['academicYearId' => $term->academic_year_id])] = (string) $term->academicYear->label;
        }
        $taskBreadcrumbs[] = $taskTitle;
    } elseif ($readOnly) {
        $taskBreadcrumbs = [
            \App\Filament\Pages\AcademicApprovals::getUrl() => 'Academic Oversight',
            'Term Planning',
        ];
    }

    $lifecycleMode = $term ? $this->termLifecycleMode($term) : 'draft';
    $isPublishedLive = $term && $term->state === \App\Models\Term::StateActive && $lifecycleMode === 'live';
    $termStateColor = $term ? match (true) {
        $isPublishedLive => 'success',
        $term->state === \App\Models\Term::StateActive => 'success',
        $term->state === \App\Models\Term::StateDraft => 'gray',
        default => 'gray',
    } : 'gray';
    $termStateLabel = $term ? ($isPublishedLive ? 'Published' : (\App\Models\Term::stateOptions()[$term->state] ?? $term->state)) : null;
    $termStateTitle = $term ? match (true) {
        $isPublishedLive => 'Active term with a published official timetable',
        $term->state === \App\Models\Term::StateActive => 'Active term: timetable not yet published',
        $term->state === \App\Models\Term::StateDraft => 'Draft term: setup in progress',
        default => 'Closed term: read-only historical record',
    } : null;
    $switcherOptions = $term ? $this->termSwitcherOptions() : [];
    $headerActions = $term
        ? [
            ...($extraHeaderActions ?? []),
            $this->termSettingsAction,
        ]
        : [];
    $showStageBar = $term && ! $readOnly && in_array($viewTab, ['overview', 'classes', 'resources', 'generate', 'published'], true);
@endphp
<div @class(['tala-planning-heading', 'tala-planning-heading--oversight' => $readOnly])>
    <x-filament-panels::header
        :heading="$term ? $taskTitle : 'Term Planning'"
        :subheading="$term ? null : 'Plan each semester across all programs: calendar, classes, faculty & rooms, and the school-wide timetable.'"
        :breadcrumbs="$taskBreadcrumbs"
        :actions="$headerActions"
    />
    @if ($term)
        <x-tala-term-context-strip
            :options="$switcherOptions" :selected-term-id="(int) $term->id"
            :starts-on="$term->starts_on" :ends-on="$term->ends_on"
        >
            <x-filament::badge :color="$termStateColor" size="sm" :title="$termStateTitle">{{ $termStateLabel }}</x-filament::badge>
        </x-tala-term-context-strip>
        @if ($showStageBar)
            @include('filament.pages.partials.term-planning-stepper')
        @endif
        @if ($this->termAutoSelected && filled($this->termAutoSelectBasis))
            <p class="tala-work-footnote">Opened automatically: {{ $this->termAutoSelectBasis }}.</p>
        @endif
        @if ($readOnly)
            <p class="tala-work-footnote" data-readonly-notice="Read-only · Registrar maintains these records.">Read-only · The Registrar maintains these records.</p>
        @endif
    @endif
</div>
