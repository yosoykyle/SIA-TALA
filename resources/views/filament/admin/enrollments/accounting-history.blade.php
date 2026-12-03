@php
    $inAccountWorkspace = $inAccountWorkspace ?? false;
    $lifecycleHistory = $lifecycleHistory ?? $this->lifecycleReviewData();
    $hasVerifiedPayments = $account?->payments->contains(\App\Actions\Finance\AccountingDisplay::isVerifiedPayment(...)) ?? false;

    if (! isset($visibleHistoryGroups)) {
        $shownProofIds = $account?->payments
            ? $account->payments
                ->whereIn('state', [\App\Models\Payment::StatePosted, \App\Models\Payment::StateReversal])
                ->pluck('payment_evidence_version_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->all()
            : [];

        $visibleHistoryGroups = collect($historyGroups)->map(function (array $group, string $kind) use ($assessment, $shownProofIds): ?array {
            if (in_array($kind, ['payment', 'coverage'], true)) {
                return null;
            }

            if ($kind === 'assessment' && $assessment !== null) {
                $filtered = $group['records']->getCollection()
                    ->reject(fn (array $entry): bool => (int) $entry['record']->id === (int) $assessment->id)
                    ->values();

                if ($group['records']->total() <= 1 && $filtered->isEmpty()) {
                    return null;
                }

                $removed = $group['records']->getCollection()->count() - $filtered->count();

                return [
                    ...$group,
                    'records' => new \Illuminate\Pagination\LengthAwarePaginator(
                        $filtered,
                        max(0, $group['records']->total() - $removed),
                        $group['records']->perPage(),
                        $group['records']->currentPage(),
                        ['pageName' => $group['records']->getPageName()],
                    ),
                ];
            }

            if ($kind === 'proof') {
                $filtered = $group['records']->getCollection()
                    ->reject(fn (array $entry): bool => $entry['record']->state === \App\Models\PaymentEvidenceVersion::StateRejected
                        || in_array((int) $entry['record']->id, $shownProofIds, true))
                    ->values();

                if ($filtered->isEmpty() && $group['records']->total() === $group['records']->getCollection()->count()) {
                    return null;
                }

                $removed = $group['records']->getCollection()->count() - $filtered->count();

                return [
                    ...$group,
                    'records' => new \Illuminate\Pagination\LengthAwarePaginator(
                        $filtered,
                        max(0, $group['records']->total() - $removed),
                        $group['records']->perPage(),
                        $group['records']->currentPage(),
                        ['pageName' => $group['records']->getPageName()],
                    ),
                ];
            }

            return $group;
        })->filter()->all();
    }
@endphp
<section class="accounting-history-ledger" aria-labelledby="account-history-heading">
    @if ($inAccountWorkspace)
        <h3 id="account-history-heading" class="sr-only">Account history</h3>
    @else
        <header class="accounting-history-heading">
            <div><h2 id="account-history-heading">Account history</h2><p>Audit trail, earlier assessments, and supporting records.</p></div>
        </header>
    @endif
    @if ($account === null && $lifecycleHistory['reviewHistory']->total() > 0)
        <p class="accounting-history-note">No charges or payments recorded yet; reviewed student changes appear below.</p>
    @elseif ($account !== null && ! $hasVerifiedPayments && $visibleHistoryGroups !== [])
        <p class="accounting-history-note">No verified payments recorded.</p>
    @endif
    @forelse ($visibleHistoryGroups as $kind => $group)
        <section class="accounting-history-group" aria-labelledby="account-history-{{ $kind }}-heading">
            <h3 id="account-history-{{ $kind }}-heading"><x-filament::icon :icon="$group['icon']" aria-hidden="true" />{{ $group['title'] }}</h3>
            @if ($kind === 'proof')
                <ul class="accounting-receipt-list" aria-label="{{ $group['title'] }} · newest first">
                    @foreach ($group['records'] as $entry)
                        @php
                            $proofRecord = $entry['record'];
                            $proofStatusLabel = \App\Actions\Finance\AccountingDisplay::evidenceStateLabel($proofRecord->state);
                            $proofStatusColor = match ($proofRecord->state) {
                                \App\Models\PaymentEvidenceVersion::StateVerified => 'success',
                                \App\Models\PaymentEvidenceVersion::StateRejected => 'danger',
                                \App\Models\PaymentEvidenceVersion::StateSubmitted => 'warning',
                                default => 'gray',
                            };
                            $proofTargets = collect($proofRecord->obligation_snapshot ?? [])->pluck('label')->filter()->implode(', ');
                            $proofFacts = collect([
                                'Submitted' => \App\Actions\Finance\AccountingDisplay::dateTime($entry['at'], fallback: 'Date not recorded'),
                                'Paid on' => \App\Actions\Finance\AccountingDisplay::dateTime($proofRecord->paid_at, fallback: 'Date not recorded'),
                                'Targets' => $proofTargets !== '' ? $proofTargets : null,
                                'Reviewed' => $proofRecord->reviewed_at ? \App\Actions\Finance\AccountingDisplay::dateTime($proofRecord->reviewed_at, fallback: 'Date not recorded') : null,
                                'Review note' => filled($proofRecord->review_note) ? $proofRecord->review_note : null,
                            ])->filter(fn ($value): bool => filled($value));
                        @endphp
                        <li class="accounting-receipt-row" wire:key="account-history-proof-{{ $proofRecord->id }}">
                            <div class="accounting-receipt-row__main">
                                <div class="accounting-receipt-row__header">
                                    <strong>Submitted receipt</strong>
                                    <x-filament::badge :color="$proofStatusColor">{{ $proofStatusLabel }}</x-filament::badge>
                                </div>
                                <p class="accounting-payment-row__meta">
                                    {{ \App\Actions\Finance\AccountingDisplay::channelDetailLabel($proofRecord->channel, $proofRecord->channel_snapshot) }}@if ($proofRecord->payment_reference) · {{ $proofRecord->payment_reference }}@endif
                                </p>
                                @if ($proofFacts->isNotEmpty())
                                    <dl class="accounting-details-grid">
                                        @foreach ($proofFacts as $label => $value)
                                            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                        @endforeach
                                    </dl>
                                @endif
                                @if ($proofRecord->possible_duplicate)
                                    <p class="accounting-review-note">Possible duplicate: check recorded payments before verifying.</p>
                                @endif
                            </div>
                            <div class="accounting-receipt-row__aside">
                                <div class="accounting-receipt-row__amount-group">
                                    <strong class="accounting-payment-row__amount">{{ \App\Actions\Finance\AccountingDisplay::money($proofRecord->claimed_amount) }}</strong>
                                    <span class="accounting-receipt-row__caption">claimed</span>
                                </div>
                                <div class="accounting-payment-row__actions">
                                    <x-payment-proof-viewer :proof="$proofRecord" label="View receipt" />
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <x-data-table :label="$group['title'].' · newest first'" class="accounting-history-table" records>
                    <thead><tr><th scope="col">Recorded on</th><th scope="col">{{ $group['recordLabel'] }}</th>@if ($group['amountLabel'] !== '')<th scope="col" class="tala-data-table-number">{{ $group['amountLabel'] }}</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($group['records'] as $entry)
                            @include('filament.admin.enrollments.accounting-history-entry', ['record' => $entry['record'], 'kind' => $entry['kind']])
                        @endforeach
                    </tbody>
                </x-data-table>
            @endif
            @if ($group['records']->hasPages())<x-record-collection-footer :paginator="$group['records']" :label="str($group['recordLabel'])->lower()->plural()->toString()" />@endif
        </section>
    @empty
        @if ($lifecycleHistory['reviewHistory']->total() === 0)<x-servitech-empty-state heading="No account history yet" heading-tag="h3" description="Earlier assessments, submitted receipts, exports, and reviewed student changes will appear here." illustrated />@endif
    @endforelse
    @if ($lifecycleHistory['reviewHistory']->total() > 0)
        @include('filament.admin.enrollments.accounting-lifecycle-history', $lifecycleHistory)
    @endif
</section>
