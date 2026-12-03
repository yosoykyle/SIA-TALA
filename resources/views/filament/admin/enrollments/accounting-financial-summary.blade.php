<section class="tala-task-surface accounting-section-card accounting-section-card--two-tone accounting-financial-summary" aria-labelledby="accounting-financial-context-heading">
    <header class="accounting-section-card__header">
        <h2 id="accounting-financial-context-heading">Charges and payment schedule</h2>
        @if ($recordedAssessment)
            <span class="accounting-payment-row__meta">{{ \App\Actions\Finance\AccountingDisplay::assessmentBasisLabel($recordedAssessment->assessment_basis) }}</span>
        @endif
    </header>
    <div class="accounting-section-card__body">
        <div class="accounting-financial-summary-grid">
            <section aria-labelledby="account-approved-charges">
                <h3 id="account-approved-charges">{{ $ordinary ? 'Approved charges' : 'Recorded charges' }}</h3>
                @if ($recordedAssessment)
                    <x-data-table label="Recorded assessment charges">
                        <thead><tr><th scope="col">Charge</th><th scope="col" class="tala-data-table-number">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($recordedAssessment->lines as $line)<tr><th scope="row">{{ $line->description_snapshot }}</th><td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::money($line->amount) }}</td></tr>@endforeach
                        </tbody>
                        <tfoot>
                            <tr class="accounting-fee-plan-table-total"><th scope="row">Total</th><td class="tala-data-table-number">{{ \App\Actions\Finance\AccountingDisplay::money($recordedAssessment->total) }}</td></tr>
                        </tfoot>
                    </x-data-table>
                @else
                    <x-servitech-empty-state heading="No assessment recorded" heading-tag="h4" description="No assessment has been recorded for this account." icon="heroicon-o-document-currency-dollar" icon-color="gray" tone="neutral" />
                @endif
            </section>
            <section aria-labelledby="account-payment-dates">
                <h3 id="account-payment-dates">Payment schedule</h3>
                @if ($ordinary)
                    @php($laterFees = collect($position['obligations'])->where('is_due', false)->sum('balance'))
                    @if ($laterFees > 0)<p class="accounting-comparison-note">Later fees <strong>{{ \App\Actions\Finance\AccountingDisplay::money($laterFees) }}</strong></p>@endif
                    <x-data-table label="Current assessment payment dates">
                        <thead><tr><th scope="col">Target and due date</th><th scope="col" class="tala-data-table-number">Remaining</th></tr></thead>
                        <tbody>
                            @foreach ($position['obligations'] as $obligation)
                                @php($obligationStatus = \App\Actions\Finance\AccountingDisplay::obligationStatus($obligation))
                                <tr>
                                    <th scope="row">
                                        {{ $obligation['label'] }}
                                        <span class="tala-data-table-secondary">{{ \App\Actions\Finance\AccountingDisplay::dateTime($obligation['due_at'] ?? null) }}</span>
                                        @if ((float) ($obligation['payment_applied'] ?? 0) > 0)
                                            <span class="tala-data-table-secondary">{{ \App\Actions\Finance\AccountingDisplay::money($obligation['payment_applied']) }} verified payment</span>
                                        @endif
                                        @if ((float) ($obligation['coverage_applied'] ?? 0) > 0)
                                            <span class="tala-data-table-secondary">{{ \App\Actions\Finance\AccountingDisplay::money($obligation['coverage_applied']) }} approved coverage</span>
                                        @endif
                                    </th>
                                    <td class="tala-data-table-number">
                                        {{ \App\Actions\Finance\AccountingDisplay::money($obligation['balance']) }}
                                        <span class="tala-data-table-secondary">{{ $obligationStatus['label'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-data-table>
                @else
                    <x-servitech-empty-state heading="Payment schedule unavailable" heading-tag="h4" description="Current payment dates are unavailable while the account needs review." icon="heroicon-o-calendar-days" icon-color="gray" tone="neutral" />
                @endif
            </section>
        </div>
    </div>
    @if ($recordedAssessment)
        <footer class="accounting-section-card__footer accounting-financial-summary-source">
            <p>{{ \App\Actions\Finance\AccountingDisplay::assessmentBasisLabel($recordedAssessment->assessment_basis) }} · {{ \App\Actions\Finance\AccountingDisplay::assessmentStateLabel($recordedAssessment->state) }}@if (filled($recordedAssessment->authority_reference)) · {{ $recordedAssessment->authority_reference }}@endif @if ($recordedAssessment->authority_date) · {{ \App\Actions\Finance\AccountingDisplay::date($recordedAssessment->authority_date) }}@endif</p>
            @if (data_get($recordedAssessment->source_snapshot, 'no_payment_required_authority_reference'))<p>No enrollment payment: {{ data_get($recordedAssessment->source_snapshot, 'no_payment_required_authority_reference') }}</p>@endif
        </footer>
    @endif
</section>
