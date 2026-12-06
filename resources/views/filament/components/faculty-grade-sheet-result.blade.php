@php
    /** @var \App\Models\GradeRosterRow $record */
    $record = $getRecord();
    /** @var \App\Filament\Pages\FacultyGradeRoster $livewire */
    $livewire = $getLivewire();
    $context = $livewire->studentRowPresentation($record);
    $rowKey = $context['key'];
    $finalResult = $context['final_result'];
    $resultError = $context['result_error'];
@endphp

@if ($context['editable'] && $rowKey !== null)
    <div wire:key="grade-result-cell-{{ $record->grade_roster_id }}-{{ $record->id }}">
        <x-filament::input.wrapper :valid="blank($resultError)">
            <x-filament::input.select
                wire:model.live="data.rows.{{ $rowKey }}.final_result"
                data-grade-field="result"
                aria-label="Final result for {{ $context['legal_name'] }}"
            >
                <option value="">Not recorded</option>
                @foreach ($context['final_result_options'] as $optionValue => $optionLabel)
                    <option value="{{ $optionValue }}">{{ $optionLabel }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>

        @if (filled($resultError))
            <p class="faculty-grade-sheet-error" role="alert">{{ $resultError }}</p>
        @endif
    </div>
@elseif (filled($finalResult))
    <x-filament::badge
        :color="$finalResult === 'INC' ? 'warning' : ($finalResult === '5.00' ? 'danger' : 'gray')"
        class="tabular-nums"
    >
        {{ $finalResult }}
    </x-filament::badge>
@else
    <span class="faculty-grade-sheet-muted">Not recorded</span>
@endif
