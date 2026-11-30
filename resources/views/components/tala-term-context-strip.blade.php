@props([
    'options',
    'selectedTermId',
    'id' => 'term-context-switcher',
    'label' => 'Switch term',
    'startsOn' => null,
    'endsOn' => null,
])

<div class="tala-term-context-strip">
    <div class="tala-term-context-strip__switcher">
        <label for="{{ $id }}" class="sr-only">{{ $label }}</label>
        <x-filament::input.wrapper prefix-icon="heroicon-o-calendar-days" class="tala-term-switcher">
            <x-filament::input.select :id="$id" wire:change="selectTerm($event.target.value)" :disabled="empty($options)">
                @if ($selectedTermId === null)
                    <option value="" disabled selected>{{ empty($options) ? 'No terms available' : 'Choose a term' }}</option>
                @endif
                @foreach ($options as $termId => $termLabel)
                    <option value="{{ $termId }}" @selected((int) $termId === $selectedTermId)>{{ $termLabel }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>
    @if ($selectedTermId !== null)
        <div class="tala-term-context-strip__meta">
            @if ($startsOn && $endsOn && $startsOn->lte($endsOn))
                <span class="tala-term-context-strip__dates">
                    <time datetime="{{ $startsOn->toDateString() }}">{{ $startsOn->format($startsOn->year === $endsOn->year ? 'M j' : 'M j, Y') }}</time>
                    <span aria-hidden="true">–</span>
                    <time datetime="{{ $endsOn->toDateString() }}">{{ $endsOn->format('M j, Y') }}</time>
                </span>
            @else
                <span>Calendar dates unavailable</span>
            @endif
            {{ $slot }}
        </div>
    @endif
</div>
