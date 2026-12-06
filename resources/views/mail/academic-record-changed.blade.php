<x-mail::message>
# {{ $changeLabel }}

Hello {{ $recipientName }},

@if ($audience === \App\Mail\AcademicRecordChangedMail::AudienceFaculty)
The details and your next step are on your Class list & grades page.

For privacy, this email does not include student grades or attachments.

<x-mail::button :url="$actionUrl">
Open Class list & grades
</x-mail::button>

If you did not expect this update, contact the Registrar.
@else
Current details and the safe next action are available in your authenticated Student Academics page.

For privacy, this email does not include grade values or attachments.

<x-mail::button :url="$actionUrl">
Open Student Academics
</x-mail::button>

If you did not expect this update, use the official support path published in the Student workspace.
@endif

Regards,<br>
{{ config('institution.name') }} via {{ config('app.name') }}
</x-mail::message>
