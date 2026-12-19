@php
    $available = $statement['position']['state'] !== 'Unavailable';
    $isAccounting = auth()->user()?->hasRole(\App\Models\User::StaffRoleAccounting) ?? false;
    $money = fn ($value) => $value === null ? 'Unavailable' : 'PHP '.number_format((float) $value, 2);
    $date = fn ($value) => $value === null ? 'Not recorded' : \App\Support\DisplayDateTime::format(\Carbon\CarbonImmutable::parse($value), 'M j, Y');
    $backUrl = $isAccounting
        ? \App\Filament\Resources\Enrollments\EnrollmentResource::getUrl('view', ['record' => $statement['account']->enrollment_id], panel: 'admin')
        : (auth()->user()->hasRole('student') ? \App\Filament\Student\Pages\Finance::getUrl(panel: 'student') : \App\Filament\Applicant\Pages\Enrollment::getUrl(panel: 'applicant'));
@endphp
<x-official-output-layout title="Statement of Account" :context="$statement['is_historical'] ? 'Earlier account · current position' : 'Account position as of generation'" :subtitle="$statement['term']" document-class="finance-output" :back-url="$backUrl" back-label="Back to account">
    <x-slot:documentStyles><link rel="stylesheet" href="{{ asset('css/tala-finance-output.css').'?v='.filemtime(public_path('css/tala-finance-output.css')) }}"></x-slot:documentStyles>
    <p class="finance-owner"><strong>{{ $statement['owner'] }}</strong>@if (filled($statement['student_number'] ?? null)) · <span style="font-variant-numeric: tabular-nums;">{{ $statement['student_number'] }}</span>@endif · {{ $statement['program'] }}</p>
    @if ($statement['is_historical'])
        <p class="finance-source">Opened from an earlier assessment. This statement shows the account position as of generation.</p>
    @endif
    @php
        $priorSummary = $statement['prior_balance_summary'] ?? null;
        $hasPriorBalance = is_array($priorSummary) && ($priorSummary['has_unpaid_balance'] ?? false) === true;
        $combinedRemaining = $statement['combined_remaining_balance'] ?? null;
    @endphp
    @if ($available)
        <dl class="finance-position">
            <div><dt>Amount due now</dt><dd>{{ $money($statement['position']['current_due']) }}</dd></div>
            <div><dt>Later fees remaining</dt><dd>{{ $money(collect($statement['position']['obligations'])->where('is_due', false)->sum('balance')) }}</dd></div>
            <div><dt>{{ $hasPriorBalance ? 'Remaining current-term balance' : 'Remaining term balance' }}</dt><dd>{{ $money($statement['position']['remaining_balance']) }}</dd></div>
            @if ($hasPriorBalance)
                <div><dt>Balance forwarded from previous term(s)</dt><dd>{{ $money($priorSummary['total_unpaid']) }}</dd></div>
                @if ($combinedRemaining !== null)
                    <div><dt>Combined total balance</dt><dd>{{ $money($combinedRemaining) }}</dd></div>
                @endif
            @endif
        </dl>
    @else
        <section class="official-output-notice finance-unavailable" role="status"><h2>Balance unavailable</h2><p>{{ $statement['position']['reason'] ?? 'Accounting must review the assessment source before a balance can be shown.' }}</p><p>Contact Accounting, then refresh your account.</p><p class="finance-source">This is not a zero or cleared balance. The records below remain on file.</p></section>
    @endif
    @if ($hasPriorBalance)
        <section>
            <h2>Balance forwarded from previous term(s)</h2>
            <p class="finance-source">Prior-term balances remain on their own term ledger so receipts and payment allocations stay accurate.</p>
            <div class="official-output-table finance-responsive-table">
                <table>
                    <thead><tr><th scope="col">Prior term</th><th scope="col">Status</th><th scope="col">Remaining balance</th></tr></thead>
                    <tbody>
                        @foreach (($priorSummary['accounts'] ?? []) as $priorRow)
                            @php
                                $priorTermText = collect([$priorRow['term_label'] ?? null, $priorRow['academic_year_label'] ?? null])->filter()->implode(' · ');
                                $priorRowPn = $priorRow['promissory_note'] ?? null;
                                $priorStatusText = match ($priorRowPn?->status) {
                                    \App\Models\FinancialAccommodation::StatusActive => 'Promissory note active (due '.($priorRowPn->expires_on?->format('M j, Y') ?? 'as agreed').')',
                                    \App\Models\FinancialAccommodation::StatusPending => 'Promissory note pending review',
                                    default => 'Unpaid prior balance',
                                };
                            @endphp
                            <tr>
                                <td data-label="Prior term">{{ $priorTermText !== '' ? $priorTermText : 'Prior Term' }}</td>
                                <td data-label="Status">{{ $priorStatusText }}</td>
                                <td data-label="Remaining balance">{{ $money($priorRow['remaining_balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="accounting-fee-plan-table-total finance-table-total">
                            <th scope="row" colspan="2">Total balance forwarded</th>
                            <td data-label="Total balance forwarded">{{ $money($priorSummary['total_unpaid']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    @endif
    <section>
        <h2>{{ ! $statement['has_current_assessment'] ? 'Retained historical charges' : ($available ? 'Charges' : 'Recorded charges') }}</h2>
        @if (! $available)<p class="finance-source">{{ $statement['has_current_assessment'] ? 'Recorded assessment details.' : 'Retained historical assessment details.' }} A current balance cannot be calculated yet.</p>@endif
        @if ($statement['assessment']->lines->isNotEmpty())
            <div class="official-output-table finance-responsive-table"><table><thead><tr><th scope="col">Description</th><th scope="col">Amount</th></tr></thead><tbody>
                @foreach ($statement['assessment']->lines as $line)<tr><td data-label="Description">{{ $line->description_snapshot }}</td><td data-label="Amount">{{ $money($line->amount) }}</td></tr>@endforeach
            </tbody><tfoot>
                <tr class="accounting-fee-plan-table-total finance-table-total"><th scope="row">Total</th><td data-label="Total">{{ $money($statement['assessment']->total) }}</td></tr>
            </tfoot></table></div>
        @else<p>Charge details are not recorded. Contact Accounting for the assessment breakdown.</p>@endif
    </section>
    <section><h2>{{ $available ? 'Account activity' : 'Recorded account activity' }}</h2>
        @if ($statement['activity']->isEmpty())<p>No verified payment or approved coverage is recorded. Submitted receipts are separate from a verified payment.</p>
        @else<div class="official-output-table finance-responsive-table"><table><thead><tr><th scope="col">Date</th><th scope="col">Activity</th><th scope="col">Details</th><th scope="col">Amount</th></tr></thead><tbody>
            @foreach ($statement['activity'] as $event)
                @php
                    $isPaymentEvent = in_array($event['description'], ['Verified payment', 'Payment reversal'], true);
                    $referenceText = ($isAccounting || ! $isPaymentEvent)
                        ? ($event['reference'] ?: 'Reference not recorded')
                        : 'Verified TALA posting';
                @endphp
                <tr><td data-label="Date">{{ $date($event['date']) }}</td><td data-label="Activity">{{ $event['description'] }}<span class="finance-source">{{ $event['state'] }}</span></td><td data-label="Details">{{ $event['details'] }}<span class="finance-source">{{ $referenceText }}@if ($event['external_reference']) · External reference {{ $event['external_reference'] }}@endif</span></td><td data-label="Amount">{{ $money($event['amount']) }}</td></tr>
            @endforeach
        </tbody></table></div>@endif
    </section>
    @if ($available)
        <section><h2>Payment schedule</h2><div class="official-output-table finance-responsive-table"><table><thead><tr><th scope="col">Description</th><th scope="col">Due</th><th scope="col">Scheduled</th><th scope="col">Remaining</th><th scope="col">Status</th></tr></thead><tbody>
            @foreach ($statement['position']['obligations'] as $obligation)<tr><td data-label="Description">{{ $obligation['label'] }}</td><td data-label="Due">{{ $date($obligation['due_at']) }}</td><td data-label="Scheduled">{{ $money($obligation['amount']) }}</td><td data-label="Remaining">{{ $money($obligation['balance']) }}</td><td data-label="Status">{{ $obligation['balance'] === '0.00' ? 'Satisfied' : ($obligation['is_due'] ? 'Due' : 'Upcoming') }}</td></tr>@endforeach
        </tbody></table></div></section>
    @endif
    <p class="finance-source">@if ($isAccounting)Account TERM-ACCOUNT-{{ $statement['account']->id }} · @endif{{ $statement['has_current_assessment'] ? 'Assessment' : 'Historical assessment' }} {{ $statement['assessment']->version }} · {{ \App\Actions\Finance\AccountingDisplay::assessmentBasisLabel($statement['assessment']->assessment_basis) }}{{ filled($statement['authority_reference']) ? ' · Approval '.$statement['authority_reference'] : '' }}{{ filled($statement['authority_date']) ? ' · '.$statement['authority_date'] : '' }}<br>As of {{ \App\Support\DisplayDateTime::format($statement['generated_at']) }} · {{ config('app.display_timezone') }}</p>
    <div class="official-output-notice">{{ $statement['disclaimer'] }}</div>
</x-official-output-layout>
