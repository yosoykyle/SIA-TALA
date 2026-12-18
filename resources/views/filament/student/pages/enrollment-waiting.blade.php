@php
    $seatDeadline = $proposal?->items->map(fn ($item) => $item->reservation?->deadline)->filter()->min();
    $subjectCount = $proposal?->items->count() ?? 0;
@endphp
<div class="student-registration learner-status-page">
    <section id="enrollment-status-card" class="student-enrollment-status-card tala-task-surface student-card--two-tone" aria-labelledby="waiting-heading" role="status">
        <div class="student-card__body">
            <div class="student-card__header">
                <h2 id="waiting-heading">Your payment is cleared — Registrar review needed</h2>
                <x-filament::badge color="warning" size="sm">Needs Registrar attention</x-filament::badge>
            </div>
            <p>Your subjects are confirmed and your enrollment fee is cleared, but automatic enrollment could not finish yet. The <strong>Registrar</strong> is reviewing the remaining enrollment check — no additional payment is needed.</p>
            <x-workflow-handoff current-owner="Registrar" current-task="Resolve enrollment issue" next-owner="You" next-task="View registration & COR" current-icon="heroicon-o-clipboard-document-check" next-icon="heroicon-o-document-text" />
            <dl class="learner-money">
                <div><dt>Subjects confirmed</dt><dd><span class="tala-tabular-nums">{{ $subjectCount }} {{ $subjectCount === 1 ? 'subject' : 'subjects' }} · {{ (float) $proposal?->items->sum('units_snapshot') }} units</span></dd></div>
                <div><dt>Enrollment payment</dt><dd>{{ ($paymentRequirement['satisfaction_basis'] ?? '') === 'NoPaymentRequired' ? 'No payment required' : 'Requirement met' }}</dd></div>
            </dl>
            @if ($seatDeadline)<p class="student-card__meta">Your temporary seat reservations are held until {{ $seatDeadline->timezone(config('app.display_timezone'))->format('M j, Y · g:i A') }}.</p>@endif
        </div>
        <div class="student-card__footer">
            <div class="student-card__actions">
                <x-filament::button wire:click="$refresh" color="gray" outlined icon="heroicon-o-arrow-path">Refresh enrollment</x-filament::button>
                @if ($isStudent)<x-filament::button tag="a" size="sm" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>@endif
            </div>
        </div>
    </section>
    @if ($proposal && $proposal->items->isNotEmpty())
        @include('filament.student.pages.enrollment-subjects', ['preparing' => false, 'subjectsHeading' => 'Confirmed subjects', 'showSummary' => false])
    @elseif ($enrollment)
        <x-enrollment-proposal-explanation :enrollment="$enrollment" :proposal="$proposal" :audience="($isStudent ?? false) ? 'student' : 'applicant'" />
    @endif
    @if ($schedulePresentation && $schedulePresentation['meetings'] !== [])
        @php
            $waitingMeetingCount = count($schedulePresentation['meetings']);
        @endphp
        <x-supporting-details
            prominent
            icon="heroicon-o-calendar-days"
            summary="Reserved schedule"
            :badge="$waitingMeetingCount.' '.\Illuminate\Support\Str::plural('class', $waitingMeetingCount)"
        >
            <x-enrollment-schedule :presentation="$schedulePresentation" :source-key="'proposal-'.$proposal->id" />
        </x-supporting-details>
    @endif
    <x-enrollment-email-retry :action="$this->resendRegistrationEmailAction" />
</div>
