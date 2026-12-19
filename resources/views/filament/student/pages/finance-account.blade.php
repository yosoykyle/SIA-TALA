@php
    $available = ($accountData['available'] ?? false) && ($position['state'] ?? 'Unavailable') !== 'Unavailable';
    $endedRegistration = (bool) ($isEndedRegistration ?? in_array(data_get($accountData, 'account.enrollment.canonical_outcome'), \App\Models\Enrollment::cancelledOutcomes(), true));
    $completedStudent = (bool) ($isCompletedStudent ?? (data_get($accountData, 'account.enrollment.studentProfile.lifecycle_status') === \App\Models\StudentProfile::LifecycleCompleted));
    $due = $available && ! $endedRegistration && ! $completedStudent && (float) $position['current_due'] > 0;
    $latestPending = ! $endedRegistration && $latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateSubmitted;
    $latestRejected = ! $endedRegistration && ! $completedStudent && $latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateRejected && $due;
    $later = $available ? collect($position['obligations'])->where('is_due', false)->sum('balance') : null;
    $resolvedHowToPayDisplay = is_array($howToPayDisplay ?? null)
        ? $howToPayDisplay
        : data_get($accountData, 'how_to_pay_display', data_get($accountData, 'where_to_pay_display'));
    $hasElectronicChannels = is_bool($hasEnabledDigitalPaymentChannels ?? null)
        ? $hasEnabledDigitalPaymentChannels
        : (bool) (data_get($accountData, 'has_enabled_digital_channels')
            ?? data_get($resolvedHowToPayDisplay, 'hasEnabledDigitalChannels', collect(data_get($resolvedHowToPayDisplay, 'electronicChannels', []))->isNotEmpty()));
    $cashChannel = is_array($resolvedHowToPayDisplay['cashChannel'] ?? null) ? $resolvedHowToPayDisplay['cashChannel'] : null;
    $financialHolds = $activeFinancialHolds ?? collect();
    $hasFinancialHolds = $financialHolds->isNotEmpty();
