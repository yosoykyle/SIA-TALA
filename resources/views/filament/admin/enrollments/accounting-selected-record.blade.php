@php
    $ordinary = $reviewState === 'ordinary';
    $workSections = ! empty($workSections) ? $workSections : $this->accountingWorkspaceSections();
    $historyGroups = $historyGroups ?? ($account !== null ? $this->accountingHistoryGroups() : []);
    $lifecycleData = isset($pendingReviews, $reviewHistory, $reviewAccountAvailable)
        ? ['pendingReviews' => $pendingReviews, 'reviewHistory' => $reviewHistory, 'reviewAccountAvailable' => $reviewAccountAvailable]
        : $this->lifecycleReviewData();
    $headingLevel = $this->isAccountingWorkspace() ? 'h2' : 'h1';
    $money = app(\App\Support\DecimalMoney::class);

    $paymentsMissingOr = $account?->payments
        ? $account->payments
            ->filter(fn (\App\Models\Payment $payment): bool => \App\Actions\Finance\AccountingDisplay::isVerifiedPayment($payment)
                && blank($payment->or_number)
                && ($this->getAction('mapOfficialReceipt', isMounting: false))(['payment' => $payment->id])->isVisible())
            ->sortByDesc('paid_at')
            ->values()
        : collect();

    $canRecordOnsite = $account && $this->getAction('recordOnsitePayment', isMounting: false)?->isVisible();
    $canRecordCoverage = $account && $ordinary && $this->getAction('recordApprovedCoverage', isMounting: false)?->isVisible();

    $paidCents = $position !== null
        ? $money->toCents((string) ($position['payment_applied'] ?? '0')) + $money->toCents((string) ($position['coverage_applied'] ?? '0'))
        : 0;

    $balanceClass = '';
    $balanceLabel = 'Balance due';
    $balanceText = 'Under review';
    $dueDateSubtitle = null;
    if ($ordinary && $position !== null) {
        $dueCents = $money->toCents((string) ($position['current_due'] ?? '0'));
        $remainingCents = $money->toCents((string) ($position['remaining_balance'] ?? '0'));
        if ($dueCents > 0) {
            $balanceClass = 'is-due';
            $balanceLabel = 'Due now';
            $balanceText = \App\Actions\Finance\AccountingDisplay::money($position['current_due']);
            $nextDue = collect($position['obligations'] ?? [])->first(
                fn (array $obligation): bool => (bool) ($obligation['is_due'] ?? false)
                    && $money->toCents((string) ($obligation['balance'] ?? '0')) > 0,
            ) ?? ($position['next_obligation'] ?? null);
            if (is_array($nextDue) && filled($nextDue['due_at'] ?? null)) {
                $dueDateSubtitle = 'Due '.\App\Actions\Finance\AccountingDisplay::date($nextDue['due_at']);
            }
        } elseif ($remainingCents > 0) {
            $balanceLabel = 'Remaining term fees';
            $balanceText = \App\Actions\Finance\AccountingDisplay::money($position['remaining_balance']);
            $nextUpcoming = $position['next_obligation'] ?? null;
            if (is_array($nextUpcoming) && filled($nextUpcoming['due_at'] ?? null)) {
                $dueDateSubtitle = 'Next due '.\App\Actions\Finance\AccountingDisplay::date($nextUpcoming['due_at']);
            }
        } else {
            $balanceClass = 'is-cleared';
            $balanceLabel = 'Balance due';
            $balanceText = 'PHP 0.00';
        }
    }

    $accountStatusBadge = match (true) {
        ! $ordinary => ['label' => 'Needs review', 'color' => 'warning'],
        $requirement['state'] === 'Cleared' && $position !== null && $money->toCents((string) ($position['remaining_balance'] ?? '0')) === 0 => ['label' => 'Paid in full', 'color' => 'success'],
        $requirement['state'] === 'Cleared' => ['label' => 'Enrollment payment satisfied', 'color' => 'success'],
        default => ['label' => 'Enrollment payment pending', 'color' => 'warning'],
    };

    $outcomeLabel = \App\Actions\Finance\AccountingDisplay::enrollmentOutcomeLabel($case->canonical_outcome);
    $outcomeColor = match (true) {
        $case->canonical_outcome === \App\Models\Enrollment::OutcomeOfficiallyEnrolled => 'success',
        in_array($case->canonical_outcome, \App\Models\Enrollment::cancelledOutcomes(), true) || $case->canonical_outcome === \App\Models\Enrollment::OutcomeNotEnrolled => 'danger',
        default => 'warning',
    };
    $termLabel = collect([$case->term?->academicYear?->label, $case->term?->label])->filter()->implode(' · ') ?: 'Term unavailable';
    $reservationDeadline = $proposal?->items?->map(fn ($item) => $item->reservation?->deadline)->filter()->sort()->first();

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

    $historyEntryCount = collect($visibleHistoryGroups)->sum(fn (array $group): int => $group['records']->total())
        + ($lifecycleData['reviewHistory']->total() ?? 0);

    $hasSubjects = $proposal && $proposal->items->isNotEmpty();
    $showTorCard = $student && ($hasTranscriptRequests ?? false)
        && \App\Filament\Resources\TranscriptRequests\TranscriptRequestResource::canViewAny();
