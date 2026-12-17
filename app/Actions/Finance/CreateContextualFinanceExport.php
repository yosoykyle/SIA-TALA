<?php

namespace App\Actions\Finance;

use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\FinanceExport;
use App\Models\OutputAccessLog;
use App\Models\Payment;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

class CreateContextualFinanceExport
{
    public const AccountStatusPurpose = 'Accounting account-position review';

    public const VerifiedPaymentsPurpose = 'Accounting verified-payment reconciliation';

    public const OutputTypeAccountStatus = 'FINANCE_ACCOUNT_STATUS_CSV';

    public const OutputTypeVerifiedPayments = 'FINANCE_VERIFIED_PAYMENTS_CSV';

    public const VerifiedPaymentsHeaders = [
        'Payment reference', 'Account reference', 'Student / applicant number', 'Student / applicant name', 'Term', 'Entry type',
        'Amount (PHP)', 'Channel', 'Masked external reference', 'Payment or refund at',
        'Verified at', 'Reverses payment reference', 'Verification basis',
    ];

    public const BatchCollectionsPurpose = 'Accounting batch verified-collections audit';

    public const AccountStatusAuditHeaders = [
        'Account reference', 'Student / applicant number', 'Student / applicant name', 'Program', 'Year level', 'Section', 'Term',
        'Assessed charges (PHP)', 'Verified cash (PHP)', 'Verified bank transfer (PHP)', 'Verified e-wallet (PHP)',
        'Verified payments applied (PHP)', 'Approved coverage applied (PHP)', 'Due now (PHP)',
        'Later fees (PHP)', 'Remaining term fees (PHP)', 'Balance status', 'Account status', 'Assessment version',
        'Assessment basis', 'Approval reference', 'As of',
    ];

    public const BatchVerifiedCollectionsHeaders = [
        'Payment reference', 'Account reference', 'Student / applicant number', 'Student / applicant name', 'Program', 'Year level', 'Section', 'Term',
        'Entry type', 'Channel', 'Amount (PHP)', 'Masked external reference', 'Payment or refund at', 'Verified at',
        'Reverses payment reference', 'Verification basis',
    ];

    public const AccountStatusHeaders = [
        'Account reference', 'Student / applicant number', 'Student / applicant name', 'Program', 'Term', 'Assessed charges (PHP)',
        'Verified payments applied (PHP)', 'Approved coverage applied (PHP)', 'Due now (PHP)',
        'Later fees (PHP)', 'Remaining term fees (PHP)', 'Account status', 'Assessment version',
        'Assessment basis', 'Approval reference', 'As of',
    ];

    public function __construct(
        private readonly TermAccountProjection $accounts,
        private readonly DecimalMoney $money,
    ) {}

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  array<string, mixed>  $scope
     */
    public function createAccountStatus(
        User $actor,
        string $purpose,
        Collection $enrollments,
        array $scope,
        ?CarbonImmutable $asOf = null,
        string $format = 'csv',
        bool $includeSummary = false,
    ): FinanceExport {
        $asOf ??= CarbonImmutable::now(config('app.timezone'));
        $normalizedFormat = strtolower($format) === 'xlsx' ? 'xlsx' : 'csv';
        $scopeWithFormat = [...$scope, 'format' => $normalizedFormat];

        if ($normalizedFormat === 'xlsx') {
            $audit = $this->buildAuditDataset($actor, $enrollments, $asOf);
            $summaryRows = $this->buildAccountStatusSummarySheetRows($audit['summary'], $scopeWithFormat, $asOf);

            return $this->persistXlsx(
                $actor,
                FinanceExport::TypeAccountStatus,
                self::AccountStatusPurpose,
                [
                    ['name' => 'Audit Summary', 'rows' => $summaryRows],
                    ['name' => 'Student Accounts', 'rows' => [self::AccountStatusAuditHeaders, ...$audit['account_rows']]],
                ],
                count($audit['account_rows']),
                [...$scopeWithFormat, 'audit_summary' => $audit['summary']],
                null,
                $asOf,
            );
        }

        $preview = $this->accountStatusPreview($actor, $enrollments, $asOf);
        $rows = array_map(array_values(...), $preview['rows']);
        if ($includeSummary && $rows !== []) {
            $summary = $this->auditSummaryForEnrollments($actor, $enrollments, $asOf);
            $rows = [
                ...$rows,
                [],
                ...$this->buildAccountStatusSummarySheetRows($summary, $scopeWithFormat, $asOf),
            ];
            $scopeWithFormat['audit_summary'] = $summary;
        }

        return $this->persist($actor, FinanceExport::TypeAccountStatus, self::AccountStatusPurpose,
            $preview['headers'], $rows, $scopeWithFormat, null, $asOf);
    }

