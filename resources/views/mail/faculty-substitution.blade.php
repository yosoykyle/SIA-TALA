<x-mail::message>
@if ($eventAction === \App\Mail\FacultySubstitutionMail::ActionAssigned && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
# Substitute teaching assignment
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionAssigned)
# Temporary substitute assigned
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RolePreviousSubstitute)
# Substitute assignment reassigned
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
# Substitute teaching assignment
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced)
# Temporary substitute updated
@elseif ($recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
# Substitute assignment ended
@else
# Temporary substitution ended
@endif

Hello {{ $recipientName }},

@if ($eventAction === \App\Mail\FacultySubstitutionMail::ActionAssigned && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
The Office of the Registrar assigned you as a temporary substitute{{ $counterpartName !== null ? ' for **'.$counterpartName.'**' : '' }}{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }}.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionAssigned)
The Office of the Registrar recorded temporary substitute coverage for your class{{ count($classSummaries) > 1 ? 'es' : '' }}{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }}.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RolePreviousSubstitute)
Your temporary substitute assignment{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }} has been reassigned{{ $counterpartName !== null ? ' to **'.$counterpartName.'**' : '' }}.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
The Office of the Registrar assigned you as the replacement temporary substitute{{ $counterpartName !== null ? ' for **'.$counterpartName.'**' : '' }}{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }}.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionReplaced)
The Office of the Registrar updated the temporary substitute for your class{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }}{{ $counterpartName !== null ? ' to **'.$counterpartName.'**' : '' }}.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionEndedByRevision && $recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
Your temporary substitute coverage{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }} has ended following an official timetable revision.
@elseif ($eventAction === \App\Mail\FacultySubstitutionMail::ActionEndedByRevision)
Temporary substitute coverage for your class{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }} has ended following an official timetable revision.
@elseif ($recipientRoleInSubstitution === \App\Mail\FacultySubstitutionMail::RoleSubstitute)
Your temporary substitute assignment{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }} has ended early{{ $counterpartName !== null ? ' as **'.$counterpartName.'** resumed the class' : '' }}.
@else
Temporary substitute coverage for your class{{ $termLabel !== '' ? ' in **'.$termLabel.'**' : '' }} has ended early, and your teaching schedule has resumed.
@endif

<x-mail::panel>
@if ($termLabel !== '')
**Term:** {{ $termLabel }}  
@endif
@if ($dateRange !== '')
**Coverage dates:** {{ $dateRange }}  
@endif
@if ($classSummaries !== [])
**{{ \Illuminate\Support\Str::plural('Class', count($classSummaries)) }}:** {{ implode('; ', $classSummaries) }}  
@endif
@if ($accessNote !== null)
**Class list & grade access:** {{ $accessNote }}  
@endif
@if ($reason !== null)
**Details:** {{ $reason }}
@endif
</x-mail::panel>

<x-mail::button :url="$scheduleUrl">
Open My Schedule
</x-mail::button>

Sign in to your **Staff Workspace** and open **My Schedule** to review your current teaching assignments. If any detail appears incorrect, contact the Office of the Registrar.

Regards,<br>
Office of the Registrar<br>
{{ config('institution.name', 'Servitech Institute Asia Inc.') }}
</x-mail::message>
