@php
    $payments = $account->payments
        ->whereIn('state', [\App\Models\Payment::StatePosted, \App\Models\Payment::StateReversal])
        ->sortByDesc(fn (\App\Models\Payment $payment) => $payment->state === \App\Models\Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at)
        ->values();
    $appliedCoverages = $account->coverages
        ->sortByDesc('approved_at')
        ->values();
    $rejectedReceipts = $account->paymentEvidenceVersions
        ->where('state', \App\Models\PaymentEvidenceVersion::StateRejected)
        ->sortByDesc('reviewed_at')
        ->values();
    $pendingReceiptsCount = $account->paymentEvidenceVersions
        ->where('state', \App\Models\PaymentEvidenceVersion::StateSubmitted)
        ->count();
    $totalRecords = $payments->count() + $appliedCoverages->count() + $rejectedReceipts->count();

    $hasVerifiedPayments = $payments->contains(\App\Actions\Finance\AccountingDisplay::isVerifiedPayment(...));
    $exportAction = $hasVerifiedPayments ? $this->getAction('exportTermAccount', isMounting: false)?->color('gray') : null;
    $reversePaymentAction = $hasVerifiedPayments ? $this->getAction('reversePaymentPosting', isMounting: false)?->color('gray') : null;
    $reverseCoverageAction = $appliedCoverages->isNotEmpty() ? $this->getAction('reverseApprovedCoverage', isMounting: false)?->color('gray') : null;
    $hasFooterActions = ($exportAction?->isVisible() ?? false)
        || ($reversePaymentAction?->isVisible() ?? false)
        || ($reverseCoverageAction?->isVisible() ?? false);
