@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
@php
    $scope = $this->accountingScopeContext();
    $selectedTerm = $scope['selectedTerm'];

    $urgentNotice = null;
    if ($selectedTerm !== null && $this->activeTab === 'accounts' && $scope['otherTermPendingCount'] > 0) {
        $urgentNotice = $scope['otherTermPendingCount'].' pending outside this view.';
    } elseif ($selectedTerm !== null && $this->activeTab !== 'accounts' && $scope['hiddenCurrentQueueCount'] > 0) {
        $urgentNotice = $scope['hiddenCurrentQueueCount'].' more outside this view.';
    }
@endphp
<div class="accounting-collection">
    <x-filament-actions::modals />

    @if ($urgentNotice !== null)
        <x-tala-access-alert variant="warning" class="accounting-scope-bar accounting-inline-alert" aria-label="Student account scope">
            <div class="accounting-inline-alert__row">
                <span class="accounting-inline-alert__copy">{{ $urgentNotice }}</span>
                <x-filament::button
                    type="button"
                    color="gray"
                    size="xs"
                    wire:click="{{ $this->activeTab === 'accounts' ? 'showAllAccountingTerms' : 'clearAccountingTermFilter' }}"
                >
                    Show all terms
                </x-filament::button>
            </div>
        </x-tala-access-alert>
    @endif

    {{ $this->table }}
</div>
