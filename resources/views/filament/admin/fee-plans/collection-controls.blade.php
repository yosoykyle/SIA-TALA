@php
    $outsideDraftCount = $this->outsideDraftFeePlanCount();
@endphp
@if ($outsideDraftCount > 0)
    <x-tala-access-alert variant="warning" class="accounting-fee-plan-controls accounting-inline-alert" aria-label="Draft fee plans outside this view">
        <div class="accounting-inline-alert__row">
            <span class="accounting-inline-alert__copy">{{ $outsideDraftCount === 1 ? '1 draft outside this view.' : $outsideDraftCount.' drafts outside this view.' }}</span>
            <x-filament::button color="gray" size="xs" wire:click="showDraftFeePlans">
                Review drafts
            </x-filament::button>
        </div>
    </x-tala-access-alert>
@endif
