<section class="tala-task-surface accounting-pending-card accounting-review-task" aria-labelledby="account-review-heading">
    @if ($reviewState === 'ended')
        @php($ended = in_array($case->canonical_outcome, \App\Models\Enrollment::reopenableOutcomes(), true))
        <header class="accounting-pending-card__header">
            <h2 id="account-review-heading">{{ $ended ? 'Registration ended — Accounting review required' : 'Registration outcome unavailable' }}</h2>
            @if ($ended)
                <x-filament::badge color="warning">{{ \App\Actions\Finance\AccountingDisplay::enrollmentOutcomeLabel($case->canonical_outcome) }}</x-filament::badge>
            @endif
        </header>
        <div class="accounting-pending-card__body">
            @unless ($ended)
                <p>Registrar must verify the registration outcome before enrollment can proceed.</p>
            @endunless
            <p class="accounting-payment-row__meta">Recorded payments, approved coverage and scheduled fees remain on this account. Review the school's financial decision before making a change. Cancellation does not create a refund or transfer.</p>
            @if ($case->status_reason)<p>{{ $case->status_reason }}</p>@endif
            <div class="accounting-action-row"><x-filament::button tag="a" href="#account-audit-disclosure" :spa-mode="false" color="gray">Review financial history</x-filament::button></div>
        </div>
    @elseif ($reviewState === 'reconciliation')
        <header class="accounting-pending-card__header">
            <h2 id="account-review-heading">Match earlier payments and coverage</h2>
        </header>
        <div class="accounting-pending-card__body">
            <p class="accounting-payment-row__meta">Match earlier payments and approved coverage to the current payment schedule. The amount due stays unavailable until those matches are recorded.</p>
            <dl class="accounting-details-grid accounting-review-inset">
                <div><dt>Earlier payments</dt><dd>{{ \App\Actions\Finance\AccountingDisplay::money($position['retained_payment']) }}</dd></div>
                <div><dt>Earlier approved coverage</dt><dd>{{ \App\Actions\Finance\AccountingDisplay::money($position['retained_coverage']) }}</dd></div>
            </dl>
            <div class="accounting-action-row">{{ $this->getAction('reconcileAssessmentEffects', isMounting: false) }}</div>
        </div>
    @elseif ($reviewState === 'drop')
        <header class="accounting-pending-card__header">
            <h2 id="account-review-heading">Review the Course Drop financial effect</h2>
        </header>
        <div class="accounting-pending-card__body">
            <p>{{ $sources['course_drop']->courseEnrollment?->termOffering?->curriculumEntry?->courseSpecification?->title ?? 'Recorded subject removal' }} · {{ $sources['course_drop']->courseEnrollment?->section?->code }}</p>
            <p class="accounting-payment-row__meta">The academic change is recorded. Review the approved financial result; a Course Drop does not calculate a refund or reduce charges.</p>
            <div class="accounting-action-row">{{ $this->getAction('recordIndividualAssessment', isMounting: false) }}</div>
            <section class="tala-context-inset accounting-source-details"><h3>Recorded change</h3><p>{{ $sources['course_drop']->reason }}</p><p>Earlier registration and certificate records remain in history.</p></section>
        </div>
    @elseif ($reviewState === 'adjustment')
        <header class="accounting-pending-card__header">
            <h2 id="account-review-heading">{{ $adjustmentFinanceReady ? 'Financial result ready for Registrar' : ($pendingAdjustment->state === \App\Models\RegistrationProposalVersion::StateConfirmed ? 'Review the confirmed registration change' : 'Waiting for the confirmed registration change') }}</h2>
        </header>
        <div class="accounting-pending-card__body">
            @if ($change['valid'])
                <p>{{ $change['after']?->course_title_snapshot }} · {{ $change['before']?->section?->code ?? 'New subject' }} &rarr; {{ $change['after']?->section?->code }}</p>
            @else
                <p>Registrar must prepare one exact Add or replacement before Accounting reviews the financial result.</p>
            @endif
            <p class="accounting-payment-row__meta">{{ $adjustmentFinanceReady ? 'The recorded financial result is ready. The Registrar can now finalize this subject change.' : ($pendingAdjustment->state === \App\Models\RegistrationProposalVersion::StateConfirmed ? 'The student confirmed this change. Current official subjects stay unchanged until Registrar applies it.' : 'Current official subjects stay unchanged until the student confirms the change and Registrar applies it.') }}</p>
            @if ($pendingAdjustment->state === \App\Models\RegistrationProposalVersion::StateConfirmed && $change['valid'] && ! $adjustmentFinanceReady)
                <div class="accounting-action-row">
                    {{ $this->getAction('confirmNoAdditionalCost', isMounting: false) }}
                    {{ $this->getAction('recordIndividualAssessment', isMounting: false)->color('gray') }}
                </div>
            @endif
            <section class="tala-context-inset accounting-source-details"><h3>Change source</h3><p>Registration proposal · {{ \App\Actions\Finance\AccountingDisplay::proposalStateLabel($pendingAdjustment->state) }}</p><p>Registrar owns the official subject and certificate change. Accounting records only its approved financial result.</p></section>
        </div>
    @else
        <header class="accounting-pending-card__header">
            <h2 id="account-review-heading">No active charges recorded yet</h2>
        </header>
        <div class="accounting-pending-card__body">
            <p>{{ $position['reason'] ?? 'Record an assessment and required enrollment payment before the balance can be calculated.' }}</p>
            <p class="accounting-payment-row__meta">Review the registration and assessment sources with Registrar. Recorded charges and payment history remain available; this is not a zero or cleared balance.</p>
            <div class="accounting-action-row">
                {{ $this->getAction('createAssessment', isMounting: false) }}
                {{ $this->getAction('recordIndividualAssessment', isMounting: false)->color('gray') }}
                @if (! ($this->getAction('createAssessment', isMounting: false)?->isVisible() ?? false) && \App\Filament\Resources\FeePlans\FeePlanResource::canAccess())
                    <x-filament::button tag="a" color="gray" icon="heroicon-o-document-currency-dollar" :href="\App\Filament\Resources\FeePlans\FeePlanResource::getUrl('index')">Open Fee Plans</x-filament::button>
                @endif
            </div>
        </div>
    @endif
</section>
