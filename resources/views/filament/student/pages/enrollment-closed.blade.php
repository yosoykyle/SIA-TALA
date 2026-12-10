@php
    $outcomeLabel = match ($enrollment->canonical_outcome) {
        \App\Models\Enrollment::OutcomeCancelledByLearner => 'Cancelled by you',
        \App\Models\Enrollment::OutcomeCancelledByRegistrar => 'Cancelled by the Registrar',
        \App\Models\Enrollment::OutcomeNotEnrolled => 'Not enrolled this term',
        default => 'Cancelled',
    };
    $closedOn = $enrollment->cancelled_at?->timezone(config('app.display_timezone'))->format('F j, Y');
    $closedMoney = fn ($value): string => $value === null ? 'None recorded' : 'PHP '.number_format((float) $value, 2);
@endphp
<div class="student-registration learner-status-page">
    <section class="student-enrollment-status-card tala-task-surface student-card--two-tone" aria-labelledby="closed-heading">
        <div class="student-card__body">
            <div class="student-card__header">
                <h2 id="closed-heading">{{ $outcomeLabel }}</h2>
                <x-filament::badge color="danger" size="sm">Enrollment closed</x-filament::badge>
            </div>
            <p>{{ $closedOn ? 'This enrollment was closed on '.$closedOn.'.' : 'This enrollment is closed.' }} Its temporary seats were released.</p>
            <p>Contact the Registrar to ask about reopening your enrollment. Your previous classes and enrollment approval need to be checked again.</p>
        </div>
        @if ($isStudent)
            <div class="student-card__footer">
                <div class="student-card__actions">
                    <x-filament::button tag="a" size="sm" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>
                </div>
            </div>
        @endif
    </section>
    <x-supporting-details
        prominent
        icon="heroicon-o-archive-box"
        summary="What stays on record"
    >
        <p class="student-card__meta">Money already verified stays on your account. Closing the enrollment does not refund it.</p>
        <dl class="learner-money">
            <div><dt>Verified payments</dt><dd>{{ $closedMoney($paymentRequirement['payment_applied'] ?? null) }}</dd></div>
            <div><dt>Approved coverage</dt><dd>{{ $closedMoney($paymentRequirement['coverage_applied'] ?? null) }}</dd></div>
            <div><dt>Confirmed subjects</dt><dd>{{ $confirmed && $proposal ? $proposal->items->count() : 'None confirmed' }}</dd></div>
        </dl>
    </x-supporting-details>
    <x-enrollment-email-retry :action="$this->resendRegistrationEmailAction" />
</div>