    /**
     * Export all verified payments & reversals across a filtered cohort of enrollments,
     * with a Cash / Bank Transfer / E-Wallet cashflow reconciliation summary.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  array<string, mixed>  $scope
     */
    public function createBatchVerifiedCollections(
        User $actor,
        string $purpose,
        Collection $enrollments,
        array $scope = [],
        ?CarbonImmutable $asOf = null,
        string $format = 'csv',
        ?string $paidFrom = null,
        ?string $paidUntil = null,
    ): FinanceExport {
        $asOf ??= CarbonImmutable::now(config('app.timezone'));
        $normalizedFormat = strtolower($format) === 'xlsx' ? 'xlsx' : 'csv';
        $this->validateDateRange($paidFrom, $paidUntil);

        $audit = $this->buildAuditDataset($actor, $enrollments, $asOf, $paidFrom, $paidUntil);
        $this->authorize($actor, self::BatchCollectionsPurpose, count($audit['payment_rows']));

        $scopeWithMeta = [
            ...$scope,
            'format' => $normalizedFormat,
            'paid_from' => $paidFrom,
            'paid_until' => $paidUntil,
            'audit_summary' => $audit['summary'],
        ];

        $summaryRows = $this->buildCollectionsSummarySheetRows($audit['summary'], $scopeWithMeta, $asOf, $paidFrom, $paidUntil);

        if ($normalizedFormat === 'xlsx') {
            return $this->persistXlsx(
                $actor,
                FinanceExport::TypeVerifiedPayments,
                self::BatchCollectionsPurpose,
                [
                    ['name' => 'Cashflow Summary', 'rows' => $summaryRows],
                    ['name' => 'Verified Payments', 'rows' => [self::BatchVerifiedCollectionsHeaders, ...$audit['payment_rows']]],
                ],
                count($audit['payment_rows']),
                $scopeWithMeta,
                null,
                $asOf,
            );
        }

        $csvRows = $audit['payment_rows'];
        if ($csvRows !== []) {
            $csvRows = [
                ...$csvRows,
                [],
                ...$summaryRows,
            ];
        }

        return $this->persist(
            $actor,
            FinanceExport::TypeVerifiedPayments,
            self::BatchCollectionsPurpose,
            self::BatchVerifiedCollectionsHeaders,
            $csvRows,
            $scopeWithMeta,
            null,
            $asOf,
        );
    }