@endphp
<section class="tala-task-surface accounting-section-card accounting-section-card--two-tone accounting-recent-records" aria-labelledby="account-recent-records">
    <header class="accounting-section-card__header">
        <h2 id="account-recent-records">Payments, coverage &amp; receipts</h2>
        @if ($totalRecords > 0)
            <span class="accounting-payment-row__meta">{{ $totalRecords }} {{ str('record')->plural($totalRecords) }}</span>
        @endif
    </header>
    <div class="accounting-section-card__body">
        @if ($totalRecords > 0)
            <ul class="accounting-payments-list">
                @foreach ($payments as $payment)
                    @php
                        $money = app(\App\Support\DecimalMoney::class);
                        $isReversal = $payment->state === \App\Models\Payment::StateReversal;
                        $isVerified = ! $isReversal && \App\Actions\Finance\AccountingDisplay::isVerifiedPayment($payment);
                        $mapOrAction = ! $isReversal ? ($this->getAction('mapOfficialReceipt', isMounting: false))(['payment' => $payment->id]) : null;
                        $proof = $payment->payment_evidence_version_id
                            ? $account->paymentEvidenceVersions->firstWhere('id', $payment->payment_evidence_version_id)
                            : null;
                        $recordedDate = $isReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at;
                        $recordedDateLabel = \App\Actions\Finance\AccountingDisplay::dateTime($recordedDate);
                        $verifiedAtLabel = $payment->verified_at
                            ? \App\Actions\Finance\AccountingDisplay::dateTime($payment->verified_at, fallback: 'Date not recorded')
                            : null;
                        $showVerifiedAt = $verifiedAtLabel !== null && $verifiedAtLabel !== $recordedDateLabel;
                        $paymentCents = $money->toCents((string) $payment->amount);
                        $allocationTotalCents = $payment->allocations->sum(fn ($allocation): int => $money->toCents((string) $allocation->amount));
                        $showAllocationBreakdown = $payment->allocations->count() > 1
                            || ($payment->allocations->isNotEmpty() && $allocationTotalCents !== $paymentCents);
                        $appliedToLabel = ! $showAllocationBreakdown && $payment->allocations->count() === 1
                            ? $payment->allocations->first()?->assessmentObligation?->label
                            : null;
                        $paymentFacts = collect([
                            'Applied to' => $appliedToLabel,
                            'Payment reference' => $payment->provider_reference,
                            'Verified by' => $payment->verifier?->getFilamentName(),
                            'Verified at' => $showVerifiedAt ? $verifiedAtLabel : null,
                            'Verification basis' => filled($payment->verification_basis) ? \App\Actions\Finance\AccountingDisplay::verificationBasisLabel($payment->verification_basis) : null,
                            'External check' => $payment->external_check_reference,
                            'Reversal approval' => $payment->reversal_authority_reference,
                            'Reason' => $payment->reversal_reason,
                            'External refund' => $payment->external_refund_reference,
                        ])->filter(fn ($value): bool => filled($value));
                    @endphp
                    <li class="accounting-payment-row" wire:key="account-payment-{{ $payment->id }}">
                        <div class="accounting-payment-row__main">
                            <strong>{{ $isReversal ? 'Payment reversal' : ($isVerified ? 'Verified payment' : 'Pending payment') }} · {{ $payment->channelDetailLabel() }}</strong>
                            <span class="accounting-payment-row__meta">
                                {{ $recordedDateLabel }}
                                @if (filled($payment->or_number))
                                    · OR {{ $payment->or_number }}
                                @elseif ($isVerified)
                                    · OR needed
                                @endif
                                @if (! $isReversal && $payment->reversals->isNotEmpty())
                                    · Reversal recorded
                                @endif
                            </span>
                            @if ($paymentFacts->isNotEmpty())
                                <dl class="accounting-details-grid">
                                    @foreach ($paymentFacts as $label => $value)
                                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                    @endforeach
                                </dl>
                            @endif
                            @if ($showAllocationBreakdown)
                                <p class="accounting-payment-row__meta">
                                    {{ $payment->allocations->map(fn ($allocation): string => collect([$allocation->assessmentObligation?->label, \App\Actions\Finance\AccountingDisplay::money($allocation->amount)])->filter()->implode(' · '))->implode(' · ') }}
                                </p>
                            @endif
                        </div>
                        <div class="accounting-payment-row__aside">
                            <strong class="accounting-payment-row__amount">{{ \App\Actions\Finance\AccountingDisplay::money($payment->amount) }}</strong>
                            @if (($mapOrAction?->isVisible() ?? false) || $proof || $isVerified)
                                <div class="accounting-payment-row__actions">
                                    @if ($mapOrAction?->isVisible())
                                        {{ $mapOrAction->button() }}
                                    @endif
                                    @if ($proof)
                                        <x-payment-proof-viewer :proof="$proof" label="View receipt" />
                                    @endif
                                    @if ($isVerified)
                                        <x-filament::link :href="route('finance.payments.acknowledgement', $payment)" target="_blank" rel="noopener">Open acknowledgment</x-filament::link>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach

                @foreach ($appliedCoverages as $coverage)
                    @php
                        $coverageFacts = collect([
                            'Applied to' => $coverage->obligation?->label,
                            'Authority' => collect([$coverage->authority_reference, $coverage->authority_date ? \App\Actions\Finance\AccountingDisplay::date($coverage->authority_date) : null])->filter()->implode(' · '),
                            'Reversal approval' => $coverage->reversed_at ? $coverage->reversal_authority_reference : null,
                            'Reason' => $coverage->reversed_at ? $coverage->reversal_reason : null,
                        ])->filter(fn ($value): bool => filled($value));
                    @endphp
                    <li class="accounting-payment-row" wire:key="account-coverage-{{ $coverage->id }}">
                        <div class="accounting-payment-row__main">
                            <strong>{{ \App\Actions\Finance\AccountingDisplay::coverageCategoryLabel($coverage->category) }} · {{ $coverage->safe_source_description }}</strong>
                            <span class="accounting-payment-row__meta">
                                {{ \App\Actions\Finance\AccountingDisplay::coverageStateLabel($coverage->state) }}
                                @if ($coverage->effective_date)
                                    · Effective {{ \App\Actions\Finance\AccountingDisplay::date($coverage->effective_date) }}
                                @endif
                            </span>
                            @if ($coverageFacts->isNotEmpty())
                                <dl class="accounting-details-grid">
                                    @foreach ($coverageFacts as $label => $value)
                                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                    @endforeach
                                </dl>
                            @endif
                        </div>
                        <div class="accounting-payment-row__aside">
                            <strong class="accounting-payment-row__amount">{{ \App\Actions\Finance\AccountingDisplay::money($coverage->amount) }}</strong>
                        </div>
                    </li>
                @endforeach

                @foreach ($rejectedReceipts as $rejectedProof)
                    <li class="accounting-payment-row" wire:key="account-rejected-proof-{{ $rejectedProof->id }}">
                        <div class="accounting-payment-row__main">
                            <strong>Rejected receipt · {{ $rejectedProof->channelDetailLabel() }}</strong>
                            <span class="accounting-payment-row__meta">
                                Submitted {{ \App\Actions\Finance\AccountingDisplay::dateTime($rejectedProof->submitted_at) }}
                                @if (filled($rejectedProof->payment_reference))
                                    · {{ $rejectedProof->payment_reference }}
                                @endif
                            </span>
                            @if (filled($rejectedProof->review_note))
                                <p class="accounting-review-note">{{ $rejectedProof->review_note }}</p>
                            @endif
                        </div>
                        <div class="accounting-payment-row__aside">
                            <strong class="accounting-payment-row__amount">{{ \App\Actions\Finance\AccountingDisplay::money($rejectedProof->claimed_amount) }}</strong>
                            <div class="accounting-payment-row__actions">
                                <x-payment-proof-viewer :proof="$rejectedProof" label="View receipt" />
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="accounting-activity-empty">
                <x-servitech-empty-state
                    :heading="$pendingReceiptsCount > 0 ? 'No verified payments or coverage yet' : 'No payments or coverage yet'"
                    heading-tag="h3"
                    :description="$pendingReceiptsCount > 0
                        ? 'Submitted receipts are still pending review above before posting to the account.'
                        : 'No verified payments or approved coverage recorded yet.'"
                    icon="heroicon-o-banknotes"
                    icon-color="gray"
                    tone="neutral"
                />
            </div>
        @endif
    </div>
    @if ($hasFooterActions)
        <footer class="accounting-section-card__footer accounting-activity-footer">
            @if ($exportAction?->isVisible())
                <div class="accounting-activity-footer__exports">
                    {{ $exportAction }}
                </div>
            @endif
            @if (($reversePaymentAction?->isVisible() ?? false) || ($reverseCoverageAction?->isVisible() ?? false))
                <div class="accounting-activity-footer__corrections">
                    @if ($reversePaymentAction?->isVisible()){{ $reversePaymentAction }}@endif
                    @if ($reverseCoverageAction?->isVisible()){{ $reverseCoverageAction }}@endif
                </div>
            @endif
        </footer>
    @endif
</section>
