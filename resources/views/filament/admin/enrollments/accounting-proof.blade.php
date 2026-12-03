@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
<section class="tala-task-surface accounting-pending-card accounting-proof-card" aria-labelledby="proof-review-heading">
    <header class="accounting-pending-card__header">
        <div>
            <h2 id="proof-review-heading">Compare submitted receipt</h2>
            <p class="accounting-payment-row__meta">Match the uploaded receipt details against unpaid balances before verifying.</p>
        </div>
    </header>
    <div class="accounting-pending-card__body">
        @if ($pendingProofs->count() > 1)
            <nav class="accounting-proof-choices" aria-label="Submitted receipts">
                @foreach ($pendingProofs as $pending)
                    <x-filament::link class="accounting-proof-choice" :href="$this->enrollmentUrl(['proof' => $pending->id])" :aria-current="$pending->id === $proof->id ? 'page' : null">{{ $pending->original_name }} · {{ \App\Actions\Finance\AccountingDisplay::money($pending->claimed_amount) }} · {{ \App\Actions\Finance\AccountingDisplay::dateTime($pending->submitted_at) }}</x-filament::link>
                @endforeach
            </nav>
        @endif
        <div class="accounting-source-comparison accounting-proof-comparison" aria-labelledby="proof-review-heading">
            <section class="accounting-proof-pane" aria-labelledby="proof-submitted-heading">
                <h3 id="proof-submitted-heading">On the submitted receipt</h3>
                <p class="accounting-comparison-amount">{{ \App\Actions\Finance\AccountingDisplay::money($proof->claimed_amount) }} <span>claimed</span></p>
                <dl class="accounting-comparison-facts">
                    <div><dt>Payment channel</dt><dd>{{ \App\Actions\Finance\AccountingDisplay::channelDetailLabel($proof->channel, $proof->channel_snapshot) }}</dd></div>
                    @if ($proof->payment_reference)<div><dt>Payment reference</dt><dd>{{ $proof->payment_reference }}</dd></div>@endif
                    <div><dt>Paid on receipt</dt><dd>{{ \App\Actions\Finance\AccountingDisplay::dateTime($proof->paid_at) }}</dd></div>
                    <div><dt>Submitted on</dt><dd>{{ \App\Actions\Finance\AccountingDisplay::dateTime($proof->submitted_at) }}</dd></div>
                </dl>
                <div class="accounting-action-row"><x-payment-proof-viewer :proof="$proof" label="View receipt" /></div>
            </section>
            <section class="accounting-proof-pane" aria-labelledby="proof-targets-heading">
                <h3 id="proof-targets-heading">Current unpaid target{{ $targets->count() > 1 ? 's' : '' }}</h3>
                @if ($sourceCurrent)
                    <p class="accounting-comparison-amount">{{ \App\Actions\Finance\AccountingDisplay::money($targetBalance) }} <span>unpaid</span></p>
                    <ul class="accounting-proof-target-list">
                        @foreach ($targets as $target)
                            <li class="accounting-proof-target-item" wire:key="proof-target-{{ $target['id'] }}">
                                <div class="accounting-proof-target-item__meta">
                                    <strong class="accounting-proof-target-item__label">{{ $target['label'] }}</strong>
                                    <span class="accounting-proof-target-item__due">Due {{ \App\Actions\Finance\AccountingDisplay::dateTime($target['due_at'] ?? null) }}</span>
                                </div>
                                <strong class="accounting-proof-target-item__amount">{{ \App\Actions\Finance\AccountingDisplay::money($target['available_balance']) }}</strong>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <div id="accounting-proof-blocker" class="tala-warning-banner accounting-source-warning" role="status">
                        <h4>Payment target changed</h4>
                        <p>Fees or payment due dates changed after this receipt was uploaded. Review the account before recording a payment.</p>
                        <p>Submitted for {{ collect($proof->obligation_snapshot)->pluck('label')->join(', ') }}.</p>
                    </div>
                @endif
            </section>
        </div>
        @if ($proof->possible_duplicate)
            <div class="tala-notice-card tala-notice-card--warning accounting-source-warning" role="status">
                <h3>Possible duplicate receipt</h3>
                <p>Check recorded payments below before verifying this receipt.</p>
            </div>
        @endif
    </div>
    <footer class="tala-card__footer accounting-comparison-actions accounting-proof-actions">
        <div class="accounting-proof-actions__buttons">
            @if ($sourceCurrent)
                {{ $this->getAction('verifyPaymentEvidence', isMounting: false) }}
            @else
                <x-filament::button color="gray" icon="heroicon-o-check-circle" aria-describedby="accounting-proof-blocker" disabled>Verify payment</x-filament::button>
            @endif
            {{ $this->getAction('rejectPaymentEvidence', isMounting: false)->color('gray') }}
        </div>
        <p class="accounting-comparison-note">The receipt has not been recorded as a payment.</p>
    </footer>
</section>
