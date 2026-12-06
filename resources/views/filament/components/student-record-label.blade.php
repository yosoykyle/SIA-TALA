@php
    $record = $getRecord();
    $isEnrollment = $record instanceof \App\Models\Enrollment;
    $student = $isEnrollment ? $record->studentProfile : $record;
    $photoUrl = $student?->adminPhotoUrl();
    $name = $isEnrollment
        ? \App\Actions\Finance\AccountingDisplay::learnerName($record)
        : trim(($student->last_name ?? '').', '.($student->first_name ?? ''), ', ');
    $initials = $isEnrollment
        ? \App\Actions\Finance\AccountingDisplay::learnerInitials($record)
        : str($student->first_name ?? '')->substr(0, 1).str($student->last_name ?? '')->substr(0, 1);
    $subtitle = $isEnrollment
        ? collect([
            \App\Actions\Finance\AccountingDisplay::learnerIdentifier($record),
            \App\Actions\Finance\AccountingDisplay::learnerProgram($record),
        ])->filter()->implode(' · ')
        : ($student->student_number ?? '');
@endphp
<x-tala-student-label
    :name="$name"
    :subtitle="$subtitle"
    :initials="$initials"
    :photo-url="$photoUrl"
/>
