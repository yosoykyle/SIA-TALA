@php
    $student = $case->studentProfile;
    $studentName = $student
        ? collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' ')
        : \App\Actions\Finance\AccountingDisplay::learnerName($case, 'Student record');
    $studentInitials = \App\Actions\Finance\AccountingDisplay::learnerInitials($case);
    $historyActive = ($this->enrollmentView ?? 'overview') === 'history';
    $readOnlyHead = $readOnlyHead ?? false;
    $stageLabel = $stageLabelOverride ?? \App\Filament\Resources\Enrollments\Tables\EnrollmentsTable::stage($case);
    $stageColor = match ($stageLabel) {
        'Officially enrolled' => 'success',
        'Cancelled', 'Not enrolled' => 'danger',
        'Ready to finalize' => 'info',
        'Placement required', 'Source review required', 'Payment or fee review' => 'warning',
        default => 'gray',
    };
    $termLabel = collect([$case->term?->label, $case->term?->academicYear?->label])->filter()->implode(' · ') ?: 'Term not recorded';
    $selectionLabel = filled($case->selection_basis) ? \Illuminate\Support\Str::headline($case->selection_basis) : 'Not selected';
    $studentProfileUrl = $student && \App\Filament\Resources\StudentProfiles\StudentProfileResource::canView($student)
        ? \App\Filament\Resources\StudentProfiles\StudentProfileResource::getUrl('view', ['record' => $student])
        : null;
    $canCancelInHeader = ! $readOnlyHead && $case->canonical_outcome === \App\Models\Enrollment::OutcomeInProgress;
@endphp
<x-record-identity
    :name="$studentName"
    :number="\App\Actions\Finance\AccountingDisplay::learnerIdentifier($case)"
    :program="\App\Actions\Finance\AccountingDisplay::learnerProgram($case, '') ?: null"
    :initials="$studentInitials"
    :photo-url="$student?->adminPhotoUrl()"
    heading-level="h1"
>
    <x-slot:status>
        <x-filament::badge :color="$stageColor">{{ $stageLabel }}</x-filament::badge>
        @if ($readOnlyHead)
            <x-filament::badge color="gray">Read-only</x-filament::badge>
        @endif
    </x-slot:status>

    <x-slot:aside>
        <dl class="tala-identity-facts" aria-label="Enrollment summary">
            <div>
                <dt>Term</dt>
                <dd>{{ $termLabel }}</dd>
            </div>
            <div>
                <dt>Selection basis</dt>
                <dd>{{ $selectionLabel }}</dd>
            </div>
            @if ($readOnlyHead)
                <div>
                    <dt>Curriculum</dt>
                    <dd>{{ $case->currentCorVersion?->proposalVersion?->curriculumVersion?->name ?? $case->studentProfile?->curriculumVersion?->name ?? 'Curriculum unavailable' }}</dd>
                </div>
            @endif
        </dl>
    </x-slot:aside>

    @if (($studentProfileUrl && ! $readOnlyHead) || $canCancelInHeader)
        <x-slot:actions>
            @if ($studentProfileUrl && ! $readOnlyHead)
                <x-filament::button tag="a" :href="$studentProfileUrl" size="sm" color="gray" outlined icon="heroicon-o-identification">
                    Student profile
                </x-filament::button>
            @endif
            @if ($canCancelInHeader)
                {{ $this->getAction('cancelCase', isMounting: false)?->size('sm')->color('danger')->outlined() }}
            @endif
        </x-slot:actions>
    @endif
</x-record-identity>

@if (! $readOnlyHead)
    <x-tala-navigation label="Enrollment record views" stretch>
        <x-filament::tabs.item tag="a" :href="$this->enrollmentUrl()" :spa-mode="false" wire:click.prevent="setEnrollmentView('overview')" :active="! $historyActive" icon="heroicon-o-document-text">Current enrollment</x-filament::tabs.item>
        <x-filament::tabs.item tag="a" :href="$this->enrollmentUrl(['view' => 'history'])" :spa-mode="false" wire:click.prevent="setEnrollmentView('history')" :active="$historyActive" icon="heroicon-o-clock">Enrollment history</x-filament::tabs.item>
    </x-tala-navigation>
@endif
