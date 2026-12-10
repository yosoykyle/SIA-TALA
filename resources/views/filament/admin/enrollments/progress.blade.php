@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php
    $isBlocked = $progressView === 'placement-recovery' && ($requirement['state'] ?? null) === 'Cleared';
    $taskDescription = match (true) {
        $progressView === 'assessment-recovery' => 'Accounting must resolve the current assessment for these reserved subjects.'
            .($proposal->confirmation === null ? ' The student can confirm when the charges are available.' : ' Student confirmation remains recorded.'),
        $progressView === 'placement-recovery' => ($isBlocked ? 'Enrollment payment is already cleared (no repayment needed), but automatic enrollment could not finish because class placement needs attention. ' : '')
            .($canReserve ? 'Check current capacity and schedule before reserving these classes again.' : 'Prepare updated subjects using the current timetable, eligibility and available classes.'),
        default => 'Accounting verifies submitted receipts and onsite payments; official enrollment completes automatically once cleared.',
    };
    $seatNote = $reservationDeadline ? 'Seats held until '.\App\Support\DisplayDateTime::format($reservationDeadline) : null;
    $paidAndCoverage = (float) $requirement['payment_applied'] + (float) $requirement['coverage_applied'];
@endphp
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')

    <x-servitech-task-state
        class="servitech-task-state--lead"
        :heading="$taskTitle"
        :description="$taskDescription"
        :scope="$seatNote"
        :icon="$progressView === 'placement-recovery' ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-banknotes'"
        :badge="$isBlocked ? 'Paid · Auto-enrollment blocked' : null"
        badge-color="warning"
        :blocked="$isBlocked"
        :attention="! $isBlocked"
        :note="$progressView === 'placement-recovery' && $proposal->confirmation !== null ? 'Student confirmation remains recorded. A changed subject selection requires a new confirmation.' : null"
    >
        @if ($progressView === 'placement-recovery' && $readiness['shortages'] !== [])
            <x-slot:details>
                <ul class="registrar-case-shortages">
                    @foreach ($readiness['shortages'] as $shortage)
                        <li><strong>{{ $shortage['course'] }} · {{ $shortage['section'] }}</strong><p>No available seats.@if ($shortage['alternatives'] !== []) Alternatives: {{ implode(', ', $shortage['alternatives']) }}.@endif</p></li>
                    @endforeach
                </ul>
            </x-slot:details>
        @elseif ($progressView === 'assessment-recovery')
            <x-slot:details>
                <x-workflow-handoff current-owner="Accounting" current-task="Review charges" next-owner="Registrar" next-task="Continue enrollment review" current-icon="heroicon-o-banknotes" next-icon="heroicon-o-clipboard-document-check" />
            </x-slot:details>
        @elseif ($progressView !== 'placement-recovery' && $paymentReview)
            <x-slot:details>
                <x-workflow-handoff current-owner="Accounting" current-task="Review payment" next-owner="System" next-task="Auto-finalize & issue COR" current-icon="heroicon-o-banknotes" next-icon="heroicon-o-check-badge" />
            </x-slot:details>
        @endif

        <x-slot:footer>
            @if ($progressView === 'placement-recovery')
                {{ $this->getAction($canReserve ? 'placeProposal' : 'prepareProposal', isMounting: false) }}
                @if ($canReserve)
                    {{ $this->getAction('prepareProposal', isMounting: false)->color('gray')->outlined() }}
                @endif
            @elseif ($progressView === 'payment-waiting')
                <x-filament::button wire:click="$refresh" wire:loading.attr="disabled" color="gray" outlined size="sm" icon="heroicon-o-arrow-path">Refresh status</x-filament::button>
            @endif
        </x-slot:footer>
    </x-servitech-task-state>

    <section class="tala-task-surface accounting-balance-bar" aria-labelledby="progress-payment-heading">
        <h2 id="progress-payment-heading" class="sr-only">Enrollment payment</h2>
        <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
            <div @class(['accounting-balance-bar__metric', 'is-cleared' => $requirement['state'] === 'Cleared', 'is-due' => $requirement['state'] !== 'Cleared' && $requirement['state'] !== 'Unavailable'])>
                <dt>Enrollment payment</dt>
                <dd>
                    @if ($requirement['state'] === 'Unavailable')
                        Unavailable
                        <span class="accounting-kpi-sub">Current assessment unavailable</span>
                    @elseif ($requirement['state'] === 'Cleared')
                        Cleared
                        <span class="accounting-kpi-sub">Requirement satisfied</span>
                    @else
                        PHP {{ number_format((float) $requirement['balance'], 2) }}
                        <span class="accounting-kpi-sub">Still needed for enrollment</span>
                    @endif
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Required for enrollment</dt>
                <dd>
                    {{ $requirement['state'] === 'Unavailable' ? 'Unavailable' : 'PHP '.number_format((float) $requirement['total'], 2) }}
                    <span class="accounting-kpi-sub">{{ $assessment !== null ? 'Total term charges: PHP '.number_format((float) $assessment->total, 2) : 'Pending assessment' }}</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Applied payments</dt>
                <dd>
                    {{ $requirement['state'] === 'Unavailable' ? '—' : 'PHP '.number_format($paidAndCoverage, 2) }}
                    <span class="accounting-kpi-sub">{{ $requirement['later_obligation'] ? 'Later term fees separate' : 'Verified payments & coverage' }}</span>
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
        <x-slot:heading>{{ $progressView === 'placement-recovery' ? 'Subjects to review' : ($proposal->confirmation !== null ? 'Confirmed subjects' : 'Proposed subjects') }}</x-slot:heading>
        <x-slot:description>{{ $proposal->items->count() }} subjects · {{ (float) $proposal->items->sum('units_snapshot') }} units</x-slot:description>
        <x-enrollment-proposal-explanation :enrollment="$case" :proposal="$proposal" audience="registrar" />
        @include('filament.admin.enrollments.subjects', ['sourceKey' => 'progress'])
    </x-filament::section>

    <x-supporting-details summary="Proposed schedule" icon="heroicon-o-calendar-days" :description="$schedule && $schedule['meetings'] !== [] ? 'Weekly class timetable for these subjects' : 'No recurring meetings recorded'">
        @if ($schedule && $schedule['meetings'] !== [])
            <x-enrollment-schedule :presentation="$schedule" :source-key="'registrar-progress-'.$proposal->id" />
        @else
            <p class="registrar-case-meta">These subjects have no recurring meetings. Check the arranged schedule with the responsible office.</p>
        @endif
    </x-supporting-details>
</div>
