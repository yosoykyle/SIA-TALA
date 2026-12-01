@props(['date' => null, 'icon' => 'heroicon-o-calendar-days', 'monthFormat' => 'F'])

<div {{ $attributes->class(['calendar-leaf', 'calendar-leaf--icon' => $date === null]) }} aria-hidden="true">
    @if ($date)
        <span class="calendar-leaf__month">{{ $date->format($monthFormat) }}</span>
        <span class="calendar-leaf__day">{{ $date->format('j') }}</span>
        <span class="calendar-leaf__weekday">{{ $date->format('l') }}</span>
    @else
        <span class="calendar-leaf__month"></span>
        <x-filament::icon :icon="$icon" class="calendar-leaf__icon" />
    @endif
</div>
