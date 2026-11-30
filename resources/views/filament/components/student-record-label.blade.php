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
<div class="tala-student-label">
    <span class="tala-student-label__avatar" aria-hidden="true">
        @if (filled($photoUrl))
            <img src="{{ $photoUrl }}" alt="" loading="lazy" decoding="async" style="inline-size:100%;block-size:100%;object-fit:cover;border-radius:inherit;">
        @else
            {{ $initials }}
        @endif
    </span>
    <div>
        <strong>{{ $name }}</strong>
        @if (filled($subtitle))
            <span>{{ $subtitle }}</span>
        @endif
    </div>
</div>
