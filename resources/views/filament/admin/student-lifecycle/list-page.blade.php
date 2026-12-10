<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
    @endassets

    @if ($selected = $this->selectedChange())
        <div class="space-y-4">
            <div>
                @if ($returnUrl = $this->accountingReturnUrl())
                    <x-filament::button color="gray" size="sm" outlined icon="heroicon-m-arrow-left" tag="a" :href="$returnUrl">
                        Back to Student account
                    </x-filament::button>
                @else
                    <x-filament::button color="gray" size="sm" outlined icon="heroicon-m-arrow-left" wire:click="closeChange">
                        Back to Student changes
                    </x-filament::button>
                @endif
            </div>

            <div class="tala-task-surface p-6 space-y-6">
                @include('filament.admin.student-lifecycle.inspector', ['change' => $selected])
            </div>
        </div>
    @else
        {{ $this->table }}
    @endif
</x-filament-panels::page>
