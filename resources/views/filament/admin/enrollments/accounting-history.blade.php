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
            <x-data-table :label="$group['title'].' · newest first'" class="accounting-history-table" records>
                <thead><tr><th scope="col">Recorded on</th><th scope="col">{{ $group['recordLabel'] }}</th>@if ($group['amountLabel'] !== '')<th scope="col" class="tala-data-table-number">{{ $group['amountLabel'] }}</th>@endif</tr></thead>
                <tbody>
                    @foreach ($group['records'] as $entry)
                        @include('filament.admin.enrollments.accounting-history-entry', ['record' => $entry['record'], 'kind' => $entry['kind']])
                    @endforeach
                </tbody>
            </x-data-table>
            @if ($group['records']->hasPages())<x-record-collection-footer :paginator="$group['records']" :label="str($group['recordLabel'])->lower()->plural()->toString()" />@endif
        </section>
    @empty
        @if ($lifecycleHistory['reviewHistory']->total() === 0)<x-servitech-empty-state heading="No account history yet" heading-tag="h3" description="Earlier assessments, submitted receipts, exports, and reviewed student changes will appear here." illustrated />@endif
    @endforelse
    @if ($lifecycleHistory['reviewHistory']->total() > 0)
        @include('filament.admin.enrollments.accounting-lifecycle-history', $lifecycleHistory)
    @endif
</section>
