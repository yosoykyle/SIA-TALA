@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php
    $regularBlocker = $this->regularPreparationBlocker();
    $waitingForFeePlan = $regularBlocker !== null && app(\App\Actions\Enrollment\RetryStandardRegistrationPreparation::class)->waitingForFeePlan($case);
    $draftDescription = ! $placementCurrent
        ? 'Reserve seats before sending these subjects to the student.'
        : ($requirement['state'] === 'Unavailable'
            ? 'Seats are reserved. Accounting must record the assessment before the student can confirm.'
            : 'Seats and assessment are ready. Send these subjects to the student for confirmation.');
    $notSentNote = $placementCurrent && $requirement['state'] !== 'Unavailable' && str_starts_with((string) $case->status_reason, \App\Actions\Finance\CreateAssessmentFromPublishedFeePlan::NotSentReasonPrefix)
        ? \Illuminate\Support\Str::after((string) $case->status_reason, \App\Actions\Finance\CreateAssessmentFromPublishedFeePlan::NotSentReasonPrefix)
        : null;
@endphp
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')

    {{-- #117: a regular case that stopped before sending is finished by TALA, not sent by hand. --}}
    @if ($regularBlocker !== null)
        @include('filament.admin.enrollments.auto-preparation')
    @else
        <x-servitech-task-state
            class="servitech-task-state--lead"
            heading="Review subjects"
            :description="$draftDescription"
            icon="heroicon-o-clipboard-document-check"
            :attention="true"
            :note="$notSentNote"
            note-label="Not sent automatically"
        >
            @if ($placementCurrent && $requirement['state'] === 'Unavailable')
                <x-slot:details>
                    <x-workflow-handoff
                        current-owner="Accounting"
                        current-area="Record assessment"
                        current-task="Accounting records the approved charges and payment schedule for this selection."
                        next-owner="Student"
                        :next-area="$case->selection_basis === \App\Models\Enrollment::SelectionStandardCurriculum ? 'Pay fees' : 'Confirm subjects'"
                        :next-task="$case->selection_basis === \App\Models\Enrollment::SelectionStandardCurriculum ? 'Pay fees (subjects are sent and confirmed automatically after assessment).' : 'Confirm subjects (auto-sent after assessment).'"
                    />
                </x-slot:details>
            @endif

            <x-slot:footer>
                @if (! $placementCurrent)
                    {{ $this->getAction('placeProposal', isMounting: false) }}
                @elseif ($requirement['state'] !== 'Unavailable')
                    {{ $this->getAction('issueProposal', isMounting: false) }}
                @endif
                {{ $this->getAction('prepareProposal', isMounting: false) }}
            </x-slot:footer>
        </x-servitech-task-state>
    @endif

    <section class="tala-task-surface accounting-balance-bar" aria-labelledby="draft-accounting-heading">
        <h2 id="draft-accounting-heading" class="sr-only">{{ $assessment === null ? 'Accounting status' : 'Enrollment payment' }}</h2>
        <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
            <div @class(['accounting-balance-bar__metric', 'is-cleared' => $requirement['state'] === 'Cleared'])>
                <dt>{{ $assessment === null ? 'Accounting status' : 'Enrollment payment' }}</dt>
                <dd>
                    @if ($waitingForFeePlan)
                        Fee Plan not published
                        <span class="accounting-kpi-sub">Accounting publishes Fee Plan first</span>
                    @elseif ($requirement['state'] === 'Unavailable')
                        Assessment needed
                        <span class="accounting-kpi-sub">Accounting records charges</span>
                    @else
                        {{ $requirement['state'] === 'Cleared' ? 'Cleared' : 'PHP '.number_format((float) $requirement['balance'], 2) }}
                        <span class="accounting-kpi-sub">{{ $requirement['state'] === 'Cleared' ? 'Requirement satisfied' : 'Needed for enrollment' }}</span>
                    @endif
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Total charges</dt>
                <dd>
                    {{ $assessment !== null ? 'PHP '.number_format((float) $assessment->total, 2) : 'Pending' }}
                    <span class="accounting-kpi-sub">{{ $assessment !== null ? 'Active assessment' : 'Not yet assessed' }}</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Seat placement</dt>
                <dd>
                    {{ $placementCurrent ? 'Reserved' : 'Not reserved' }}
                    <span class="accounting-kpi-sub">{{ $placementCurrent ? 'Class places held' : 'Reserve seats to proceed' }}</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Selected load</dt>
                <dd>
                    {{ $proposal->items->count() }} {{ \Illuminate\Support\Str::plural('subject', $proposal->items->count()) }}
                    <span class="accounting-kpi-sub">{{ (float) $proposal->items->sum('units_snapshot') }} units</span>
                </dd>
            </div>
        </dl>
    </section>

    <x-filament::section icon="heroicon-o-book-open" icon-color="primary" compact>
        <x-slot:heading>Subjects</x-slot:heading>
        <x-slot:description>{{ $proposal->items->count() }} subjects · {{ (float) $proposal->items->sum('units_snapshot') }} units</x-slot:description>
        <x-enrollment-proposal-explanation :enrollment="$case" :proposal="$proposal" audience="registrar" />
        @include('filament.admin.enrollments.subjects', ['sourceKey' => 'draft'])
    </x-filament::section>

    <x-filament::section icon="heroicon-o-calendar-days" icon-color="primary" compact>
        <x-slot:heading>Schedule</x-slot:heading>
        @if ($schedule && $schedule['meetings'] !== [])
            <x-enrollment-schedule :presentation="$schedule" :source-key="'registrar-draft-'.$proposal->id" />
        @else
            <p class="registrar-case-meta">These subjects have no recurring meetings. Check the arranged schedule with the responsible office.</p>
        @endif
    </x-filament::section>
</div>
