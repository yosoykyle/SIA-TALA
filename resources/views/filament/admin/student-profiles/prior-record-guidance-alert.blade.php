@if ($showPriorRecordGuidance)
    <x-servitech-task-state
        attention
        heading="Prior academic record needed"
        description="Prior academic record not yet recorded. Encode prior subjects before starting next-term enrollment so TALA places this student accurately."
        badge="Action needed"
        badge-color="warning"
    >
        @if ($this->recordPriorSubjectsAction->isVisible())
            <x-slot:footer>
                <x-filament::button
                    size="sm"
                    color="primary"
                    icon="heroicon-o-clipboard-document-check"
                    wire:click="mountAction('recordPriorSubjects')"
                >
                    Manage prior subjects
                </x-filament::button>
            </x-slot:footer>
        @endif
    </x-servitech-task-state>
@elseif ($showMissingIrregularOriginGuidance)
    <x-servitech-task-state
        attention
        heading="Irregular failure origin needed"
        description="This student is tagged Irregular, but no Failed (5.00), INC, or DRP origin has been recorded yet. Record the failed or incomplete subject so TALA displays accurate origin and prerequisite guidance."
        badge="Origin missing"
        badge-color="warning"
    >
        <x-slot:footer>
            <x-filament::button
                size="sm"
                color="primary"
                icon="heroicon-o-exclamation-triangle"
                wire:click="mountAction('recordPriorSubjects', { focus_irregular_origin: true })"
            >
                Record irregular origin (Failed / INC / DRP)
            </x-filament::button>
        </x-slot:footer>
    </x-servitech-task-state>
@endif