@endphp
<div class="accounting-selected-record">
    <x-record-identity
        :name="$name"
        :number="\App\Actions\Finance\AccountingDisplay::learnerIdentifier($case)"
        :program="\App\Actions\Finance\AccountingDisplay::learnerProgram($case, '') ?: null"
        :initials="$initials"
        :photo-url="$student?->adminPhotoUrl()"
        :heading-level="$headingLevel"
        class="tala-record-hero accounting-identity-card"
    >
        <x-slot:status>
            <x-filament::badge :color="$outcomeColor">{{ $outcomeLabel }}</x-filament::badge>
        </x-slot:status>
        <x-slot:details>
            <section class="accounting-context-strip" aria-labelledby="accounting-enrollment-details-heading">
                <h2 id="accounting-enrollment-details-heading" class="sr-only">Enrollment details</h2>
                <dl class="accounting-context-strip__grid">
                    <div class="accounting-context-strip__item">
                        <dt>Term</dt>
                        <dd>{{ $termLabel }}</dd>
                    </div>
                    @if ($case->case_reference)
                        <div class="accounting-context-strip__item">
                            <dt>Ref</dt>
                            <dd><x-application-reference :value="$case->case_reference" filament /></dd>
                        </div>
                    @endif
                    @if ($case->updated_at)
                        <div class="accounting-context-strip__item">
                            <dt>Updated</dt>
                            <dd>{{ \App\Actions\Finance\AccountingDisplay::dateTime($case->updated_at) }}</dd>
                        </div>
                    @endif
                    @if ($reservationDeadline)
                        <div class="accounting-context-strip__item">
                            <dt>Seats reserved until</dt>
                            <dd>{{ \App\Actions\Finance\AccountingDisplay::dateTime($reservationDeadline) }}</dd>
                        </div>
                    @endif
                </dl>
            </section>
        </x-slot:details>
    </x-record-identity>

    @if ($account)
        <section class="tala-task-surface accounting-balance-bar" aria-label="Account financial summary">
            <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
                <div @class(['accounting-balance-bar__metric', $balanceClass])>
                    <dt>{{ $balanceLabel }}</dt>
                    <dd>
                        {{ $balanceText }}
                        @if ($dueDateSubtitle)
                            <span class="accounting-kpi-sub">{{ $dueDateSubtitle }}</span>
                        @endif
                    </dd>
                </div>
                <div class="accounting-balance-bar__metric">
                    <dt>Total assessed</dt>
                    <dd>{{ $recordedAssessment !== null ? \App\Actions\Finance\AccountingDisplay::money($recordedAssessment->total) : 'Not assessed' }}</dd>
                </div>
                <div class="accounting-balance-bar__metric">
                    <dt>Paid</dt>
                    <dd>{{ $position !== null ? \App\Actions\Finance\AccountingDisplay::cents($paidCents) : 'Not recorded' }}</dd>
                </div>
                <div class="accounting-balance-bar__metric">
                    <dt>Status</dt>
                    <dd><x-filament::badge :color="$accountStatusBadge['color']">{{ $accountStatusBadge['label'] }}</x-filament::badge></dd>
                </div>
            </dl>
            @if ($canRecordOnsite || $canRecordCoverage || $recordedAssessment)
                <div class="accounting-balance-bar__actions accounting-balance-bar__actions--balanced">
                    @if ($canRecordOnsite){{ $this->getAction('recordOnsitePayment', isMounting: false) }}@endif
                    @if ($canRecordCoverage){{ $this->getAction('recordApprovedCoverage', isMounting: false)->color('gray') }}@endif
                    @if ($this->getAction('recordPromissoryNote', isMounting: false)?->isVisible()){{ $this->getAction('recordPromissoryNote', isMounting: false)->color('gray')->outlined(false) }}@endif
                    @if ($recordedAssessment)
                        <x-filament::button tag="a" color="gray" icon="heroicon-o-document-text" :href="route('finance.statement', $recordedAssessment)" target="_blank" rel="noopener">Open account statement</x-filament::button>
                    @endif
                </div>
            @endif
        </section>
    @endif

    @php
        $activeOrPendingPn = $this->activeOrPendingPromissoryNote();
    @endphp
    @if ($activeOrPendingPn instanceof \App\Models\FinancialAccommodation)
        @php
            $pnIsPending = $activeOrPendingPn->status === \App\Models\FinancialAccommodation::StatusPending;
            $pnNote = collect([
                'Maker: '.($activeOrPendingPn->promissory_maker ?? 'Student'),
                'Covered balance: '.\App\Actions\Finance\AccountingDisplay::money($activeOrPendingPn->covered_amount),
                'Due: '.($activeOrPendingPn->expires_on?->format('M j, Y') ?? 'Not set'),
            ])->implode(' · ');
        @endphp
        <x-servitech-task-state
            :attention="$pnIsPending"
            :success="! $pnIsPending"
            :heading="$pnIsPending ? 'Promissory note request pending review' : 'Active promissory note'"
            :badge="$pnIsPending ? 'Pending review' : 'Active'"
            :badge-color="$pnIsPending ? 'warning' : 'success'"
            :description="filled($activeOrPendingPn->authority) ? $activeOrPendingPn->authority : ($pnIsPending ? 'Student requested a promissory note to unlock next-term enrollment while settling this balance.' : 'Approved promissory note allows next-term enrollment while this balance is settled.')"
            note-label="Promissory note details"
            :note="$pnNote"
        >
            <x-slot:footer>
                @if ($this->getAction('approvePromissoryNote', isMounting: false)?->isVisible()){{ $this->getAction('approvePromissoryNote', isMounting: false) }}@endif
                @if ($this->getAction('declinePromissoryNote', isMounting: false)?->isVisible()){{ $this->getAction('declinePromissoryNote', isMounting: false) }}@endif
                @if ($this->getAction('markPromissoryNoteDefaulted', isMounting: false)?->isVisible()){{ $this->getAction('markPromissoryNoteDefaulted', isMounting: false) }}@endif
                @if (filled($activeOrPendingPn->private_evidence_reference) && str_starts_with((string) $activeOrPendingPn->private_evidence_reference, 'promissory-note-evidence/'))
                    <x-filament::button
                        tag="a"
                        color="gray"
                        outlined
                        icon="heroicon-o-paper-clip"
                        :href="route('finance.promissory-note-evidence.view', $activeOrPendingPn)"
                        target="_blank"
                        rel="noopener"
                    >
                        View supporting document
                    </x-filament::button>
                @endif
            </x-slot:footer>
        </x-servitech-task-state>
    @endif

    @foreach ($workSections as $section => $sectionData)
        <div wire:key="account-work-{{ $section }}">
            @include('filament.admin.enrollments.'.$section, [...$sectionData, 'inAccountWorkspace' => true])
        </div>
    @endforeach

    @if ($account && $paymentsMissingOr->isNotEmpty())
        @php($latestMissingOr = $paymentsMissingOr->first())
        <x-tala-access-alert
            variant="warning"
            :title="$paymentsMissingOr->count() === 1 ? 'Official Receipt (OR) needed' : $paymentsMissingOr->count().' verified payments need an Official Receipt (OR)'"
            class="accounting-or-cue"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p>{{ \App\Actions\Finance\AccountingDisplay::money($latestMissingOr->amount) }} verified payment on {{ \App\Actions\Finance\AccountingDisplay::date($latestMissingOr->paid_at) }} has no OR number yet.</p>
                <div class="accounting-or-cue__actions">
                    {{ ($this->getAction('mapOfficialReceipt', isMounting: false))(['payment' => $latestMissingOr->id])->button() }}
                </div>
            </div>
        </x-tala-access-alert>
    @endif

    @if ($account)
        @include('filament.admin.enrollments.accounting-financial-summary', ['inAccountWorkspace' => true])
        @include('filament.admin.enrollments.accounting-account-activity', ['inAccountWorkspace' => true])
    @endif

    @if ($account || ($lifecycleStatus['reviewed'] ?? 0) > 0)
        <section id="account-audit-disclosure" class="tala-task-surface accounting-section-card" aria-labelledby="account-audit-heading">
            <header class="accounting-section-card__header">
                <div>
                    <h2 id="account-audit-heading">Audit &amp; review history</h2>
                    <p class="accounting-payment-row__meta">Earlier assessments, submitted receipts, exports, and reviewed student changes.</p>
                </div>
                <span class="accounting-payment-row__meta">{{ $historyEntryCount === 0 ? 'No audit entries yet' : $historyEntryCount.' '.str('entry')->plural($historyEntryCount) }}</span>
            </header>
            <div class="accounting-section-card__body">
                @include('filament.admin.enrollments.accounting-history', [
                    'historyGroups' => $historyGroups,
                    'visibleHistoryGroups' => $visibleHistoryGroups,
                    'lifecycleHistory' => $lifecycleData,
                    'inAccountWorkspace' => true,
                ])
            </div>
        </section>
    @endif

    @if ($hasSubjects || $showTorCard)
        <div class="accounting-bottom-grid">
            @if ($hasSubjects)
                <section class="tala-task-surface accounting-enrollment-card" aria-labelledby="accounting-subjects-heading">
                    <header class="accounting-enrollment-card__header">
                        <h2 id="accounting-subjects-heading">Subjects</h2>
                        <span class="accounting-subjects-head__count">{{ $proposal->items->count() }} {{ \Illuminate\Support\Str::plural('subject', $proposal->items->count()) }} · {{ (float) $proposal->items->sum('units_snapshot') }} units</span>
                    </header>
                    @include('filament.admin.enrollments.subjects', ['sourceKey' => 'accounting-bottom'])
                </section>
            @endif

            @if ($showTorCard)
                <section class="tala-task-surface accounting-tor-card" aria-labelledby="accounting-tor-heading">
                    <header class="accounting-enrollment-card__header">
                        <h2 id="accounting-tor-heading">TOR restrictions</h2>
                    </header>
                    <p class="accounting-payment-row__meta">Check Transcript of Records (TOR) requests for this student and place or lift a payment hold if needed.</p>
                    <div>
                        <x-filament::link icon="heroicon-o-shield-exclamation" :href="\App\Filament\Resources\TranscriptRequests\TranscriptRequestResource::getUrl('index', ['search' => $student->student_number])">Review TOR restrictions</x-filament::link>
                    </div>
                </section>
            @endif
        </div>
    @endif
</div>
