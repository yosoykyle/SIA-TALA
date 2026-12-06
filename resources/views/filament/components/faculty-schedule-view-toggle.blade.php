<div class="tala-faculty-schedule-view-toggle">
    <x-tala-navigation compact label="Schedule view" class="tala-interactive-format-tabs">
        <x-filament::tabs.item
            icon="heroicon-o-calendar-days"
            alpine-active="$wire.scheduleView === 'week'"
            x-bind:aria-pressed="$wire.scheduleView === 'week'"
            wire:click="setScheduleView('week')"
        >
            Week
        </x-filament::tabs.item>
        <x-filament::tabs.item
            icon="heroicon-o-list-bullet"
            alpine-active="$wire.scheduleView === 'list'"
            x-bind:aria-pressed="$wire.scheduleView === 'list'"
            wire:click="setScheduleView('list')"
        >
            List
        </x-filament::tabs.item>
    </x-tala-navigation>
</div>
