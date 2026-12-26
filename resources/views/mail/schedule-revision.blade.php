<x-mail::message>
@if ($isCancellation)
# Class cancelled
@else
# Your class schedule was updated
@endif

Hello {{ $recipientName }},

@if ($isCancellation)
The Office of the Registrar cancelled one or more classes in your published teaching schedule{{ $termLabel !== '' ? ' for **'.$termLabel.'**' : '' }}.
@else
The Office of the Registrar updated one or more meetings in your published teaching schedule{{ $termLabel !== '' ? ' for **'.$termLabel.'**' : '' }}.
@endif

@if ($termLabel !== '' || $effectiveDate !== null || $reason !== null)
<x-mail::panel>
@if ($termLabel !== '')
**Term:** {{ $termLabel }}  
@endif
@if ($effectiveDate !== null)
**Effective date:** {{ $effectiveDate }}  
@endif
@if ($reason !== null)
**Reason:** {{ $reason }}
@endif
</x-mail::panel>
@endif

@foreach ($scheduleChanges as $change)
## {{ $change['course'] }} — {{ $change['section'] }}

@if (! empty($change['is_cancelled']))
**Status: Cancelled** ({{ $change['change_label'] }})
@else
**{{ $change['change_label'] }}**@if (($change['meeting_sequence'] ?? 0) > 0) (meeting {{ $change['meeting_sequence'] }})@endif
@endif

| Detail | Previous | Current |
| :--- | :--- | :--- |
@if (! empty($change['is_cancelled']))
| Status | {{ $change['before']['state'] }} | **Cancelled** |
@endif
| Faculty | {{ $change['before']['faculty'] }} | {{ ! empty($change['is_cancelled']) ? 'Cancelled' : $change['after']['faculty'] }} |
| Room | {{ $change['before']['room'] }} | {{ ! empty($change['is_cancelled']) ? 'Cancelled' : $change['after']['room'] }} |
| Day | {{ $change['before']['day'] }} | {{ ! empty($change['is_cancelled']) ? 'Cancelled' : $change['after']['day'] }} |
| Time | {{ $change['before']['time_range'] }} | {{ ! empty($change['is_cancelled']) ? 'Cancelled' : $change['after']['time_range'] }} |
| Delivery mode | {{ $change['before']['modality'] }} | {{ ! empty($change['is_cancelled']) ? 'Cancelled' : $change['after']['modality'] }} |
@endforeach

<x-mail::button :url="$scheduleUrl">
Open My Schedule
</x-mail::button>

Sign in to your **Staff Workspace** and open **My Schedule** before your next class. If an assignment appears incorrect, contact the Office of the Registrar.

Regards,<br>
Office of the Registrar<br>
{{ config('institution.name', 'Servitech Institute Asia Inc.') }}
</x-mail::message>
