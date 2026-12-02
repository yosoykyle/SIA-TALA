@php
    $case = $getRecord();
    $livewire = $getLivewire();
    $student = $case->studentProfile;
    $learner = $student ? collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' ') : ($case->credentialUser?->getFilamentName() ?? 'Identity unavailable');
    $stage = $livewire instanceof \App\Filament\Resources\Enrollments\Pages\ListEnrollments
        ? $livewire->stageFor($case)
        : \App\Filament\Resources\Enrollments\Tables\EnrollmentsTable::stage($case);
    $lookup = in_array($livewire->activeTab, ['all_cases', 'official_history', 'adjustments_drops'], true);
    $status = match ($stage) {
        'Waiting for learner' => 'Waiting for confirmation',
        'Source review required' => 'Requirements need review',
        'Placement required' => 'Classes need attention',
        'Ready to finalize' => 'Ready to make official',
        default => $stage,
    };
    $color = match ($stage) {
        'Officially enrolled' => 'success',
        'Ready to finalize' => 'info',
        'Placement required', 'Source review required' => 'warning',
        'Cancelled', 'Not enrolled' => 'danger',
        default => 'gray',
    };
    $action = $lookup ? 'Open record' : match ($stage) {
        'Prepare subjects' => 'Prepare subjects',
        'Placement required' => 'Review classes',
        'Source review required' => 'Review requirements',
        'Payment or fee review' => 'Review payment or fees',
        'Ready to finalize' => 'Review and finalize',
        default => 'Review enrollment',
    };
    $showStatusBadge = strcasecmp(trim($status), trim($action)) !== 0;
    $program = $case->currentProposalVersion?->curriculumVersion?->program?->name
        ?? $case->admissionApplication?->program?->name
        ?? $case->studentProfile?->program?->name
        ?? 'Program not assigned';
    $deadline = in_array($stage, ['Waiting for learner', 'Placement required'], true) ? $case->currentProposalVersion?->items->map(fn ($item) => $item->reservation?->deadline)->filter()->min() : null;
    $requirement = ! $lookup && $stage === 'Payment or fee review' ? app(\App\Actions\Finance\EnrollmentPaymentRequirementProjection::class)->forEnrollment($case, useLoadedRelations: true) : null;
    $subjectCount = $case->currentProposalVersion?->items->count() ?? 0;
@endphp
<article class="registrar-enrollment-record">
    <div class="registrar-enrollment-person">
        <div class="registrar-enrollment-person-head">
            <h2>{{ $learner }}</h2>
            <x-student-type-badge :path="$case->admissionApplication?->application_path" :continuing="$case->admission_application_id === null" />
        </div>
        <p class="registrar-enrollment-identifier">{{ $case->studentProfile?->student_number ?? $case->admissionApplication?->application_reference ?? 'Number not assigned' }}</p>
    </div>
    <div class="registrar-enrollment-studies">
        <p class="registrar-enrollment-program">{{ $program }}</p>
        <p class="registrar-enrollment-term">{{ collect([$case->term?->label, $case->term?->academicYear?->label])->filter()->implode(' · ') ?: 'Term not assigned' }}</p>
    </div>
    <div class="registrar-enrollment-status">
        @if ($showStatusBadge)
            <x-filament::badge :color="$color">{{ $status }}</x-filament::badge>
        @endif
        @if (! $lookup)
            @if ($stage === 'Placement required' && $deadline?->isPast())
                <p>Temporary seats expired · {{ $deadline->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</p>
            @elseif ($stage === 'Waiting for learner' && $deadline)
                <p>Seats held until {{ $deadline->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</p>
            @elseif ($requirement !== null)
                <p>{{ $requirement['balance'] === null ? 'Accounting needs to review the fee source.' : 'PHP '.number_format((float) $requirement['balance'], 2).' enrollment requirement remaining' }}</p>
            @elseif ($stage === 'Ready to finalize')
                <p>{{ $subjectCount }} confirmed {{ $subjectCount === 1 ? 'subject' : 'subjects' }} · {{ (float) $case->currentProposalVersion->items->sum('units_snapshot') }} units</p>
            @endif
        @endif
        <x-filament::button tag="a" color="gray" size="sm" :href="\App\Filament\Resources\Enrollments\EnrollmentResource::getUrl('view', ['record' => $case, 'queue' => $getLivewire()->activeTab])" icon="heroicon-m-arrow-right" icon-position="after">
            {{ $action }}<span class="sr-only"> for {{ $learner }}</span>
        </x-filament::button>
    </div>
</article>
