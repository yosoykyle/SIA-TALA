@php
    /** @var \App\Models\GradeRosterRow $record */
    $record = $getRecord();
    /** @var \App\Filament\Pages\FacultyGradeRoster $livewire */
    $livewire = $getLivewire();
    $context = $livewire->studentRowPresentation($record);
@endphp

<div class="faculty-grade-sheet-student">
    <x-tala-student-label
        :name="$context['legal_name']"
        :subtitle="$context['student_number']"
        :initials="$context['initials']"
        :photo-url="$context['photo_url']"
    />

    @if ($context['returned'])
        <div class="faculty-grade-sheet-return-note" role="note">
            <x-filament::badge color="warning" size="sm" icon="heroicon-m-arrow-uturn-left">Changes requested by Registrar</x-filament::badge>
            @if (filled($context['return_reason']))
                <p>{{ $context['return_reason'] }}</p>
            @endif
        </div>
    @endif
</div>