    /**
     * Compute cohort-level audit reconciliation totals for modal previews and exports.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{
     *     total_accounts: int,
     *     with_balance_count: int,
     *     cleared_count: int,
     *     needs_review_count: int,
     *     expected_assessed_cents: int,
     *     verified_cash_cents: int,
     *     verified_bank_cents: int,
     *     verified_ewallet_cents: int,
     *     verified_other_cents: int,
     *     verified_total_cents: int,
     *     coverage_applied_cents: int,
     *     uncollected_balance_cents: int,
     *     collection_rate_percent: float,
     *     payment_counts: array{cash: int, bank_transfer: int, e_wallet: int, other: int, total: int}
     * }
     */
    public function auditSummaryForEnrollments(
        User $actor,
        Collection $enrollments,
        ?CarbonImmutable $asOf = null,
        ?string $paidFrom = null,
        ?string $paidUntil = null,
    ): array {
        $asOf ??= CarbonImmutable::now(config('app.timezone'));
        $this->validateDateRange($paidFrom, $paidUntil);

        return $this->buildAuditDataset($actor, $enrollments, $asOf, $paidFrom, $paidUntil)['summary'];
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{headers:list<string>,rows:list<array<string,string|null>>}
     */
    public function accountStatusPreview(User $actor, Collection $enrollments, ?CarbonImmutable $asOf = null): array
    {
        $this->authorize($actor, self::AccountStatusPurpose, $enrollments->count());
        $asOf ??= CarbonImmutable::now(config('app.timezone'));
        $headers = self::AccountStatusHeaders;
        $current = Enrollment::query()->whereKey($enrollments->modelKeys())->with([
            'credentialUser',
            'studentProfile.program',
            'admissionApplication.program',
            'term',
            'currentProposalVersion.confirmation',
            'currentProposalVersion.curriculumVersion',
            'currentProposalVersion.items.reservation',
            'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
            'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
            'currentCorVersion',
            'termAccount.enrollment',
            'termAccount.assessments.obligations.paymentAllocations.payment',
            'termAccount.assessments.obligations.coverages',
        ])->get()->keyBy('id');
        $rows = $enrollments->map(function (Enrollment $requested) use ($actor, $asOf, $headers, $current): array {
            $enrollment = $current->get($requested->id);
            if (! $enrollment instanceof Enrollment) {
                throw ValidationException::withMessages(['export' => 'An account record changed. Refresh the account records before exporting.']);
            }
            Gate::forUser($actor)->authorize('view', $enrollment);
            $account = $enrollment->termAccount;
            if (! $account instanceof TermAccount) {
                throw ValidationException::withMessages(['export' => 'Every Account Status row must have a Term Account.']);
            }
            $assessment = $account->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();
            $position = $this->accounts->forAccount($account, $asOf, useLoadedRelations: true);
            $sources = app(IndividualAssessmentSources::class)->forEnrollment($enrollment, useLoadedRelations: true);
            $needsReview = $assessment === null || $position['state'] === 'Unavailable'
                || $sources['course_drop'] !== null
                || ($sources['adjustment'] && (int) $assessment->source_proposal_version_id !== (int) $enrollment->current_proposal_version_id);
            $laterCents = collect($position['obligations'])->where('is_due', false)
                ->sum(fn (array $row): int => $this->money->toCents($row['balance']));
            $identity = $this->learnerIdentity($enrollment);

            return array_combine($headers, [
                'TERM-ACCOUNT-'.$account->id,
                $identity['number'],
                $identity['name'],
                $identity['program'],
                $enrollment->term?->label,
                $assessment?->total,
                $needsReview ? null : $position['payment_applied'],
                $needsReview ? null : $position['coverage_applied'],
                $needsReview ? null : $position['current_due'],
                $needsReview ? null : $this->money->fromCents($laterCents),
                $needsReview ? null : $position['remaining_balance'],
                $needsReview ? 'Needs review' : ($this->money->greaterThanZero($position['current_due']) ? 'Payment due' : 'No payment due now'),
                $assessment !== null ? (string) $assessment->version : null,
                $assessment !== null ? Str::headline($assessment->assessment_basis) : null,
                $assessment?->authority_reference,
                $asOf->setTimezone(config('app.display_timezone'))->toRfc3339String(),
            ]);
        })->values()->all();

        return ['headers' => $headers, 'rows' => $rows];
    }

    /** @param array{state?:?string,from?:?string,until?:?string} $filters */
    public function createVerifiedPayments(User $actor, TermAccount $account, string $purpose, array $filters, ?CarbonImmutable $asOf = null): FinanceExport
    {
        $asOf ??= CarbonImmutable::now(config('app.timezone'));
        $account = $this->currentPaymentAccount($actor, $account);
        $payments = $this->verifiedPaymentsQuery($account, $filters)->limit(10001)->get();
        $this->authorize($actor, self::VerifiedPaymentsPurpose, $payments->count());

        return $this->persist($actor, FinanceExport::TypeVerifiedPayments, self::VerifiedPaymentsPurpose,
            self::VerifiedPaymentsHeaders, array_map(array_values(...), $this->verifiedPaymentRows($account, $payments)), $filters, $account, $asOf);
    }

    /**
     * @param  array{state?:?string,from?:?string,until?:?string}  $filters
     * @return array{headers:list<string>,rows:list<array<string,string|null>>,count:int,identity:array{name:?string,number:?string,program:string,term:?string}}
     */
    public function verifiedPaymentsPreview(User $actor, TermAccount $account, array $filters, ?CarbonImmutable $asOf = null): array
    {
        $account = $this->currentPaymentAccount($actor, $account);
        $query = $this->verifiedPaymentsQuery($account, $filters);

        return ['headers' => self::VerifiedPaymentsHeaders, 'rows' => $this->verifiedPaymentRows($account, (clone $query)->limit(5)->get()),
            'count' => (clone $query)->count(), 'identity' => $this->learnerIdentity($account->enrollment)];
    }

    private function currentPaymentAccount(User $actor, TermAccount $account): TermAccount
    {
        $this->authorize($actor, self::VerifiedPaymentsPurpose, 0);
        $current = TermAccount::query()->with(['enrollment.studentProfile.program', 'enrollment.admissionApplication.program', 'enrollment.credentialUser', 'enrollment.term', 'term'])->find($account->id);
        if ($current === null || $current->enrollment === null) {
            throw ValidationException::withMessages(['export' => 'The account changed. Refresh the account before exporting.']);
        }
        Gate::forUser($actor)->authorize('view', $current->enrollment);

        return $current;
    }

    /** @param array{state?:?string,from?:?string,until?:?string} $filters */
    private function verifiedPaymentsQuery(TermAccount $account, array $filters): Builder
    {
        Validator::make($filters, [
            'state' => ['nullable', 'in:'.Payment::StatePosted.','.Payment::StateReversal],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', ...(filled($filters['from'] ?? null) ? ['after_or_equal:from'] : [])],
        ], [
            'state.in' => 'Choose All entries, Verified payments or Reversals.',
            'from.date_format' => 'Enter a valid Verified from date.',
            'until.date_format' => 'Enter a valid Verified through date.',
            'until.after_or_equal' => 'Choose a Verified through date on or after Verified from.',
        ])->validate();
        $query = Payment::query()->where('term_account_id', $account->id)->whereIn('state', [Payment::StatePosted, Payment::StateReversal])->with('term');
        $query->when($filters['state'] ?? null, fn (Builder $query, string $state) => $query->where('state', $state));
        $query->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('verified_at', '>=', CarbonImmutable::parse($from, 'Asia/Manila')->startOfDay()->utc()));
        $query->when($filters['until'] ?? null, fn (Builder $query, string $until) => $query->where('verified_at', '<=', CarbonImmutable::parse($until, 'Asia/Manila')->endOfDay()->utc()));

        return $query->orderBy('verified_at')->orderBy('id');
    }

