<x-filament::modal footer-actions-alignment="end"
    id="tala-sign-out"
    width="md"
    heading="Sign out?"
    description="Save your work before signing out. Any unsaved changes may be lost."
    icon="heroicon-o-arrow-right-on-rectangle"
    icon-color="warning"
>
    <x-slot name="footer">
        <form method="POST" action="{{ $logoutUrl }}" class="fi-modal-footer-actions">
            @csrf
            <x-filament::button color="warning" type="submit">
                Sign out
            </x-filament::button>
            <x-filament::button color="gray" outlined type="button" x-on:click="$dispatch('close-modal', { id: 'tala-sign-out' })" autofocus>
                Stay signed in
            </x-filament::button>
        </form>
    </x-slot>
</x-filament::modal>
