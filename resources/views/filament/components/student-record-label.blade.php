@php
    $record = $getRecord();
    $isEnrollment = $record instanceof \App\Models\Enrollment;
    $isLifecycle = $record instanceof \App\Models\StudentLifecycleChange;
    $student = match (true) {
        $isEnrollment => $record->studentProfile,
        $record instanceof \App\Models\GradeRosterRow => $record->courseEnrollment?->enrollment?->studentProfile,
        $record instanceof \App\Models\TranscriptRequest => $record->studentProfile,
        $isLifecycle => $record->studentProfile,
        default => $record,
    };
    $photoUrl = $student?->adminPhotoUrl();
    $name = $isEnrollment
        ? \App\Actions\Finance\AccountingDisplay::learnerName($record)
        : (trim(($student->last_name ?? '').', '.($student->first_name ?? ''), ', ') ?: 'Student record unavailable');
    $initials = $isEnrollment
        ? \App\Actions\Finance\AccountingDisplay::learnerInitials($record)
        : (str($student->first_name ?? '')->substr(0, 1).str($student->last_name ?? '')->substr(0, 1) ?: 'ST');
    $subtitle = match (true) {
        $isEnrollment => \App\Actions\Finance\AccountingDisplay::learnerIdentifier($record),
        $isLifecycle => collect([
            $student?->student_number,
            $student?->program?->code ?? $student?->program?->name,
        ])->filter()->implode(' · '),
        default => $student->student_number ?? '',
    };
@endphp
<x-tala-student-label
    :name="$name"
    :subtitle="$subtitle"
    :initials="$initials"
    :photo-url="$photoUrl"
/>
