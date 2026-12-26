<x-mail::message>
@if ($isExternallyArranged)
# Externally arranged classes open
@else
# Your teaching schedule is ready
@endif

Hello {{ $recipientName }},

@if ($isExternallyArranged)
The Office of the Registrar opened externally arranged classes for enrollment{{ $termLabel !== '' ? ' for **'.$termLabel.'**' : '' }} under your teaching load.
@else
The Office of the Registrar published the official timetable{{ $termLabel !== '' ? ' for **'.$termLabel.'**' : '' }}.
@endif

@if ($termLabel !== '' || $classCount > 0 || $meetingCount > 0)
<x-mail::panel>
@if ($termLabel !== '')
**Term:** {{ $termLabel }}  
@endif
@if (! $isExternallyArranged && $versionNumber > 0)
**Published version:** v{{ $versionNumber }}  
@endif
@if ($classCount > 0)
**Assigned classes:** {{ $classCount }} {{ \Illuminate\Support\Str::plural('class', $classCount) }}@if (! $isExternallyArranged && $meetingCount > 0) ({{ $meetingCount }} weekly {{ \Illuminate\Support\Str::plural('meeting', $meetingCount) }})@endif
@elseif ($meetingCount > 0)
**Weekly meetings:** {{ $meetingCount }} {{ \Illuminate\Support\Str::plural('meeting', $meetingCount) }}
@endif
</x-mail::panel>
@endif

<x-mail::button :url="$scheduleUrl">
Open My Schedule
</x-mail::button>

@if ($isExternallyArranged)
Review your assigned externally arranged classes and coordinate arrangements through your approved teaching channel. If an assignment appears incorrect, contact the Office of the Registrar and refer to **My Schedule** in your **Staff Workspace**.
@else
Review your assigned days, times, rooms, and delivery modes before classes begin. If an assignment appears incorrect, contact the Office of the Registrar and refer to **My Schedule** in your **Staff Workspace**.
@endif

Regards,<br>
Office of the Registrar<br>
{{ config('institution.name', 'Servitech Institute Asia Inc.') }}
</x-mail::message>
