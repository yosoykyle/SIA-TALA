@php
    /** @var \App\Models\GradeRosterRow $record */
    $record = $getRecord();
    /** @var \App\Filament\Pages\FacultyGradeRoster $livewire */
    $livewire = $getLivewire();
    $context = $livewire->studentRowPresentation($record);
    $rowKey = $context['key'];
    $finalResult = $context['final_result'];
    $noteError = $context['note_error'];
    $openCorrectionRequest = $context['open_correction_request'] ?? null;
    $latestCorrectionRequest = $context['latest_correction_request'] ?? null;
    $canRequestCorrection = (bool) ($context['can_request_correction'] ?? false);
@endphp

@if ($context['editable'] && $rowKey !== null && $finalResult === 'INC')
    <div class="faculty-grade-sheet-inc-input" wire:key="grade-note-cell-{{ $record->grade_roster_id }}-{{ $record->id }}">
        <x-filament::input.wrapper :valid="blank($noteError)">
            <x-filament::input
                type="text"
                wire:model.live.debounce.800ms="data.rows.{{ $rowKey }}.inc_completion_note"
                data-grade-field="inc-note"
                maxlength="1000"
                placeholder="Required: what must the student complete?"
                aria-label="INC completion note for {{ $context['legal_name'] }}"
            />
        </x-filament::input.wrapper>

        @if (filled($noteError))
            <p class="faculty-grade-sheet-error" role="alert">{{ $noteError }}</p>
        @endif
    </div>
@elseif ($context['is_released'] && is_array($context['inc_context']))
    <div class="faculty-grade-sheet-inc-follow-up">
        @if (filled($context['inc_completion_note']))
            <p class="faculty-grade-sheet-inc-requirement"><strong>INC requirement:</strong> {{ $context['inc_completion_note'] }}</p>
        @endif

        <x-inc-follow-up :context="$context['inc_context']" :compact="true" :stacked="true" :show-deadline="true" />

        <div class="faculty-grade-sheet-row-actions">
            @if ($context['can_submit_inc'])
                <x-filament::button
                    type="button"
                    size="sm"
                    color="primary"
                    icon="heroicon-o-check-circle"
                    wire:click="openIncCompletionForRow({{ $record->id }})"
                >
                    Submit INC completion
                </x-filament::button>
            @endif

            @if ($openCorrectionRequest instanceof \App\Models\GradeChangeRequest)
                <x-filament::badge color="warning">
                    Correction requested · {{ $openCorrectionRequest->current_result }} → {{ $openCorrectionRequest->proposed_result }}
                </x-filament::badge>
            @elseif ($canRequestCorrection)
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    icon="heroicon-o-pencil-square"
                    wire:click="openGradeCorrectionRequestForRow({{ $record->id }})"
                >
                    Request correction
                </x-filament::button>
            @endif
        </div>
    </div>
@elseif ($context['is_released'])
    <div class="faculty-grade-sheet-released-follow-up">
        @if (filled($context['inc_completion_note']))
            <p class="faculty-grade-sheet-note">{{ $context['inc_completion_note'] }}</p>
        @endif

        @if ($openCorrectionRequest instanceof \App\Models\GradeChangeRequest)
            <div class="faculty-grade-sheet-correction-status">
                <x-filament::badge color="warning">
                    Correction requested · {{ $openCorrectionRequest->current_result }} → {{ $openCorrectionRequest->proposed_result }}
                </x-filament::badge>
                <p class="faculty-grade-sheet-note">{{ $openCorrectionRequest->reason }}</p>
            </div>
        @else
            @if ($latestCorrectionRequest instanceof \App\Models\GradeChangeRequest && $latestCorrectionRequest->outcome === \App\Models\GradeChangeRequest::OutcomeDeclined && filled($latestCorrectionRequest->reply))
                <p class="faculty-grade-sheet-note"><strong>Last request declined:</strong> {{ $latestCorrectionRequest->reply }}</p>
            @endif

            @if ($canRequestCorrection)
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    icon="heroicon-o-pencil-square"
                    wire:click="openGradeCorrectionRequestForRow({{ $record->id }})"
                >
                    Request correction
                </x-filament::button>
            @elseif (blank($context['inc_completion_note']))
                <span class="faculty-grade-sheet-muted">—</span>
            @endif
        @endif
    </div>
@elseif ($context['can_edit_roster'] && ! $context['editable'])
    <span class="faculty-grade-sheet-lock">
        <x-filament::icon icon="heroicon-m-lock-closed" class="size-4" aria-hidden="true" />
        <span>Locked · Unchanged</span>
    </span>
@elseif (filled($context['inc_completion_note']))
    <span class="faculty-grade-sheet-note">{{ $context['inc_completion_note'] }}</span>
@else
    <span class="faculty-grade-sheet-muted">—</span>
@endif
