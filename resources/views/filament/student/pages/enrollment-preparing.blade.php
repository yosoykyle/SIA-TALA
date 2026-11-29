<div class="student-registration">
    <div class="student-enrollment-task-layout">
        <section class="student-enrollment-task tala-task-surface student-card--two-tone" aria-labelledby="preparing-heading">
            <div class="student-card__body">
                @if (($regularWaiting ?? null) !== null)
                    {{-- #117: regular subjects are reserved automatically; only the fees are still missing. --}}
                    <h2 id="preparing-heading">Your subjects are reserved</h2>
                    @if ($regularWaiting['fee_plan'])
                        <p>Fees for this term are not set yet. Once Accounting publishes them, TALA assesses your subjects automatically and you can pay.</p>
                    @else
                        <p>TALA is finishing your enrollment. The Registrar can see what is holding it up.</p>
                    @endif
                    <p>No action is needed from you yet. TALA confirms your subjects for you, so you will go straight to payment.</p>
                @else
                    <h2 id="preparing-heading">{{ $assessment && (int) $assessment->source_proposal_version_id === (int) $proposal->id ? 'Waiting for Registrar review' : 'Waiting for Registrar and Accounting' }}</h2>
                    <p>The Registrar is arranging your classes.@if (! $assessment || (int) $assessment->source_proposal_version_id !== (int) $proposal->id) Accounting will prepare your fees.@endif</p>
                    <p>No action is needed from you yet. You can confirm when your classes and fees are ready.</p>
                @endif
                @if (($readiness['shortages'] ?? []) !== [])
                    <ul class="student-registration-shortages">@foreach ($readiness['shortages'] as $shortage)<li><strong>{{ $shortage['course'] }} · {{ $shortage['section'] }}</strong><p>{{ $shortage['recovery'] }} Contact {{ $shortage['owner'] }}.</p></li>@endforeach</ul>
                @endif
            </div>
            <div class="student-card__footer">
                <div class="student-card__actions">
                    <x-filament::button wire:click="$refresh" color="gray" outlined icon="heroicon-o-arrow-path">Refresh enrollment</x-filament::button>
                </div>
            </div>
        </section>
        @if ($assessment && (int) $assessment->source_proposal_version_id === (int) $proposal->id)
            @include('filament.student.pages.enrollment-fees')
        @endif
    </div>
    @include('filament.student.pages.enrollment-subjects', ['preparing' => true])
    @if ($isStudent && $schedulePresentation && $schedulePresentation['meetings'] !== [])
        @php
            $preparingMeetingCount = count($schedulePresentation['meetings']);
        @endphp
        <x-supporting-details
            prominent
            icon="heroicon-o-calendar-days"
            summary="Preview schedule"
            description="Proposed meetings may change before confirmation."
            :badge="$preparingMeetingCount.' '.\Illuminate\Support\Str::plural('class', $preparingMeetingCount)"
        >
            <x-enrollment-schedule :presentation="$schedulePresentation" :source-key="'proposal-'.$proposal->id" />
        </x-supporting-details>
    @endif
    @include('filament.student.pages.enrollment-help')
</div>
