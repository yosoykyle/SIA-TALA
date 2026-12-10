@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php
    $money = fn ($amount) => $amount === null ? 'Unavailable' : 'PHP '.number_format((float) $amount, 2);
    $deadline = $proposal->items->map(fn ($item) => $item->reservation?->deadline)->filter()->sort()->first();
    $deadlineScope = $deadline ? 'Class places held until '.\Carbon\CarbonImmutable::parse($deadline)->timezone(config('app.display_timezone'))->format('M j, Y · g:i A') : null;
@endphp
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')

    <x-servitech-task-state
        class="servitech-task-state--lead"
        heading="Waiting for confirmation"
        description="The student can review these subjects in Enrollment. Use Confirmation at your office when the student confirms in person."
        :scope="$deadlineScope"
        icon="heroicon-o-clock"
        :attention="true"
    >
        <x-slot:details>
            <x-workflow-handoff current-owner="Student" current-task="Confirm subjects" next-owner="System" next-task="Enroll once paid" current-icon="heroicon-o-user" next-icon="heroicon-o-check-badge" />
        </x-slot:details>

        <x-slot:footer>
            {{ $this->getAction('recordAssistedConfirmation', isMounting: false) }}
            {{ $this->getAction('prepareProposal', isMounting: false)->label('Change subjects')->color('gray')->outlined() }}
        </x-slot:footer>
    </x-servitech-task-state>

    <section class="tala-task-surface accounting-balance-bar" aria-labelledby="payment-heading">
        <h2 id="payment-heading" class="sr-only">Enrollment payment</h2>
        <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
            <div @class(['accounting-balance-bar__metric', 'is-cleared' => $requirement['state'] === 'Cleared', 'is-due' => $requirement['state'] !== 'Cleared'])>
                <dt>Enrollment payment</dt>
                <dd>
                    @if ($requirement['state'] === 'Cleared')
                        Cleared
                        <span class="accounting-kpi-sub">Requirement satisfied</span>
                    @else
                        {{ $money($requirement['balance']) }}
                        <span class="accounting-kpi-sub">Still needed</span>
                    @endif
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Total charges</dt>
                <dd>
                    {{ $money($assessment?->total) }}
                    <span class="accounting-kpi-sub">Required: {{ $money($requirement['total']) }}</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Applied payments</dt>
                <dd>
                    {{ $money((float) $requirement['payment_applied'] + (float) $requirement['coverage_applied']) }}
                    <span class="accounting-kpi-sub">Accounting reviews payments &amp; coverage</span>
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
        <x-slot:description>{{ $proposal->items->count() }} subjects · {{ (float) $proposal->items->sum('units_snapshot') }} units · Saving subject changes releases current class places and requires new confirmation.</x-slot:description>
        <x-enrollment-proposal-explanation :enrollment="$case" :proposal="$proposal" audience="registrar" />
        @include('filament.admin.enrollments.subjects', ['sourceKey' => 'waiting'])
        @foreach ($proposal->items->where('scheduling_treatment_snapshot', \App\Models\CourseSpecification::SchedulingExternallyArranged) as $item)
            <p class="registrar-case-meta">{{ $item->course_code_snapshot }} is externally arranged and has no recurring meeting.</p>
        @endforeach
    </x-filament::section>

    <x-filament::section icon="heroicon-o-calendar-days" icon-color="primary" compact>
        <x-slot:heading>Schedule</x-slot:heading>
        @if ($schedule && $schedule['meetings'] !== [])
            <x-enrollment-schedule :presentation="$schedule" :source-key="'registrar-waiting-'.$proposal->id" />
        @else
            <p class="registrar-case-meta">No recurring meetings are recorded for these subjects.</p>
        @endif
    </x-filament::section>
</div>
