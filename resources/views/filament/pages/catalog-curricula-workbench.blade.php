<x-filament-panels::page>
    <x-filament-actions::modals />

    <div class="space-y-4">
        @if ($readOnly)
            <x-tala-access-alert variant="info" title="Read-only oversight view">
                <p>Academic Head access is read-only. Registrar remains the recording and activation authority.</p>
            </x-tala-access-alert>
        @endif

        <section aria-label="Programs & Curricula directory" class="tala-workbench-directory">
            @if (filled($referenceTermLabel ?? null))
                <x-record-scope-bar
                    label="Reference term scope"
                    icon="heroicon-o-calendar-days"
                    :scope-title="'Showing enrollment & active year levels for '.$referenceTermLabel"
                    scope-meta="Change in Filters"
                />
            @endif

            {{ $this->table }}
        </section>
    </div>
</x-filament-panels::page>