@endphp
<div class="student-finance student-finance-workspace">
    @if ($hasFinancialHolds)
        <x-tala-access-alert variant="warning" title="Prior-balance financial hold on your account" class="student-finance-hold-banner">
            @foreach ($financialHolds as $hold)
                <p>{{ $hold->studentFacingMessage() }}</p>
                @if (filled($hold->reason) && $hold->reason !== $hold->studentFacingMessage() && $hold->reason !== $hold->staff_only_reason)
                    <p class="student-finance-hold-note"><strong>Hold note:</strong> {{ $hold->reason }}</p>
                @endif
            @endforeach
            <p class="student-finance-secondary">This prior-balance hold may block next-term enrollment and official record releases (such as your TOR or graduation clearance). Please coordinate with the Accounting Office; Accounting or the Registrar will lift the hold once settled.</p>
        </x-tala-access-alert>
    @endif
    @if (($unpaidPriorSummary['has_unpaid_balance'] ?? false) === true)
        @php
            $priorAccountsToSettle = $unpaidPriorSummary['accounts'] ?? [];
            $activePriorPn = $unpaidPriorSummary['active_promissory_note'] ?? null;
            $pendingPriorPn = $unpaidPriorSummary['pending_promissory_note'] ?? null;
            $declinedPriorPn = $unpaidPriorSummary['latest_declined_promissory_note'] ?? null;
            $declinedPriorReason = $unpaidPriorSummary['latest_declined_reason'] ?? null;
            $firstPriorRow = $priorAccountsToSettle[0] ?? null;
            $hasMultiplePriorAccounts = count($priorAccountsToSettle) > 1;
        @endphp
        <x-servitech-task-state
            :attention="(bool) $activePriorPn || (bool) $pendingPriorPn"
            :blocked="! $activePriorPn && ! $pendingPriorPn"
            :heading="'Unpaid prior-term balance ('.$money($unpaidPriorSummary['total_unpaid']).')'"
            :badge="$activePriorPn ? 'Promissory note active' : ($pendingPriorPn ? 'Promissory note pending review' : ($declinedPriorPn ? 'Promissory note declined' : 'Enrollment hold'))"
            :badge-color="$activePriorPn || $pendingPriorPn ? 'warning' : 'danger'"
            :description="$activePriorPn
                ? 'Your promissory note is approved through '.($activePriorPn->expires_on?->format('M j, Y') ?? 'the agreed date').'. You may enroll in the next term while settling your prior-term balance.'
                : ($pendingPriorPn
                    ? 'Your promissory note request is awaiting Accounting review. You may also settle the unpaid balance directly below.'
                    : ($declinedPriorPn
                        ? 'Your previous promissory note request was declined. Review Accounting’s remarks below, then settle your balance or submit a revised application.'
                        : 'Settle your unpaid prior-term balance online or at the Campus Cashier, or apply for a promissory note for Accounting approval to unlock next-term enrollment.'))"
            :note="$declinedPriorPn && filled($declinedPriorReason) ? $declinedPriorReason : null"
            note-label="Accounting remarks"
            office="Accounting Office"
        >
            <x-slot:details>
                @foreach ($priorAccountsToSettle as $priorRow)
                    @php
                        $priorRowLabel = collect([$priorRow['term_label'], $priorRow['academic_year_label']])->filter()->implode(' · ');
                    @endphp
                    <div class="flex flex-wrap items-center justify-between gap-2 py-1" wire:key="prior-unpaid-{{ $priorRow['account']->id }}">
                        <p class="m-0">
                            <strong>{{ $priorRowLabel }}</strong>:
                            {{ $money($priorRow['remaining_balance']) }} remaining
                        </p>
                        @if ($hasMultiplePriorAccounts)
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($hasElectronicChannels)
                                    <x-filament::button
                                        size="xs"
                                        color="primary"
                                        icon="heroicon-o-credit-card"
                                        wire:click="mountAction('submitEvidence', { account_id: {{ (int) $priorRow['account']->id }} })"
                                    >
                                        Pay {{ $priorRow['term_label'] }} online
                                    </x-filament::button>
                                @endif
                                @if (! $completedStudent && ! $activePriorPn && ! $pendingPriorPn)
                                    <x-filament::button
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-document-text"
                                        wire:click="mountAction('requestPromissoryNote', { account_id: {{ (int) $priorRow['account']->id }} })"
                                    >
                                        Apply for promissory note
                                    </x-filament::button>
                                @endif
                                <x-filament::button
                                    tag="a"
                                    size="xs"
                                    wire:navigate
                                    color="gray"
                                    outlined
                                    :href="static::getUrl(['view' => 'history', 'account' => $priorRow['account']->id], panel: 'student')"
                                >
                                    View statement
                                </x-filament::button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </x-slot:details>
            @if ($firstPriorRow !== null && ! $hasMultiplePriorAccounts)
                <x-slot:footer>
                    @if ($hasElectronicChannels)
                        <x-filament::button
                            color="primary"
                            icon="heroicon-o-credit-card"
                            wire:click="mountAction('submitEvidence', { account_id: {{ (int) $firstPriorRow['account']->id }} })"
                        >
                            Pay prior balance online
                        </x-filament::button>
                    @endif
                    @if (! $completedStudent && ! $activePriorPn && ! $pendingPriorPn)
                        <x-filament::button
                            color="gray"
                            outlined
                            icon="heroicon-o-document-text"
                            wire:click="mountAction('requestPromissoryNote', { account_id: {{ (int) $firstPriorRow['account']->id }} })"
                        >
                            Request promissory note
                        </x-filament::button>
                    @endif
                    <x-filament::button
                        tag="a"
                        wire:navigate
                        color="gray"
                        outlined
                        :href="static::getUrl(['view' => 'history', 'account' => $firstPriorRow['account']->id], panel: 'student')"
                    >
                        View past statement
                    </x-filament::button>
                </x-slot:footer>
            @endif
        </x-servitech-task-state>
    @endif
    @if (! isset($accountData['account']))
        @foreach ($unavailableAccountReviews as $review)
            @include('filament.student.pages.finance-student-changes', ['studentChangeReviewStatus' => $review['status'], 'studentChangeReviewTerm' => $review['term'], 'studentChangeReviewId' => $review['id']])
        @endforeach
        <section class="student-record-empty tala-task-surface">
            @if ($hasFinancialHolds)
                <x-servitech-empty-state
                    illustrated
                    tone="neutral"
                    heading="No current-term assessment yet"
                    description="Once your prior balance is cleared and you enroll for the next term, your current-term fees and payment schedule will appear here."
                >
                    <x-filament::button wire:click="refreshFinance" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-path">Refresh account</x-filament::button>
                </x-servitech-empty-state>
            @else
                <x-servitech-empty-state illustrated heading="Your fees will appear here" description="Your fees and payment schedule will appear after Accounting prepares your term account.">
                    <x-filament::button wire:click="refreshFinance" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-path">Refresh account</x-filament::button>
                </x-servitech-empty-state>
            @endif
        </section>
    @else
    <p class="student-information-intro">{{ data_get($accountData, 'state.term') }}</p>
    @include('filament.student.pages.finance-student-changes')
    <div wire:loading.delay wire:target="refreshFinance" role="status">Refreshing your account…</div>
    @if (! $available && $endedRegistration)
        <section class="tala-task-surface student-card--two-tone student-finance-ended" aria-labelledby="finance-ended-heading">
            <div class="student-card__body">
                <h2 class="student-record-heading" id="finance-ended-heading">
                    <x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" />
                    <span>Registration ended · Account summary</span>
                </h2>
                <p>Your registration for this term has ended, so online payments are closed. Any verified payments or retained credits remain recorded below.</p>
                <p class="student-finance-secondary">Contact the Accounting Office if you need a reconciliation or refund review.</p>
            </div>
        </section>
    @elseif (! $available)
        <section class="tala-task-surface student-card--two-tone student-finance-unavailable" aria-labelledby="finance-unavailable">
            <div class="student-card__body">
                <h2 class="student-record-heading" id="finance-unavailable">
                    <x-filament::icon icon="heroicon-o-exclamation-circle" aria-hidden="true" />
                    <span>Account information unavailable</span>
                </h2>
                <p>Your fees or payment records need an Accounting review. Contact Accounting before making a payment.</p>
            </div>
            <div class="student-card__footer">
                <x-filament::button wire:click="refreshFinance" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-path">Refresh account</x-filament::button>
            </div>
        </section>
    @else
        @php
            $submitEvidenceAction = $this->getAction('submitEvidence', isMounting: false);
            $statementAction = $this->getAction('statement', isMounting: false);
            $canSubmitEvidence = ! $endedRegistration
                && ! $completedStudent
                && $hasElectronicChannels
                && $submitEvidenceAction !== null
                && $submitEvidenceAction->isVisible();
            $canViewStatement = $statementAction !== null && $statementAction->isVisible();
            $assessedTotal = (float) data_get($accountData, 'assessment.total', 0);
            $settled = max(0, $assessedTotal - (float) $position['remaining_balance']);
            $settledPercent = $assessedTotal > 0 ? (int) round(min(1, $settled / $assessedTotal) * 100) : 0;
            $hasRemainingBalance = (float) ($position['remaining_balance'] ?? 0) > 0;
            $showPaymentChannels = ! $endedRegistration && ! $completedStudent && $hasRemainingBalance;
        @endphp
        <section @class([
            'tala-task-surface',
            'student-card--two-tone',
            'student-finance-hero',
            'student-finance-hero--review' => $latestRejected,
            'student-finance-hero--due' => $due && ! $latestPending && ! $latestRejected,
            'student-finance-hero--ended' => $endedRegistration,
        ]) aria-labelledby="finance-hero-heading">
            <div class="student-card__body">
                <div class="student-finance-hero__grid">
                    <div class="student-finance-hero__status">
                        <h2 class="student-record-heading" id="finance-hero-heading">
                            <x-filament::icon icon="heroicon-o-scale" aria-hidden="true" />
                            <span>Account balance</span>
                        </h2>
                        @if ($endedRegistration)
                            <div class="student-finance-hero__state">
                                <x-filament::badge color="gray" size="sm">Ended registration</x-filament::badge>
                                <h3>Registration ended for this term</h3>
                                <p>Online payments are closed because this registration has ended. Any verified payments or retained credits remain recorded below.</p>
                                <p class="student-finance-secondary">Contact the Accounting Office for reconciliation or refund questions.</p>
                            </div>
                        @elseif ($completedStudent)
                            <div class="student-finance-hero__state">
                                <x-filament::badge color="gray" size="sm">Completed program</x-filament::badge>
                                <h3>Read-only account summary</h3>
                                <p>Your program requirements are completed. Contact the Accounting Office if you need an account clearance review.</p>
                            </div>
                        @elseif ($latestPending)
                            <div class="student-finance-hero__state">
                                <h3>Submitted receipt awaiting review</h3>
                                <p>Accounting will review your {{ $money($latestEvidence->claimed_amount) }} submitted receipt before your balance changes.</p>
                                <x-workflow-handoff current-owner="Accounting" current-task="Review submitted receipt" next-owner="You" next-task="View updated account" current-icon="heroicon-o-banknotes" next-icon="heroicon-o-document-text" />
                                <article class="student-enrollment-receipt student-enrollment-receipt--submitted" aria-label="Submitted receipt details">
                                    <div class="student-enrollment-receipt__top">
                                        <div class="student-enrollment-receipt__identity">
                                            <span class="student-enrollment-receipt__icon" aria-hidden="true">
                                                <x-filament::icon icon="heroicon-o-document-text" />
                                            </span>
                                            <div class="student-enrollment-receipt__title-group">
                                                <div class="student-enrollment-receipt__title-row">
                                                    <h4 class="student-enrollment-receipt__filename">{{ $latestEvidence->original_name }}</h4>
                                                    <x-filament::badge color="warning" size="sm">Under review</x-filament::badge>
                                                </div>
                                                <p class="student-enrollment-receipt__meta">Submitted {{ $date($latestEvidence->submitted_at) }}</p>
                                            </div>
                                        </div>
                                        <p class="student-enrollment-receipt__amount tala-tabular-nums">{{ $money($latestEvidence->claimed_amount) }}</p>
                                    </div>
                                    <div class="student-enrollment-receipt__actions">
                                        <x-payment-proof-viewer :proof="$latestEvidence" label="View receipt" />
                                    </div>
                                </article>
                            </div>
                        @elseif ($latestRejected)
                            <div class="student-finance-hero__state">
                                <div class="student-finance-hero__badge-row">
                                    <x-filament::badge color="warning" size="sm">Needs correction</x-filament::badge>
                                </div>
                                <h3>Submitted receipt needs correction</h3>
                                @if (blank($latestEvidence->review_note))
                                    <p>{{ $hasElectronicChannels ? 'Contact Accounting for the review reason, or upload a clearer receipt.' : 'Contact Accounting for the review reason.' }}</p>
                                @else
                                    <p>{{ $hasElectronicChannels ? 'Review the Accounting note on your receipt below and upload a corrected receipt, or pay onsite at the Campus Cashier.' : 'Review the Accounting note on your receipt below.' }}</p>
                                @endif
                                <article class="student-enrollment-receipt student-enrollment-receipt--rejected" aria-label="Rejected receipt details">
                                    <div class="student-enrollment-receipt__top">
                                        <div class="student-enrollment-receipt__identity">
                                            <span class="student-enrollment-receipt__icon" aria-hidden="true">
                                                <x-filament::icon icon="heroicon-o-document-text" />
                                            </span>
                                            <div class="student-enrollment-receipt__title-group">
                                                <div class="student-enrollment-receipt__title-row">
                                                    <h4 class="student-enrollment-receipt__filename">{{ $latestEvidence->original_name }}</h4>
                                                    <x-filament::badge color="danger" size="sm">Rejected</x-filament::badge>
                                                </div>
                                                <p class="student-enrollment-receipt__meta">
                                                    Submitted {{ $date($latestEvidence->submitted_at) }}
                                                    @if ($latestEvidence->reviewed_at)
                                                        <span> · Reviewed {{ $date($latestEvidence->reviewed_at) }}</span>
                                                    @endif
                                                </p>
                                            </div>
                                        </div>
                                        <p class="student-enrollment-receipt__amount tala-tabular-nums">{{ $money($latestEvidence->claimed_amount) }}</p>
                                    </div>
                                    @if (filled($latestEvidence->review_note))
                                        <div class="student-enrollment-receipt__note">
                                            <span class="student-enrollment-receipt__note-label">Reviewer note</span>
                                            <p class="student-enrollment-receipt__note-text">{{ $latestEvidence->review_note }}</p>
                                        </div>
                                    @endif
                                    <div class="student-enrollment-receipt__actions">
                                        <x-payment-proof-viewer :proof="$latestEvidence" label="View receipt" />
                                    </div>
                                </article>
                                @if (! $hasElectronicChannels)
                                    <p class="student-finance-secondary">Electronic receipt uploads are currently turned off. Pay onsite at the Campus Cashier below; onsite payments are recorded directly without uploading a receipt.</p>
                                @endif
                            </div>
                        @elseif ($due)
                            <div class="student-finance-hero__state">
                                <p class="student-finance-hero__kicker">Your next payment</p>
                                <p class="student-finance-next-amount">{{ $money($position['current_due']) }}</p>
                                @if ($position['next_obligation'])
                                    <p class="student-finance-secondary">{{ $position['next_obligation']['label'] }} · Due {{ $dueDate($position['next_obligation']['due_at']) }}</p>
                                @endif
                                @if ($hasElectronicChannels)
                                    <p>Pay through a school payment channel below, or visit the Campus Cashier. If you paid by bank transfer or e-wallet, submit your receipt for Accounting to review.</p>
                                @else
                                    <p>Electronic transfer channels are currently unavailable. Pay onsite at the Campus Cashier below; onsite payments are recorded directly without uploading a receipt.</p>
                                @endif
                            </div>
                        @else
                            <div class="student-finance-hero__state">
                                <h3 class="student-finance-hero__settled-title">
                                    <x-filament::icon icon="heroicon-o-check-circle" aria-hidden="true" />
                                    <span>No payment due today</span>
                                </h3>
                                @if ($position['next_obligation'])
                                    <p class="student-finance-next-label">Next payment</p>
                                    <p class="student-finance-next-amount">{{ $money($position['next_obligation']['balance']) }}</p>
                                    <p class="student-finance-secondary">Due {{ $dueDate($position['next_obligation']['due_at']) }}</p>
                                @else
                                    <p>No payments remain for this term.</p>
                                @endif
                            </div>
                        @endif
                    </div>
                    <div class="student-finance-hero__summary">
                        @if ($assessedTotal > 0)
                            <div class="student-finance-hero__progress">
                                <div class="student-tile-bar" role="progressbar" aria-valuenow="{{ $settledPercent }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $settledPercent }} percent of this term's fees settled">
                                    <span style="inline-size: {{ $settledPercent }}%"></span>
                                </div>
                                <p class="student-finance-secondary">{{ $money($settled) }} settled of {{ $money($assessedTotal) }}</p>
                            </div>
                        @endif
                        @php
                            $heroPriorUnpaid = ($unpaidPriorSummary['has_unpaid_balance'] ?? false) === true
                                ? (float) ($unpaidPriorSummary['total_unpaid'] ?? 0)
                                : 0.0;
                            $heroCombined = (float) ($position['remaining_balance'] ?? 0) + $heroPriorUnpaid;
                        @endphp
                        <dl class="student-finance-hero__facts">
                            <div><dt>Amount due now</dt><dd class="student-finance-number">{{ $money($position['current_due']) }}</dd></div>
                            <div><dt>Later fees</dt><dd class="student-finance-number">{{ $money($later) }}</dd></div>
                            @if ($heroPriorUnpaid > 0)
                                <div><dt>Balance forwarded from previous term(s)</dt><dd class="student-finance-number">{{ $money($heroPriorUnpaid) }}</dd></div>
                                <div class="student-finance-hero__facts-total"><dt>Combined total balance</dt><dd class="student-finance-number">{{ $money($heroCombined) }}</dd></div>
                            @else
                                <div class="student-finance-hero__facts-total"><dt>Remaining term balance</dt><dd class="student-finance-number">{{ $money($position['remaining_balance']) }}</dd></div>
                            @endif
                        </dl>
                    </div>
                </div>
            </div>
            <div class="student-card__footer student-finance-hero__footer">
                <div class="student-finance-actions">
                    @if ($canSubmitEvidence)
                        {{ $submitEvidenceAction->color('primary') }}
                    @endif
                    @if ($latestPending || ! $due)
                        <x-filament::button wire:click="refreshFinance" wire:loading.attr="disabled" color="gray" outlined icon="heroicon-o-arrow-path">{{ $latestPending ? 'Refresh status' : 'Refresh account' }}</x-filament::button>
                    @endif
                    @if ($canViewStatement)
                        {{ $statementAction }}
                    @endif
                </div>
            </div>
        </section>

        @if ($showPaymentChannels && ($hasElectronicChannels || is_array($cashChannel)))
            @php
                $electronicChannelCount = count(is_array($resolvedHowToPayDisplay['electronicChannels'] ?? null) ? $resolvedHowToPayDisplay['electronicChannels'] : []);
                $howToPayBadge = $electronicChannelCount > 0
                    ? $electronicChannelCount.' '.\Illuminate\Support\Str::plural('account', $electronicChannelCount)
                    : 'Campus Cashier';
                $howToPayDescription = $electronicChannelCount > 0
                    ? 'View enabled bank transfer & e-wallet accounts and Campus Cashier hours'
                    : 'View Campus Cashier location and payment hours';
            @endphp
            <x-supporting-details
                prominent
                icon="heroicon-o-credit-card"
                summary="How to pay"
                :description="$howToPayDescription"
                :badge="$howToPayBadge"
                class="student-finance-how-to-pay-disclosure"
            >
                @include('filament.student.pages.how-to-pay', [
                    'display' => $resolvedHowToPayDisplay,
                    'variant' => 'page',
                    'surface' => 'finance',
                    'hideHeader' => true,
                ])
            </x-supporting-details>
        @endif
    @endif

    @if ($available)
        <section class="student-finance-section tala-task-surface" aria-labelledby="payment-schedule-heading">
            <h2 class="student-record-heading" id="payment-schedule-heading">
                <x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" />Payment schedule
            </h2>
            @if (empty($position['obligations']))
                <x-servitech-empty-state
                    heading="No installments scheduled"
                    description="No installments are recorded for this term."
                    heading-tag="h3"
                />
            @else
                <ul class="student-payment-schedule">
                    @foreach ($position['obligations'] as $obligation)
                        <li wire:key="account-obligation-{{ $obligation['id'] }}"
                            @class(['student-schedule-done' => $obligation['balance'] === '0.00', 'student-schedule-due' => $obligation['balance'] !== '0.00' && $obligation['is_due']])>
                            <div>
                                <h3>{{ $obligation['label'] }}</h3>
                                <p class="student-finance-secondary">Due {{ $dueDate($obligation['due_at']) }}</p>
                                @if ((float) $obligation['payment_applied'] > 0)
                                    <p class="student-finance-secondary">{{ $money($obligation['payment_applied']) }} verified payment</p>
                                @endif
                                @if ((float) $obligation['coverage_applied'] > 0)
                                    <p class="student-finance-secondary">{{ $money($obligation['coverage_applied']) }} approved fee assistance</p>
                                @endif
                            </div>
                            <div class="student-finance-installment">
                                <strong class="student-finance-number">{{ $money($obligation['amount']) }}</strong>
                                @if ((float) $obligation['balance'] > 0 && (float) $obligation['balance'] < (float) $obligation['amount'])
                                    <span class="student-finance-secondary">{{ $money($obligation['balance']) }} remaining</span>
                                @endif
                                <x-filament::badge :color="$obligation['balance'] === '0.00' ? 'success' : ($obligation['is_due'] ? 'warning' : 'gray')">
                                    {{ $obligation['balance'] === '0.00' ? 'Satisfied' : ($obligation['is_due'] ? 'Due' : 'Upcoming') }}
                                </x-filament::badge>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <section class="student-finance-records tala-task-surface" aria-labelledby="payments-heading">
        <div class="student-finance-activity-head">
            <h2 class="student-record-heading" id="payments-heading"><x-filament::icon icon="heroicon-o-banknotes" aria-hidden="true" />Payments &amp; recent activity</h2>
        </div>
        @if ($payments->isEmpty())
            <x-servitech-empty-state
                heading="No verified payments recorded"
                description="No verified payment is recorded for this term. Submitted receipts do not change your balance."
                heading-tag="h3"
            />
        @else
            @php
                $sortedPayments = $payments
                    ->sortByDesc(fn ($payment): int => ($payment->state === \App\Models\Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at)?->getTimestamp() ?? 0)
                    ->values();
            @endphp
            <div x-data="{ showAllActivity: false }">
                <ul class="student-finance-compact-activity" aria-label="Recent payment activity">
                    @foreach ($sortedPayments as $paymentIndex => $payment)
                        <li wire:key="finance-payment-{{ $payment->id }}" @if ($paymentIndex >= 3) x-show="showAllActivity" x-cloak @endif>
                            <div>
                                <strong>{{ $payment->state === \App\Models\Payment::StatePosted ? 'Verified payment' : 'Payment reversal' }}</strong>
                                <span class="student-finance-secondary">{{ $date($payment->state === \App\Models\Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at) }} · {{ $payment->channelDetailLabel() }}</span>
                            </div>
                            <div class="student-finance-compact-activity__end">
                                <strong class="student-finance-number">{{ $money($payment->amount) }}</strong>
                                @if ($payment->state === \App\Models\Payment::StatePosted)
                                    <x-filament::button tag="a" size="xs" color="gray" outlined :href="route('finance.payments.acknowledgement', $payment)" target="_blank" rel="noopener">Open acknowledgment</x-filament::button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($sortedPayments->count() > 3)
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                        <p class="student-finance-secondary" x-show="! showAllActivity">Showing latest 3 of {{ $sortedPayments->count() }} entries.</p>
                        <p class="student-finance-secondary" x-show="showAllActivity" x-cloak>Showing all {{ $sortedPayments->count() }} entries.</p>
                        <x-filament::button
                            type="button"
                            size="xs"
                            color="gray"
                            outlined
                            x-on:click="showAllActivity = ! showAllActivity"
                        >
                            <span x-show="! showAllActivity">Show all {{ $sortedPayments->count() }} entries</span>
                            <span x-show="showAllActivity" x-cloak>Show latest 3</span>
                        </x-filament::button>
                    </div>
                @endif
            </div>
        @endif
        @php
            $otherReceipts = $evidence->reject(fn ($item) => $available && ! $endedRegistration && $item->is($latestEvidence) && ($latestPending || $latestRejected));
        @endphp
        @if ($otherReceipts->isNotEmpty())
            <x-supporting-details
                inset
                icon="heroicon-o-document-text"
                summary="Submitted receipts"
                :badge="$otherReceipts->count().' '.\Illuminate\Support\Str::plural('file', $otherReceipts->count())"
                class="student-finance-receipts-disclosure"
            >
                <div class="student-finance-receipts-list">
                    @foreach ($otherReceipts as $item)
                        <article class="student-receipt-row" wire:key="finance-evidence-{{ $item->id }}">
                            <div>
                                <h3>{{ $item->original_name }}</h3>
                                <p>{{ $money($item->claimed_amount) }} · {{ str($item->state)->headline() }} · {{ $date($item->submitted_at) }}</p>
                                @if ($item->review_note)<p>{{ $item->review_note }}</p>@endif
                            </div>
                            <x-payment-proof-viewer :proof="$item" />
                        </article>
                    @endforeach
                </div>
            </x-supporting-details>
        @endif
    </section>
    @if (data_get($accountData, 'state.coverages', []) !== [])
        <section class="student-finance-records tala-task-surface" aria-labelledby="finance-coverage-heading">
            <h2 class="student-record-heading" id="finance-coverage-heading">
                <x-filament::icon icon="heroicon-o-shield-check" aria-hidden="true" />
                <span>Fee assistance</span>
            </h2>
            @foreach (data_get($accountData, 'state.coverages', []) as $coverage)
                <article class="student-receipt-row">
                    <div>
                        <h3>{{ $coverage['source'] }}</h3>
                        <p>{{ str($coverage['state'])->headline() }}@if ($coverage['effective_date'] ?? null) · {{ $dueDate($coverage['effective_date']) }}@endif</p>
                    </div>
                    <strong class="student-finance-number">{{ $coverage['amount'] }}</strong>
                </article>
            @endforeach
        </section>
    @endif
    <p class="student-finance-secondary">Updated {{ $date($position['as_of'] ?? null) }}</p>
    @endif
</div>