    /** @return array{name:?string,number:?string,program:string,term:?string} */
    private function learnerIdentity(Enrollment $enrollment): array
    {
        $profile = $enrollment->studentProfile;
        $application = $enrollment->admissionApplication;
        $program = $profile?->program ?? $application?->program;
        $name = collect([$profile?->first_name, $profile?->middle_name, $profile?->last_name])->filter()->implode(' ');
        if (blank($name)) {
            $name = collect([$application?->first_name, $application?->middle_name, $application?->last_name, $application?->extension_name])->filter()->implode(' ');
        }

        return ['name' => filled($name) ? $name : $enrollment->credentialUser?->name,
            'number' => filled($profile?->student_number) ? $profile->student_number : $application?->application_reference,
            'program' => collect([$program?->code, $program?->name])->filter()->implode(' — '), 'term' => $enrollment->term?->label];
    }

    /** @param Collection<int,Payment> $payments @return list<array<string,string|null>> */
    private function verifiedPaymentRows(TermAccount $account, Collection $payments): array
    {
        $identity = $this->learnerIdentity($account->enrollment);
        $originals = Payment::query()->where('term_account_id', $account->id)->whereKey($payments->pluck('reverses_payment_id')->filter())->get()->keyBy('id');

        return $payments->map(function (Payment $payment) use ($account, $identity, $originals): array {
            $original = $originals->get($payment->reverses_payment_id);
            $paidAt = $payment->state === Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at;

            return array_combine(self::VerifiedPaymentsHeaders, [
                $payment->provider_reference ?? 'PAYMENT-'.$payment->id, 'TERM-ACCOUNT-'.$account->id,
                $identity['number'], $identity['name'], $payment->term?->label ?? $account->term?->label,
                $payment->state === Payment::StateReversal ? 'Reversal' : 'Verified payment',
                $this->money->normalize($payment->amount), $payment->channelDetailLabel(),
                $this->mask($payment->external_check_reference ?? $payment->provider_reference),
                $paidAt?->setTimezone('Asia/Manila')->toRfc3339String(),
                $payment->verified_at?->setTimezone('Asia/Manila')->toRfc3339String(),
                $original !== null ? ($original->provider_reference ?? 'PAYMENT-'.$original->id) : null,
                filled($payment->verification_basis) ? Str::headline($payment->verification_basis) : null,
            ]);
        })->all();
    }

