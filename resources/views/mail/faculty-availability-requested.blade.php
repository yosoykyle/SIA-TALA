<x-mail::message>
# Submit your teaching availability

Hello {{ $recipientName }},

Please share when you can teach for **{{ $termLabel }}** by **{{ $dueAt }}**.

Open **My Availability** and choose how you can teach this term:

1. **Any time during school hours** — you can be given classes on any school day and time.
2. **Only on certain days** — pick Morning, Afternoon, All day or Custom for each day you can teach.
3. **Not teaching this term** — you will not be given any classes this term.

Select **Send to Registrar** to submit your response. You can change it until the official timetable is published; after that, use **Request a change** on the same page.

<x-mail::button :url="$availabilityUrl">
Open My Availability
</x-mail::button>

Your response helps the Registrar plan teaching assignments. This request does not assign a subject, room, or official class meeting.

Regards,<br>
{{ config('institution.name') }} via {{ config('app.name') }}
</x-mail::message>
