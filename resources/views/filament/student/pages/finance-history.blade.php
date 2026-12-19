<div class="student-finance student-finance-past student-finance-history">
    @if (! $pastAccount)
        @if ($pastAccounts->isEmpty())
            <x-servitech-empty-state illustrated class="tala-task-surface student-empty-card" heading="No past statements yet" description="No earlier term accounts are recorded. Statements, payments and receipts appear here after you complete a term.">
                <x-filament::button tag="a" color="gray" :href="static::getUrl(panel: 'student')">View this term</x-filament::button>
            </x-servitech-empty-state>
        @else
            <section class="tala-task-surface student-card--two-tone" aria-labelledby="past-statements-heading">
                <div class="student-card__body">
                    <div>
                        <h2 id="past-statements-heading">Past statements and payments</h2>
                        <p class="student-finance-secondary">Choose a term to find its statements, payments and submitted receipts.</p>
                    </div>
                </div>
                <div class="student-card__table-flush tala-data-table-scroll student-academic-table-wrap student-finance-history-table-wrap" role="region" aria-label="Past term accounts" tabindex="0">
                    <table class="tala-data-table student-academic-table student-finance-history-table">
                        <thead>
                            <tr>
                                <th scope="col">Term</th>
                                <th scope="col">Records</th>
                                <th scope="col" class="tala-data-table-number">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pastAccounts as $record)
                                @php
                                    $verifiedCount = $record->payments->where('state', \App\Models\Payment::StatePosted)->count();
                                    $recordStatement = $record->assessments->sortByDesc('version')->firstWhere('state', \App\Models\Assessment::StateActive)
                                        ?? $record->assessments->sortByDesc('version')->first();
                                    $recordHasStatement = $recordStatement !== null
                                        && ((float) $recordStatement->total > 0 || $recordStatement->lines->isNotEmpty());
                                    $recordPosition = ($pastAccountPositions ?? collect())->get($record->id);
                                    $recordRemaining = is_array($recordPosition) && ($recordPosition['state'] ?? 'Unavailable') !== 'Unavailable'
                                        ? (float) ($recordPosition['remaining_balance'] ?? 0)
                                        : 0.0;
                                @endphp
                                <tr>
                                    <th scope="row">
                                        <span>{{ $record->term?->label ?? 'Term not recorded' }}</span>
                                        @if (filled($record->term?->academicYear?->label))
                                            <span class="student-academic-secondary">{{ $record->term->academicYear->label }}</span>
                                        @endif
                                    </th>
                                    <td>
                                        <span>{{ $verifiedCount > 0 ? $verifiedCount.' verified '.str('payment')->plural($verifiedCount) : 'No verified payments' }}</span>
                                        @if ($recordRemaining > 0)
                                            <x-filament::badge color="warning" size="sm">{{ $money($recordPosition['remaining_balance']) }} unpaid</x-filament::badge>
                                        @else
                                            <span class="student-academic-secondary">{{ $recordHasStatement ? 'Statement available' : 'No statement' }}</span>
                                        @endif
                                    </td>
                                    <td class="tala-data-table-number">
                                        <x-filament::button tag="a" size="sm" color="gray" outlined :href="static::getUrl(['view' => 'history', 'account' => $record->id])">View records<span class="sr-only">: {{ $record->term?->label }}</span></x-filament::button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @else
        @include('filament.student.pages.finance-student-changes')
        @php
            $statementAssessment = $pastAccount->assessments->firstWhere('state', \App\Models\Assessment::StateActive) ?? $pastAccount->assessments->first();
            $hasPrintableStatement = $statementAssessment !== null
                && ((float) $statementAssessment->total > 0 || $statementAssessment->lines->isNotEmpty());
            $earlierAssessments = $pastAccount->assessments->reject(fn ($assessment) => $assessment->is($statementAssessment));
            $sortedPastPayments = $pastAccount->payments
                ->sortByDesc(fn ($payment): int => ($payment->state === \App\Models\Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at)?->getTimestamp() ?? 0);
            $pastRemaining = is_array($pastPosition ?? null) && ($pastPosition['state'] ?? 'Unavailable') !== 'Unavailable'
                ? (float) ($pastPosition['remaining_balance'] ?? 0)
                : 0.0;
            $pastHasPayable = $pastRemaining > 0
                && collect($pastPosition['obligations'] ?? [])->contains(fn (array $obligation): bool => ($obligation['is_due'] ?? false) && (float) ($obligation['available_balance'] ?? 0) > 0);
            $pastPn = $pastAccountPromissoryNote ?? null;
        @endphp
        @if ($pastRemaining > 0)
            @php
                $pastPnActive = $pastPn?->status === \App\Models\FinancialAccommodation::StatusActive;
                $pastPnPending = $pastPn?->status === \App\Models\FinancialAccommodation::StatusPending;
                $pastPriorRow = collect($unpaidPriorSummary['accounts'] ?? [])
                    ->first(fn (array $row): bool => (int) ($row['account']->id ?? 0) === (int) $pastAccount->id);
                $pastDeclinedPn = (! $pastPnActive && ! $pastPnPending) ? ($pastPriorRow['declined_promissory_note'] ?? null) : null;
                $pastDeclinedReason = (! $pastPnActive && ! $pastPnPending) ? ($pastPriorRow['declined_reason'] ?? null) : null;
            @endphp
            <x-servitech-task-state
                :attention="$pastPnActive || $pastPnPending"
                :blocked="! $pastPnActive && ! $pastPnPending"
                :heading="'Remaining balance: '.$money($pastPosition['remaining_balance'])"
                :badge="$pastPnActive ? 'Promissory note active' : ($pastPnPending ? 'Promissory note pending review' : ($pastDeclinedPn ? 'Promissory note declined' : 'Balance due'))"
                :badge-color="$pastPnActive || $pastPnPending ? 'warning' : 'danger'"
                :description="$pastPnActive
                    ? 'Promissory note approved through '.($pastPn->expires_on?->format('M j, Y') ?? 'the agreed date').'. You may submit an online receipt or pay at the Campus Cashier.'
                    : ($pastPnPending
                        ? 'Your promissory note request is awaiting Accounting review. You may also pay this balance online or at the Campus Cashier.'
                        : ($pastDeclinedPn
                            ? 'Your previous promissory note request was declined. Review Accounting’s remarks below, then settle your balance or submit a revised application.'
                            : 'You can settle this past-term balance online via approved digital channels or at the Campus Cashier, or apply for a promissory note for Accounting review.'))"
                :note="$pastDeclinedPn && filled($pastDeclinedReason) ? $pastDeclinedReason : null"
                note-label="Accounting remarks"
                office="Accounting Office"
            >
                <x-slot:footer>
                    @if (($hasEnabledDigitalPaymentChannels ?? false) && $pastHasPayable)
                        <x-filament::button
                            color="primary"
                            icon="heroicon-o-credit-card"
                            wire:click="mountAction('submitEvidence', { account_id: {{ (int) $pastAccount->id }} })"
                        >
                            Pay Online
                        </x-filament::button>
                    @endif
                    @if (! ($isCompletedStudent ?? false) && ! $pastPn)
                        <x-filament::button
                            color="gray"
                            outlined
                            icon="heroicon-o-document-text"
                            wire:click="mountAction('requestPromissoryNote', { account_id: {{ (int) $pastAccount->id }} })"
                        >
                            Apply for promissory note
                        </x-filament::button>
                    @endif
                </x-slot:footer>
            </x-servitech-task-state>
            @if (is_array($howToPayDisplay ?? null))
                <x-supporting-details summary="How to pay" description="View enabled bank transfer &amp; e-wallet accounts and Campus Cashier hours">
                    @include('filament.student.pages.how-to-pay', ['display' => $howToPayDisplay])
                </x-supporting-details>
            @endif
        @endif
        <section class="tala-task-surface student-card--two-tone" aria-labelledby="past-term-heading">
            <div class="student-card__body">
                <header class="student-finance-history-heading">
                    <div>
                        <h2 id="past-term-heading">{{ collect([$pastAccount->term?->label ?? 'Term not recorded', $pastAccount->term?->academicYear?->label])->filter()->implode(' · ') }}</h2>
                        <p class="student-finance-secondary">Past payments and documents for this term.</p>
                    </div>
                </header>

                @if (! $hasPrintableStatement)
                    <p class="student-finance-secondary">No statement is available for this term. Contact Accounting if you need this document.</p>
                @endif

                <div class="student-finance-history-layout">
                    <div class="student-finance-history-activity">
                        <section aria-labelledby="past-payments">
                            <h3 id="past-payments">Payments</h3>
                            @forelse ($sortedPastPayments as $payment)
                                <article class="student-finance-past-record">
                                    <div class="student-finance-history-record-heading">
                                        <h4>{{ $payment->state === \App\Models\Payment::StatePosted ? 'Verified payment' : 'Payment reversal' }}</h4>
                                        <strong class="student-finance-number">{{ $money($payment->amount) }}</strong>
                                    </div>
                                    <p>{{ $payment->channelDetailLabel() }} · {{ $date($payment->state === \App\Models\Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at) }}</p>
                                    @if ($payment->state === \App\Models\Payment::StatePosted)
                                        <x-filament::button tag="a" size="xs" color="gray" outlined :href="route('finance.payments.acknowledgement', $payment)" target="_blank" rel="noopener">Open acknowledgment</x-filament::button>
                                    @endif
                                </article>
                            @empty
                                <x-servitech-empty-state
                                    heading="No verified payments recorded"
                                    description="No verified payment is recorded for this term."
                                    heading-tag="h3"
                                />
                            @endforelse
                        </section>

                        @if ($pastAccount->paymentEvidenceVersions->isNotEmpty())
                            <section aria-labelledby="past-proof">
                                <h3 id="past-proof">Submitted receipts</h3>
                                <p class="student-finance-secondary">Receipt submissions are separate from verified payments.</p>
                                @foreach ($pastAccount->paymentEvidenceVersions as $proof)
                                    <article class="student-finance-past-record student-finance-history-receipt">
                                        <div>
                                            <h4>{{ $proof->original_name }}</h4>
                                            <p>Amount on receipt: {{ $money($proof->claimed_amount) }} · {{ str($proof->state)->headline() }}</p>
                                            <p>Submitted {{ $date($proof->submitted_at) }}</p>
                                            @if ($proof->review_note)
                                                <p>{{ $proof->review_note }}</p>
                                                <p class="student-finance-secondary">Reviewed {{ $date($proof->reviewed_at) }}</p>
                                            @endif
                                        </div>
                                        <x-payment-proof-viewer :proof="$proof" label="View receipt" />
                                    </article>
                                @endforeach
                            </section>
                        @endif

                        @if ($earlierAssessments->isNotEmpty())
                            <x-supporting-details summary="Earlier statements ({{ $earlierAssessments->count() }})" class="student-finance-statements-disclosure" inset>
                                @foreach ($earlierAssessments as $assessment)
                                    <p><x-filament::link :href="route('finance.statement', $assessment)" target="_blank" rel="noopener">Statement{{ $assessment->created_at ? ' · '.$date($assessment->created_at) : '' }} · {{ $money($assessment->total) }}</x-filament::link></p>
                                @endforeach
                            </x-supporting-details>
                        @endif
                    </div>

                    @if ($pastAccount->coverages->isNotEmpty())
                        <aside class="student-finance-history-assistance" aria-labelledby="past-sources">
                            <h3 id="past-sources">Fee assistance</h3>
                            @foreach ($pastAccount->coverages as $coverage)
                                <article class="student-finance-past-record">
                                    <h4>{{ $coverage->safe_source_description }} · <span class="student-finance-number">{{ $money($coverage->amount) }}</span></h4>
                                    <p>{{ str($coverage->state)->headline() }}@if ($coverage->effective_date) · {{ $coverage->effective_date->format('M j, Y') }}@endif</p>
                                    @if ($coverage->reversal_reason)
                                        <p>{{ $coverage->reversal_reason }}</p>
                                    @endif
                                </article>
                            @endforeach
                        </aside>
                    @endif
                </div>
            </div>

            <div class="student-card__footer">
                <x-filament::button tag="a" wire:navigate color="gray" outlined icon="heroicon-o-arrow-left" :href="static::getUrl(['view' => 'history'], panel: 'student')">All past statements</x-filament::button>
                @if ($hasPrintableStatement)
                    <x-filament::button tag="a" color="gray" icon="heroicon-o-printer" :href="route('finance.statement', $statementAssessment)" target="_blank" rel="noopener">Open account statement</x-filament::button>
                @endif
            </div>
        </section>
    @endif
</div>