    private function authorize(User $actor, string $purpose, int $rowCount): void
    {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only Accounting staff may create a contextual finance export.');
        }
        if (blank($purpose) || $rowCount > 10000) {
            throw ValidationException::withMessages(['export' => 'A contextual export requires a purpose and no more than 10,000 rows.']);
        }
    }

    /**
     * @param  list<array{name: string, rows: list<list<mixed>>}>  $sheets
     * @param  array<string, mixed>  $scope
     */
    private function persistXlsx(
        User $actor,
        string $type,
        string $purpose,
        array $sheets,
        int $rowCount,
        array $scope,
        ?TermAccount $account,
        CarbonImmutable $asOf,
    ): FinanceExport {
        $export = FinanceExport::query()->create([
            'reference' => 'FIN-'.Str::upper(Str::random(16)), 'type' => $type, 'term_account_id' => $account?->id,
            'initiated_by' => $actor->id, 'purpose' => trim($purpose), 'normalized_scope' => $scope,
            'row_count' => $rowCount, 'outcome' => $rowCount === 0 ? FinanceExport::OutcomeNoRows : FinanceExport::OutcomePreparing,
        ]);
        if ($rowCount === 0) {
            $this->logOutputAccess($export, $actor, 'generate', 'no_rows', occurredAt: $asOf->utc());

            return $export;
        }

        $path = 'finance-exports/'.$export->reference.'.xlsx';
        $tempPath = tempnam(sys_get_temp_dir(), 'tala_fin_').'.xlsx';
        try {
            $writer = new XlsxWriter;
            $writer->openToFile($tempPath);

            try {
                foreach ($sheets as $index => $sheet) {
                    $targetSheet = $index === 0
                        ? $writer->getCurrentSheet()
                        : $writer->addNewSheetAndMakeItCurrent();
                    $targetSheet->setName(substr($sheet['name'], 0, 31));

                    foreach ($sheet['rows'] as $rowValues) {
                        $writer->addRow(Row::fromValues(array_map($this->protect(...), $rowValues)));
                    }
                }
            } finally {
                $writer->close();
            }

            $contents = file_get_contents($tempPath);
            if ($contents === false || ! Storage::disk('local')->put($path, $contents)) {
                throw ValidationException::withMessages(['export' => 'The Excel export could not be stored.']);
            }

            $export->update([
                'outcome' => FinanceExport::OutcomeGenerated, 'disk' => 'local', 'path' => $path,
                'checksum' => hash('sha256', $contents), 'generated_at' => $asOf->utc(),
            ]);
            $generated = $export->refresh();
            $this->logOutputAccess($generated, $actor, 'generate', 'generated', occurredAt: $asOf->utc());

            return $generated;
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            $export->update(['outcome' => FinanceExport::OutcomeFailed, 'disk' => null, 'path' => null, 'checksum' => null, 'generated_at' => null]);
            $this->logOutputAccess($export->refresh(), $actor, 'generate', 'failed', occurredAt: $asOf->utc());
            throw $exception;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{
     *     account_rows: list<list<mixed>>,
     *     payment_rows: list<list<mixed>>,
     *     summary: array{
     *         total_accounts: int,
     *         with_balance_count: int,
     *         cleared_count: int,
     *         needs_review_count: int,
     *         expected_assessed_cents: int,
     *         verified_cash_cents: int,
     *         verified_bank_cents: int,
     *         verified_ewallet_cents: int,
     *         verified_other_cents: int,
     *         verified_total_cents: int,
     *         coverage_applied_cents: int,
     *         uncollected_balance_cents: int,
     *         collection_rate_percent: float,
     *         payment_counts: array{cash: int, bank_transfer: int, e_wallet: int, other: int, total: int}
     *     }
     * }
     */
    private function buildAuditDataset(
        User $actor,
        Collection $enrollments,
        CarbonImmutable $asOf,
        ?string $paidFrom = null,
        ?string $paidUntil = null,
    ): array {
        $this->authorize($actor, self::AccountStatusPurpose, $enrollments->count());
        $current = Enrollment::query()->whereKey($enrollments->modelKeys())->with([
            'credentialUser',
            'studentProfile.program',
            'admissionApplication.program',
            'studentSection',
            'term',
            'currentProposalVersion.confirmation',
            'currentProposalVersion.curriculumVersion',
            'currentProposalVersion.items.reservation',
            'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
            'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
            'currentCorVersion',
            'termAccount.enrollment',
            'termAccount.assessments.obligations.paymentAllocations.payment',
            'termAccount.assessments.obligations.coverages',
        ])->get()->keyBy('id');

        $termAccountIds = $current->pluck('termAccount.id')->filter()->values()->all();
        $paymentsQuery = Payment::query()
            ->whereIn('term_account_id', $termAccountIds)
            ->whereIn('state', [Payment::StatePosted, Payment::StateReversal])
            ->with('term')
            ->orderBy('verified_at')
            ->orderBy('id');

        if (filled($paidFrom)) {
            $paymentsQuery->where('verified_at', '>=', CarbonImmutable::parse((string) $paidFrom, 'Asia/Manila')->startOfDay()->utc());
        }
        if (filled($paidUntil)) {
            $paymentsQuery->where('verified_at', '<=', CarbonImmutable::parse((string) $paidUntil, 'Asia/Manila')->endOfDay()->utc());
        }

        $allPayments = $termAccountIds === [] ? collect() : $paymentsQuery->get();
        $paymentsByAccount = $allPayments->groupBy('term_account_id');
        $originalPayments = $allPayments->pluck('reverses_payment_id')->filter()->isNotEmpty()
            ? Payment::query()->whereKey($allPayments->pluck('reverses_payment_id')->filter()->unique()->all())->get()->keyBy('id')
            : collect();

        $expectedCents = 0;
        $verifiedCashCents = 0;
        $verifiedBankCents = 0;
        $verifiedEwalletCents = 0;
        $verifiedOtherCents = 0;
        $coverageCents = 0;
        $uncollectedCents = 0;
        $withBalanceCount = 0;
        $clearedCount = 0;
        $needsReviewCount = 0;
        $paymentCounts = ['cash' => 0, 'bank_transfer' => 0, 'e_wallet' => 0, 'other' => 0, 'total' => 0];

        $accountRows = [];
        $paymentRows = [];

        foreach ($enrollments as $requested) {
            $enrollment = $current->get($requested->id);
            if (! $enrollment instanceof Enrollment) {
                throw ValidationException::withMessages(['export' => 'An account record changed. Refresh the account records before exporting.']);
            }
            Gate::forUser($actor)->authorize('view', $enrollment);
            $account = $enrollment->termAccount;
            if (! $account instanceof TermAccount) {
                continue;
            }

            $assessment = $account->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();
            $position = $this->accounts->forAccount($account, $asOf, useLoadedRelations: true);
            $sources = app(IndividualAssessmentSources::class)->forEnrollment($enrollment, useLoadedRelations: true);
            $needsReview = $assessment === null || $position['state'] === 'Unavailable'
                || $sources['course_drop'] !== null
                || ($sources['adjustment'] && (int) $assessment->source_proposal_version_id !== (int) $enrollment->current_proposal_version_id);

            $laterCents = collect($position['obligations'])->where('is_due', false)
                ->sum(fn (array $row): int => $this->money->toCents($row['balance']));
            $identity = $this->learnerIdentity($enrollment);
            $yearLevel = $enrollment->studentSection?->year_level !== null
                ? 'Year '.$enrollment->studentSection->year_level
                : ($enrollment->student_type === 'NEW' ? 'Year 1' : null);
            $sectionRef = $enrollment->studentSection?->reference;

            $acctCash = 0;
            $acctBank = 0;
            $acctEwallet = 0;
            $acctOther = 0;

            /** @var Collection<int, Payment> $acctPayments */
            $acctPayments = $paymentsByAccount->get($account->id, collect());
            foreach ($acctPayments as $payment) {
                $signedCents = $this->money->toCents((string) $payment->amount);
                if ($payment->state === Payment::StateReversal) {
                    $signedCents = -abs($signedCents);
                }

                $channelBucket = match ($payment->channel) {
                    'cash' => 'cash',
                    'bank_transfer' => 'bank_transfer',
                    'e_wallet' => 'e_wallet',
                    default => 'other',
                };

                if ($channelBucket === 'cash') {
                    $acctCash += $signedCents;
                    $verifiedCashCents += $signedCents;
                } elseif ($channelBucket === 'bank_transfer') {
                    $acctBank += $signedCents;
                    $verifiedBankCents += $signedCents;
                } elseif ($channelBucket === 'e_wallet') {
                    $acctEwallet += $signedCents;
                    $verifiedEwalletCents += $signedCents;
                } else {
                    $acctOther += $signedCents;
                    $verifiedOtherCents += $signedCents;
                }

                $paymentCounts[$channelBucket]++;
                $paymentCounts['total']++;

                $original = $originalPayments->get($payment->reverses_payment_id);
                $paidAt = $payment->state === Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at;
                $paymentTerm = $payment->term;
                $paymentTermLabel = $paymentTerm instanceof Term ? $paymentTerm->label : $enrollment->term?->label;

                $paymentRows[] = [
                    $payment->provider_reference ?? 'PAYMENT-'.$payment->id,
                    'TERM-ACCOUNT-'.$account->id,
                    $identity['number'],
                    $identity['name'],
                    $identity['program'],
                    $yearLevel,
                    $sectionRef,
                    $paymentTermLabel,
                    $payment->state === Payment::StateReversal ? 'Reversal' : 'Verified payment',
                    $payment->channelDetailLabel(),
                    $payment->state === Payment::StateReversal ? '-'.$this->money->normalize($payment->amount) : $this->money->normalize($payment->amount),
                    $this->mask($payment->external_check_reference ?? $payment->provider_reference),
                    $paidAt?->setTimezone('Asia/Manila')->toRfc3339String(),
                    $payment->verified_at?->setTimezone('Asia/Manila')->toRfc3339String(),
                    $original !== null ? ($original->provider_reference ?? 'PAYMENT-'.$original->id) : null,
                    filled($payment->verification_basis) ? Str::headline($payment->verification_basis) : null,
                ];
            }

            if ($assessment !== null) {
                $expectedCents += $this->money->toCents((string) $assessment->total);
            }

            if ($needsReview) {
                $needsReviewCount++;
                $balanceStatus = 'Needs review';
            } else {
                $coverageCents += $this->money->toCents((string) $position['coverage_applied']);
                $remainingCents = $this->money->toCents((string) $position['remaining_balance']);
                $uncollectedCents += $remainingCents;
                if ($remainingCents > 0) {
                    $withBalanceCount++;
                    $balanceStatus = 'Has balance';
                } else {
                    $clearedCount++;
                    $balanceStatus = 'Fully paid / cleared';
                }
            }

            $accountRows[] = [
                'TERM-ACCOUNT-'.$account->id,
                $identity['number'],
                $identity['name'],
                $identity['program'],
                $yearLevel,
                $sectionRef,
                $enrollment->term?->label,
                $assessment?->total,
                $this->money->fromCents($acctCash),
                $this->money->fromCents($acctBank),
                $this->money->fromCents($acctEwallet),
                $needsReview ? null : $position['payment_applied'],
                $needsReview ? null : $position['coverage_applied'],
                $needsReview ? null : $position['current_due'],
                $needsReview ? null : $this->money->fromCents($laterCents),
                $needsReview ? null : $position['remaining_balance'],
                $balanceStatus,
                $needsReview ? 'Needs review' : ($this->money->greaterThanZero($position['current_due']) ? 'Payment due' : 'No payment due now'),
                $assessment !== null ? (string) $assessment->version : null,
                $assessment !== null ? Str::headline($assessment->assessment_basis) : null,
                $assessment?->authority_reference,
                $asOf->setTimezone(config('app.display_timezone'))->toRfc3339String(),
            ];
        }

        $verifiedTotalCents = $verifiedCashCents + $verifiedBankCents + $verifiedEwalletCents + $verifiedOtherCents;
        $collectionRate = $expectedCents > 0
            ? round((($verifiedTotalCents + $coverageCents) / $expectedCents) * 100, 2)
            : 0.0;

        return [
            'account_rows' => $accountRows,
            'payment_rows' => $paymentRows,
            'summary' => [
                'total_accounts' => count($accountRows),
                'with_balance_count' => $withBalanceCount,
                'cleared_count' => $clearedCount,
                'needs_review_count' => $needsReviewCount,
                'expected_assessed_cents' => $expectedCents,
                'verified_cash_cents' => $verifiedCashCents,
                'verified_bank_cents' => $verifiedBankCents,
                'verified_ewallet_cents' => $verifiedEwalletCents,
                'verified_other_cents' => $verifiedOtherCents,
                'verified_total_cents' => $verifiedTotalCents,
                'coverage_applied_cents' => $coverageCents,
                'uncollected_balance_cents' => $uncollectedCents,
                'collection_rate_percent' => $collectionRate,
                'payment_counts' => $paymentCounts,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $scope
     * @return list<list<string>>
     */
    private function buildAccountStatusSummarySheetRows(array $summary, array $scope, CarbonImmutable $asOf): array
    {
        return [
            ['TALA Accounting — Account Balances & Audit Reconciliation Summary', ''],
            ['Generated at (PHT)', $asOf->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i:s')],
            ['Scope tab', (string) ($scope['active_tab'] ?? 'all')],
            ['', ''],
            ['Cohort Account Counts', 'Count'],
            ['Total matching accounts', (string) $summary['total_accounts']],
            ['Accounts with remaining balance', (string) $summary['with_balance_count']],
            ['Fully paid / cleared accounts', (string) $summary['cleared_count']],
            ['Accounts needing assessment review', (string) $summary['needs_review_count']],
            ['', ''],
            ['Cashflow & Balance Reconciliation (PHP)', 'Amount (PHP)'],
            ['Total expected assessed charges', $this->money->fromCents((int) $summary['expected_assessed_cents'])],
            ['Verified collections — Cash (Campus Cashier)', $this->money->fromCents((int) $summary['verified_cash_cents'])],
            ['Verified collections — Bank Transfer', $this->money->fromCents((int) $summary['verified_bank_cents'])],
            ['Verified collections — E-Wallet', $this->money->fromCents((int) $summary['verified_ewallet_cents'])],
            ['Total verified collections', $this->money->fromCents((int) $summary['verified_total_cents'])],
            ['Approved coverage / scholarships applied', $this->money->fromCents((int) $summary['coverage_applied_cents'])],
            ['Total uncollected / remaining balance', $this->money->fromCents((int) $summary['uncollected_balance_cents'])],
            ['Collection & coverage realization rate (%)', number_format((float) $summary['collection_rate_percent'], 2).'%'],
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $scope
     * @return list<list<string>>
     */
    private function buildCollectionsSummarySheetRows(
        array $summary,
        array $scope,
        CarbonImmutable $asOf,
        ?string $paidFrom,
        ?string $paidUntil,
    ): array {
        $counts = $summary['payment_counts'];

        return [
            ['TALA Accounting — Verified Collections & Cashflow Summary', '', ''],
            ['Generated at (PHT)', $asOf->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i:s'), ''],
            ['Verified date range', ($paidFrom ?: 'Start').' to '.($paidUntil ?: 'Present'), ''],
            ['', '', ''],
            ['Payment Channel', 'Entries', 'Net Verified Total (PHP)'],
            ['Cash (Campus Cashier)', (string) $counts['cash'], $this->money->fromCents((int) $summary['verified_cash_cents'])],
            ['Bank Transfer', (string) $counts['bank_transfer'], $this->money->fromCents((int) $summary['verified_bank_cents'])],
            ['E-Wallet', (string) $counts['e_wallet'], $this->money->fromCents((int) $summary['verified_ewallet_cents'])],
            ['Total Verified Collections', (string) $counts['total'], $this->money->fromCents((int) $summary['verified_total_cents'])],
            ['', '', ''],
            ['Cohort Expected vs Collected Reconciliation', 'Count / Rate', 'Amount (PHP)'],
            ['Cohort expected assessed charges', (string) $summary['total_accounts'].' accounts', $this->money->fromCents((int) $summary['expected_assessed_cents'])],
            ['Approved coverage applied', '', $this->money->fromCents((int) $summary['coverage_applied_cents'])],
            ['Uncollected / remaining balance', (string) $summary['with_balance_count'].' with balance', $this->money->fromCents((int) $summary['uncollected_balance_cents'])],
            ['Fully paid / cleared accounts', (string) $summary['cleared_count'].' cleared', ''],
            ['Collection & coverage realization rate', number_format((float) $summary['collection_rate_percent'], 2).'%', ''],
        ];
    }

    private function validateDateRange(?string $paidFrom, ?string $paidUntil): void
    {
        Validator::make(
            ['paid_from' => $paidFrom, 'paid_until' => $paidUntil],
            [
                'paid_from' => ['nullable', 'date_format:Y-m-d'],
                'paid_until' => ['nullable', 'date_format:Y-m-d', ...(filled($paidFrom) ? ['after_or_equal:paid_from'] : [])],
            ],
            [
                'paid_from.date_format' => 'Enter a valid Paid from date.',
                'paid_until.date_format' => 'Enter a valid Paid until date.',
                'paid_until.after_or_equal' => 'Choose a Paid until date on or after Paid from.',
            ],
        )->validate();
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @param  array<string, mixed>  $scope
     */
    private function persist(User $actor, string $type, string $purpose, array $headers, array $rows, array $scope, ?TermAccount $account, CarbonImmutable $asOf): FinanceExport
    {
        $export = FinanceExport::query()->create([
            'reference' => 'FIN-'.Str::upper(Str::random(16)), 'type' => $type, 'term_account_id' => $account?->id,
            'initiated_by' => $actor->id, 'purpose' => trim($purpose), 'normalized_scope' => $scope,
            'row_count' => count($rows), 'outcome' => $rows === [] ? FinanceExport::OutcomeNoRows : FinanceExport::OutcomePreparing,
        ]);
        if ($rows === []) {
            $this->logOutputAccess($export, $actor, 'generate', 'no_rows', occurredAt: $asOf->utc());

            return $export;
        }

        $path = 'finance-exports/'.$export->reference.'.csv';
        try {
            $contents = $this->csv($headers, $rows);
            if (! Storage::disk('local')->put($path, $contents)) {
                throw ValidationException::withMessages(['export' => 'The export could not be stored.']);
            }
            $export->update([
                'outcome' => FinanceExport::OutcomeGenerated, 'disk' => 'local', 'path' => $path,
                'checksum' => hash('sha256', $contents), 'generated_at' => $asOf->utc(),
            ]);
            $generated = $export->refresh();
            $this->logOutputAccess($generated, $actor, 'generate', 'generated', occurredAt: $asOf->utc());

            return $generated;
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            $export->update(['outcome' => FinanceExport::OutcomeFailed, 'disk' => null, 'path' => null, 'checksum' => null, 'generated_at' => null]);
            $this->logOutputAccess($export->refresh(), $actor, 'generate', 'failed', occurredAt: $asOf->utc());
            throw $exception;
        }
    }

    /** @param array<string, mixed>|null $requestContext */
    public function logOutputAccess(
        FinanceExport $export,
        ?User $actor,
        string $action,
        string $status,
        ?array $requestContext = null,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        $export->loadMissing('termAccount.enrollment');
        $actorRole = $actor instanceof User
            ? ($actor->hasRole(User::StaffRoleAccounting) ? User::StaffRoleAccounting : $actor->getRoleNames()->first())
            : null;

        OutputAccessLog::query()->create([
            'output_type' => $export->type === FinanceExport::TypeAccountStatus
                ? self::OutputTypeAccountStatus
                : self::OutputTypeVerifiedPayments,
            'source_record_type' => FinanceExport::class,
            'source_record_id' => $export->id,
            'student_profile_id' => $export->termAccount?->enrollment?->student_profile_id,
            'actor_user_id' => $actor?->id,
            'actor_role' => $actorRole,
            'action' => $action,
            'copy_context' => 'ACCOUNTING_COPY',
            'filter_summary' => $export->normalized_scope,
            'row_count' => $export->row_count,
            'purpose' => $export->purpose,
            'sensitivity' => 'restricted_finance_export',
            'stored_file_reference' => $export->outcome === FinanceExport::OutcomeGenerated ? $export->reference : null,
            'request_context' => array_filter([
                ...($requestContext ?? []),
                'export_reference' => $export->reference,
                'export_type' => $export->type,
                'outcome' => $export->outcome,
            ], static fn (mixed $value): bool => $value !== null),
            'status' => $status,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function csv(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw ValidationException::withMessages(['export' => 'The export could not be prepared.']);
        }
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, array_map($this->protect(...), $headers), ',', '"', '\\', "\r\n");
        foreach ($rows as $row) {
            fputcsv($stream, array_map($this->protect(...), $row), ',', '"', '\\', "\r\n");
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        if ($contents === false) {
            throw ValidationException::withMessages(['export' => 'The export could not be completed.']);
        }

        return $contents;
    }

    private function protect(mixed $value): string
    {
        $string = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $string) === 1 ? "'{$string}" : $string;
    }

    private function mask(?string $reference): ?string
    {
        return blank($reference) ? null : '••••'.substr((string) $reference, -4);
    }
}
