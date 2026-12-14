@php
    $record = $getRecord();
    $isAdmission = $record instanceof \App\Models\AdmissionApplication;
    $isEnrollment = $record instanceof \App\Models\Enrollment;
    $isLifecycle = $record instanceof \App\Models\StudentLifecycleChange;
    $student = match (true) {
        $isAdmission => null,
        $isEnrollment => $record->studentProfile,
        $record instanceof \App\Models\GradeRosterRow => $record->courseEnrollment?->enrollment?->studentProfile,
        $record instanceof \App\Models\TranscriptRequest => $record->studentProfile,
        $isLifecycle => $record->studentProfile,
        default => $record,
    };
    $photoUrl = $student?->adminPhotoUrl();
    $name = match (true) {
        $isAdmission => collect([$record->first_name, $record->middle_name, $record->last_name, $record->extension_name])->filter()->implode(' ') ?: 'Applicant',
        $isEnrollment => \App\Actions\Finance\AccountingDisplay::learnerName($record),
        default => trim(($student->last_name ?? '').', '.($student->first_name ?? ''), ', ') ?: 'Student record unavailable',
    };
    $initials = match (true) {
        $isAdmission => strtoupper(mb_substr((string) ($record->first_name ?? ''), 0, 1).mb_substr((string) ($record->last_name ?? ''), 0, 1)) ?: 'AP',
        $isEnrollment => \App\Actions\Finance\AccountingDisplay::learnerInitials($record),
        default => str($student->first_name ?? '')->substr(0, 1).str($student->last_name ?? '')->substr(0, 1) ?: 'ST',
    };
    $subtitle = match (true) {
        $isAdmission => str((string) $record->email)->limit(38)->toString(),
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
