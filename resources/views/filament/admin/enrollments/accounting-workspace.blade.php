@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php
    $scope = $this->accountingScopeContext();
    $activeTerm = $scope['activeTerm'];
    $selectedTerm = $scope['selectedTerm'];
    $selectedProgram = $scope['selectedProgram'];

    $scopeTitle = $selectedTerm !== null
        ? $selectedTerm->label
        : match ($this->activeTab) {
            'accounts' => 'All terms',
            'assessment_required' => 'Assessment reviews',
            'payment_proof' => 'Review receipts',
            'awaiting_payment' => 'Waiting for payment',
            'student_changes' => 'Student status changes',
            default => 'Student accounts',
        };

    $scopeMeta = collect([
        $selectedTerm?->academicYear?->label,
        $selectedProgram?->name,
    ])->filter()->implode(' · ') ?: null;

    $urgentNotice = null;
    if ($selectedTerm !== null && $this->activeTab === 'accounts' && $scope['otherTermPendingCount'] > 0) {
        $urgentNotice = $scope['otherTermPendingCount'].' pending outside this view.';
    } elseif ($selectedTerm !== null && $this->activeTab !== 'accounts' && $scope['hiddenCurrentQueueCount'] > 0) {
        $urgentNotice = $scope['hiddenCurrentQueueCount'].' more outside this view.';
    }
    $showScopeBar = $urgentNotice !== null;
@endphp
<div class="accounting-collection">
    <x-filament-actions::modals />

    @if ($showScopeBar)
        <x-record-scope-bar
            class="accounting-scope-bar"
            label="Student account scope"
            :icon="$selectedTerm !== null ? 'heroicon-o-calendar-days' : 'heroicon-o-funnel'"
            :scope-title="$scopeTitle"
            :scope-meta="$scopeMeta"
            :urgent-notice="$urgentNotice"
        >
            @if ($selectedTerm !== null && $urgentNotice === null)
                <x-slot:actions>
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        wire:click="{{ $this->activeTab === 'accounts' ? 'showAllAccountingTerms' : 'clearAccountingTermFilter' }}"
                    >
                        All terms
                    </x-filament::button>
                </x-slot:actions>
            @elseif ($selectedTerm === null && $this->activeTab === 'accounts' && $activeTerm !== null)
                <x-slot:actions>
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        icon="heroicon-o-calendar-days"
                        wire:click="selectAccountingTerm({{ $activeTerm->id }})"
                    >
                        Open {{ $activeTerm->label }}
                    </x-filament::button>
                </x-slot:actions>
            @endif

            @if ($urgentNotice !== null)
                <x-slot:notice>
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="xs"
                        wire:click="{{ $this->activeTab === 'accounts' ? 'showAllAccountingTerms' : 'clearAccountingTermFilter' }}"
                    >
                        Show all terms
                    </x-filament::button>
                </x-slot:notice>
            @endif
        </x-record-scope-bar>
    @endif

    {{ $this->table }}
</div>
