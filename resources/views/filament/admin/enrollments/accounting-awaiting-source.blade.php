@php
    $outcome = $case->canonical_outcome;
    $ended = in_array($outcome, [...\App\Models\Enrollment::cancelledOutcomes(), \App\Models\Enrollment::OutcomeNotEnrolled], true);
    $officiallyEnrolled = $outcome === \App\Models\Enrollment::OutcomeOfficiallyEnrolled;
    $statusLabel = \App\Actions\Finance\AccountingDisplay::enrollmentOutcomeLabel($outcome);
@endphp
<section class="accounting-awaiting-summary tala-task-surface" aria-labelledby="accounting-awaiting-heading">
    <div class="accounting-awaiting-message">
        <x-filament::icon :icon="$ended ? 'heroicon-o-archive-box' : ($officiallyEnrolled ? 'heroicon-o-exclamation-circle' : 'heroicon-o-clock')" class="accounting-awaiting-icon" aria-hidden="true" />
        <div>
            <h2 id="accounting-awaiting-heading">{{ $ended ? 'Enrollment ended' : ($officiallyEnrolled ? 'Account review needed' : 'Waiting for the Registrar') }}</h2>
            <p>
                @if ($ended)
                    This enrollment is {{ $statusLabel }}. No current account source is recorded for it.
                @elseif ($officiallyEnrolled)
                    The enrollment is official, but no term account is recorded. Review the enrollment record before taking any accounting action.
                @else
                    The subjects and reserved classes need a Registrar update before Accounting can prepare charges.
                @endif
            </p>
        </div>
    </div>

    @if (! $ended && ! $officiallyEnrolled)
        <x-workflow-handoff compact current-owner="Registrar" current-task="Prepare subjects" next-owner="Accounting" next-task="Prepare charges" next-icon="heroicon-o-banknotes" />
    @endif
</section>
