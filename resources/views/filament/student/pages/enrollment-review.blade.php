<div class="student-registration student-review">
    @if ($reservationDeadline)
        <p class="student-review-deadline">Temporary seat reservations are held until {{ $reservationDeadline->timezone(config('app.display_timezone'))->format('F j, Y · g:i A') }}.</p>
    @endif
    <div class="student-review-layout">
        <div class="student-review-subjects">
            @include('filament.student.pages.enrollment-subjects', ['preparing' => false])
        </div>
        <aside id="enrollment-payment" class="student-review-payment tala-task-surface student-card--two-tone" aria-label="Fees and confirmation">
            <div class="student-card__body">
                <h2>Enrollment payment</h2>
                @if (($paymentRequirement['state'] ?? '') === 'Cleared')
                    <p class="student-review-amount">Requirement met</p>
                    <p>{{ ($paymentRequirement['satisfaction_basis'] ?? '') === 'NoPaymentRequired' ? 'No enrollment payment is required.' : 'Payment or approved coverage satisfies the enrollment requirement.' }}</p>
                @else
                    <p class="student-review-amount tala-tabular-nums">{{ $money($paymentRequirement['balance']) }}</p>
                @endif
                <dl class="learner-money">
                    <div><dt>Total term fees</dt><dd>{{ $money($assessment->total) }}</dd></div>
                </dl>
                @php
                    $reviewLineCount = $assessment->lines->count();
                @endphp
                <x-supporting-details
                    data-enrollment-fee-details
                    inset
                    icon="heroicon-o-receipt-percent"
                    summary="Fee breakdown and payment dates"
                    :badge="$reviewLineCount.' '.\Illuminate\Support\Str::plural('item', $reviewLineCount)"
                >
                    <div class="student-registration-details">
                        <dl class="learner-money">@foreach ($assessment->lines as $line)<div wire:key="review-line-{{ $line->id }}"><dt>{{ $line->description_snapshot }}</dt><dd>{{ $money($line->amount) }}</dd></div>@endforeach</dl>
                        @foreach ($assessment->obligations as $obligation)<p wire:key="review-obligation-{{ $obligation->id }}">{{ $obligation->label }} · <span class="tala-tabular-nums">{{ $money($obligation->amount) }}</span><br>Due {{ $obligation->due_at?->timezone(config('app.display_timezone'))->format('M j, Y · g:i A') ?? 'date unavailable' }}</p>@endforeach
                    </div>
                </x-supporting-details>
            </div>
            <div class="student-card__footer">
                <div class="student-card__actions">
                    {{ $this->confirmProposalAction }}
                </div>
                <p class="student-card__meta">{{ ($paymentRequirement['state'] ?? '') === 'Cleared' ? 'The Registrar completes official enrollment after you confirm.' : 'Pay after confirming. The Registrar completes official enrollment.' }}</p>
            </div>
        </aside>
    </div>
    @if ($isStudent && $schedulePresentation && $schedulePresentation['meetings'] !== [])
        @php
            $reviewMeetingCount = count($schedulePresentation['meetings']);
        @endphp
        <x-supporting-details
            prominent
            icon="heroicon-o-calendar-days"
            summary="Proposed schedule"
            :badge="$reviewMeetingCount.' '.\Illuminate\Support\Str::plural('class', $reviewMeetingCount)"
        >
            <x-enrollment-schedule :presentation="$schedulePresentation" :source-key="'proposal-'.$proposal->id" />
        </x-supporting-details>
    @endif
    @include('filament.student.pages.enrollment-help')
</div>
